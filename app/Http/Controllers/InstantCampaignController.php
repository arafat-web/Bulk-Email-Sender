<?php

namespace App\Http\Controllers;

use App\Imports\ImportData;
use App\Jobs\SendEmailJob;
use App\Models\EmailAccount;
use App\Models\EmailTemplate;
use App\Models\OneTimeSender;
use App\Models\TempMailAddress;
use App\Services\SendingThrottleService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class InstantCampaignController extends Controller
{
    /**
     * Show the instant campaign creation form
     */
    public function create(Request $request)
    {
        $templates = EmailTemplate::active()->orderBy('name')->get();
        $selectedTemplate = null;

        // Check if a template was selected via query parameter
        if ($request->has('template')) {
            $selectedTemplate = EmailTemplate::active()->find($request->get('template'));
        }

        $keywords = \App\Models\EmailKeyword::active()->orderBy('key')->get();
        $emailAccounts = EmailAccount::active()->orderByDesc('is_default')->orderBy('name')->get();

        return view('instant-campaign.create', compact('templates', 'selectedTemplate', 'keywords', 'emailAccounts'));
    }

    public function import(Request $request)
    {
        try {
            // Check if there's a default email account configured
            $defaultEmailAccount = EmailAccount::getDefault();

            if (! $defaultEmailAccount) {
                return back()->with('error', 'No default email account configured. Please add and configure an email account first.');
            }

            // Validate the request with custom messages
            $request->validate([
                'file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
                'subject' => 'required|string|max:255',
                'body' => 'required|string|max:65535',
                'template_id' => 'nullable|exists:email_templates,id',
                'rotate_inboxes' => 'nullable|boolean',
                'email_account_ids' => 'nullable|array',
                'email_account_ids.*' => 'integer|exists:email_accounts,id',
                'min_delay_seconds' => 'nullable|integer|min:0|max:3600',
                'max_delay_seconds' => ['nullable', 'integer', 'min:0', 'max:3600', function ($attr, $val, $fail) use ($request) {
                    if ($val !== null && $request->filled('min_delay_seconds') && (int) $val < (int) $request->input('min_delay_seconds')) {
                        $fail('The max delay must be greater than or equal to the min delay.');
                    }
                }],
            ], [
                'file.required' => 'Please upload an Excel or CSV file.',
                'file.file' => 'The uploaded file is not valid.',
                'file.mimes' => 'Please upload a valid Excel (.xlsx, .xls) or CSV (.csv) file.',
                'file.max' => 'The file size must not exceed 10MB.',
                'subject.required' => 'Please enter an email subject.',
                'subject.max' => 'Subject must not exceed 255 characters.',
                'body.required' => 'Please enter the email content.',
                'body.max' => 'Email content is too long. Please reduce the content size.',
                'template_id.exists' => 'Selected template not found.',
            ]);

            $uploadedFile = $request->file('file');
            $originalFileName = $uploadedFile->getClientOriginalName();
            $extension = strtolower($uploadedFile->getClientOriginalExtension() ?: 'csv');
            $importDir = storage_path('app/imports');
            if (! is_dir($importDir)) {
                @mkdir($importDir, 0775, true);
            }
            $tmpFileName = Str::uuid()->toString().'.'.$extension;
            $uploadedFile->move($importDir, $tmpFileName);
            $storedRelativePath = 'imports/'.$tmpFileName;
            $storedAbsolutePath = $importDir.DIRECTORY_SEPARATOR.$tmpFileName;

            // Clear any existing temporary data for this user only (scoped delete, not global truncate)
            TempMailAddress::forUser(auth()->id())->delete();

            // Track template usage if a template was used
            $usedTemplate = null;
            if ($request->filled('template_id')) {
                $usedTemplate = EmailTemplate::find($request->template_id);
                if ($usedTemplate) {
                    $usedTemplate->incrementUsage();
                }
            }

            // Start database transaction
            DB::beginTransaction();

            try {
                // Import from local disk (avoids UploadedFile::getRealPath() returning false on Windows/cPanel open_basedir)
                Excel::import(new ImportData(auth()->id()), $storedRelativePath, 'local');

                $emailCount = TempMailAddress::forUser(auth()->id())->count();

                if ($emailCount === 0) {
                    DB::rollBack();

                    return back()->with('error', 'No valid email addresses found in the uploaded file. Please ensure email addresses are in the 3rd column (Column C).');
                }

                // Check for reasonable limits (prevent abuse)
                if ($emailCount > 10000) {
                    DB::rollBack();

                    return back()->with('error', 'Too many email addresses ('.number_format($emailCount).'). Maximum allowed is 10,000 per campaign.');
                }

                // Pre-flight: dead SMTP / missing worker / missing limiter blocks the
                // campaign before 10k jobs are queued into a black hole.
                $blockers = \App\Services\CampaignPreflight::check($defaultEmailAccount, (int) $emailCount);
                if (! empty($blockers)) {
                    DB::rollBack();

                    return back()->with('error', 'Pre-send check failed: '.implode(' ', $blockers));
                }

                // Create campaign record
                $campaign = OneTimeSender::create([
                    'user_id' => auth()->id(),
                    'type' => 'instant',
                    'file_name' => $originalFileName,
                    'total_email_address' => $emailCount,
                    'subject' => $request->subject,
                    'body' => $request->body,
                    'status' => 'processing',
                    'started_at' => now(),
                    'created_at' => now(),
                ]);

                $mailData = [
                    'subject' => $request->subject,
                    'body' => $request->body,
                    'email_account_id' => $defaultEmailAccount->id,
                    'campaign_id' => $campaign->id,
                ];

                // Dispatch email jobs using query chunk (avoids loading all 10k into memory)
                $batchSize = 100;
                $totalBatches = (int) ceil($emailCount / $batchSize);

                Log::info('Starting instant campaign', [
                    'campaign_id' => $campaign->id,
                    'total_emails' => $emailCount,
                    'batches' => $totalBatches,
                    'email_account' => $defaultEmailAccount->name,
                ]);

                $queueConnection = config('queue.default');
                $useDelay = $queueConnection !== 'sync';

                // Determine sending inbox pool (default single inbox OR multi-inbox rotation across 50+ accounts)
                $sendingAccounts = collect([$defaultEmailAccount]);
                if ($request->boolean('rotate_inboxes')) {
                    $selectedIds = array_filter((array) $request->input('email_account_ids', []));
                    $poolQuery = EmailAccount::active()->orderByDesc('is_default')->orderBy('id');
                    if (! empty($selectedIds)) {
                        $poolQuery->whereIn('id', $selectedIds);
                    }
                    $pool = $poolQuery->get();
                    if ($pool->isNotEmpty()) {
                        $sendingAccounts = $pool;
                    }
                }

                $overrideMin = $request->filled('min_delay_seconds') ? (int) $request->input('min_delay_seconds') : null;
                $overrideMax = $request->filled('max_delay_seconds') ? (int) $request->input('max_delay_seconds') : null;

                $campaignId = $campaign->id;
                $now = now()->toDateTimeString();
                // Pre-create recipient rows so the tracker shows Pending/Skipped totals
                // immediately — even before the queue worker picks jobs up.
                $recipientRows = [];
                $skippedCount = 0;
                $queuedEntries = [];
                $verifier = app(\App\Services\EmailVerifier::class);

                TempMailAddress::forUser(auth()->id())
                    ->select('id', 'email', 'first_name', 'last_name', 'company', 'phone', 'notes')
                    ->chunkById(500, function ($rows) use (&$recipientRows, &$skippedCount, &$queuedEntries, $campaignId, $now, $verifier) {
                        foreach ($rows as $row) {
                            $email = strtolower(trim((string) $row->email));
                            if ($email === '') {
                                continue;
                            }

                            // Deduplicate within the same campaign so duplicate CSV rows
                            // neither inflate counters nor send twice.
                            if (isset($recipientRows[$email])) {
                                continue;
                            }

                            $verification = $verifier->verify($email, checkDns: true, checkSmtp: false);
                            if (! $verification['valid']) {
                                Log::warning('Invalid email address skipped: '.$email, ['reason' => $verification['reason']]);
                                $recipientRows[$email] = [
                                    'campaign_id' => $campaignId,
                                    'email' => $email,
                                    'status' => \App\Models\CampaignRecipient::STATUS_SKIPPED,
                                    'error' => $verification['reason'] ?? 'Invalid email',
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];
                                $skippedCount++;
                                continue;
                            }

                            if (\App\Models\EmailUnsubscribe::isUnsubscribed($email)) {
                                Log::info('Skipped unsubscribed recipient: '.$email);
                                $recipientRows[$email] = [
                                    'campaign_id' => $campaignId,
                                    'email' => $email,
                                    'status' => \App\Models\CampaignRecipient::STATUS_SKIPPED,
                                    'error' => 'Unsubscribed',
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];
                                $skippedCount++;
                                continue;
                            }

                            $recipientRows[$email] = [
                                'campaign_id' => $campaignId,
                                'email' => $email,
                                'status' => \App\Models\CampaignRecipient::STATUS_QUEUED,
                                'error' => null,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];

                            $queuedEntries[] = [
                                'email' => $email,
                                'data' => $row->only(['email', 'first_name', 'last_name', 'company', 'phone', 'notes']),
                            ];
                        }
                    });

                $queuedCount = count($queuedEntries);

                if ($queuedCount === 0) {
                    DB::rollBack();

                    return back()->with('error', 'All recipients in this file are invalid or unsubscribed. No emails were queued.');
                }

                // Build randomized per-inbox staggered schedule (respects 60-180s random jitter + daily/warmup caps)
                $throttle = app(SendingThrottleService::class);
                $schedule = $throttle->buildDispatchSchedule($sendingAccounts, $queuedCount, $overrideMin, $overrideMax);

                foreach ($queuedEntries as $idx => $entry) {
                    $slot = $schedule[$idx];
                    /** @var EmailAccount $slotAccount */
                    $slotAccount = $slot['account'];
                    $jobMailData = $mailData;
                    $jobMailData['email_account_id'] = $slotAccount->id;

                    $job = SendEmailJob::dispatch($entry['email'], $jobMailData, $entry['data']);
                    if ($useDelay) {
                        $job->onQueue('emails')->delay($slot['delay_at']);
                    }
                }

                foreach (array_chunk($recipientRows, 500, true) as $chunk) {
                    \App\Models\CampaignRecipient::upsert(
                        array_values($chunk),
                        ['campaign_id', 'email'],
                        ['status', 'error', 'updated_at']
                    );
                }

                // True total = unique valid rows (queued + pre-skipped unsubscribed).
                $uniqueTotal = count($recipientRows);
                $campaign->update([
                    'total_email_address' => $uniqueTotal,
                    'skipped_count' => $skippedCount,
                    'status' => 'queued',
                ]);

                // Touch last_used_at now; emails_sent is incremented per-job in SendEmailJob
                // to avoid double-counting (previously incremented here AND per job)
                $defaultEmailAccount->update(['last_used_at' => now()]);

                DB::commit();

                // Clear temporary data for this user only
                TempMailAddress::forUser(auth()->id())->delete();

                $skipNote = $skippedCount > 0 ? ' ('.number_format($skippedCount).' unsubscribed skipped)' : '';

                return redirect()->route('campaigns.show', $campaign)->with([
                    'message' => 'Success! Instant campaign launched using "'.$defaultEmailAccount->name.'". '.number_format($queuedCount).' emails queued'.$skipNote.' — watch live progress below.',
                ]);

            } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
                DB::rollBack();
                Log::error('Failed to process instant campaign', [
                    'error' => $e->getMessage(),
                    'file' => $originalFileName,
                    'user_id' => auth()->id(),
                ]);

                return back()->with('error', 'Failed to process the campaign. Please check your file format and try again.');
            } finally {
                if (isset($storedAbsolutePath) && is_file($storedAbsolutePath)) {
                    @unlink($storedAbsolutePath);
                }
            }

        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            if (isset($storedAbsolutePath) && is_file($storedAbsolutePath)) {
                @unlink($storedAbsolutePath);
            }
            Log::error('Instant campaign validation failed', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);

            return back()->with('error', 'An unexpected error occurred. Please try again.');
        }
    }
}
