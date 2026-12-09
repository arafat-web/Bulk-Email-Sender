<?php

namespace App\Http\Controllers;

use App\Jobs\SendIndividualEmailJob;
use App\Models\ContactTag;
use App\Models\EmailAccount;
use App\Models\EmailContact;
use App\Models\EmailTemplate;
use App\Services\SendingThrottleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class IndividualEmailController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function create(Request $request)
    {
        $emailAccounts = EmailAccount::where('is_active', true)->get();
        $templates = EmailTemplate::where('is_active', true)->get();
        $contacts = EmailContact::where('user_id', auth()->id())->active()->with('tags')->get();
        $tags = ContactTag::where('user_id', auth()->id())->get();

        if ($emailAccounts->isEmpty()) {
            return redirect()->route('email-accounts.index')->with('error', 'Please configure at least one email account before sending emails.');
        }

        // Pre-fill emails if provided in query string
        $preSelectedEmails = $request->get('emails', '');
        $keywords = \App\Models\EmailKeyword::active()->orderBy('key')->get();

        return view('individual-emails.create', compact('emailAccounts', 'templates', 'contacts', 'tags', 'preSelectedEmails', 'keywords'));
    }

    public function send(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email_account_id' => 'required|exists:email_accounts,id',
            'recipients' => 'required|string',
            'subject' => 'required|string|max:255',
            'body' => 'required|string',
            'send_type' => 'required|in:individual,bulk',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Parse and validate email addresses
        $emailList = $this->parseEmailAddresses($request->recipients);

        if (empty($emailList['valid'])) {
            return response()->json([
                'success' => false,
                'message' => 'No valid email addresses found.',
                'errors' => ['recipients' => ['Please provide at least one valid email address.']],
            ], 422);
        }

        $emailAccount = EmailAccount::findOrFail($request->email_account_id);
        $subject = $request->subject;
        $body = $request->body;
        $validEmails = $emailList['valid'];
        $invalidEmails = $emailList['invalid'];

        // Filter out unsubscribed recipients before queuing (global list + contact status)
        $skippedUnsubscribed = [];
        $validEmails = array_values(array_filter($validEmails, function ($email) use (&$skippedUnsubscribed) {
            if (\App\Models\EmailUnsubscribe::isUnsubscribed($email)) {
                $skippedUnsubscribed[] = $email;

                return false;
            }

            return true;
        }));

        if (empty($validEmails)) {
            return response()->json([
                'success' => false,
                'message' => 'All recipients have unsubscribed. No emails were queued.',
                'errors' => ['recipients' => ['All provided email addresses have unsubscribed.']],
                'skipped_unsubscribed' => $skippedUnsubscribed,
            ], 422);
        }

        // Pre-flight: dead SMTP / missing worker / missing limiter blocks the send
        // with a clear error instead of 3,000 silent queue failures.
        $blockers = \App\Services\CampaignPreflight::check($emailAccount, count($validEmails));
        if (! empty($blockers)) {
            return response()->json([
                'success' => false,
                'message' => 'Pre-send check failed: '.implode(' ', $blockers),
                'errors' => ['preflight' => $blockers],
            ], 422);
        }

        try {
            // Create a tracker campaign so bulk/individual sends show realtime progress.
            $tracker = \App\Models\OneTimeSender::create([
                'user_id' => auth()->id(),
                'type' => 'individual',
                'file_name' => 'individual-send ('.count($validEmails).' recipients)',
                'total_email_address' => count($validEmails),
                'subject' => $subject,
                'body' => $body,
                'status' => 'queued',
                'started_at' => now(),
            ]);
            $now = now()->toDateTimeString();
            $rows = [];
            foreach ($validEmails as $email) {
                $rows[] = [
                    'campaign_id' => $tracker->id,
                    'email' => strtolower(trim($email)),
                    'status' => 'queued',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                \App\Models\CampaignRecipient::upsert($chunk, ['campaign_id', 'email'], ['status', 'updated_at']);
            }

            // One job per recipient so the `smtp-account` rate limiter governs
            // every email. Uses randomized staggered delays (e.g. 60-180s) when
            // configured on the account or globally, falling back to rate_per_minute.
            $throttle = app(SendingThrottleService::class);
            $overrideMin = $request->filled('min_delay_seconds') ? (int) $request->input('min_delay_seconds') : null;
            $overrideMax = $request->filled('max_delay_seconds') ? (int) $request->input('max_delay_seconds') : null;
            $schedule = $throttle->buildDispatchSchedule(collect([$emailAccount]), count($validEmails), $overrideMin, $overrideMax);

            foreach ($validEmails as $i => $email) {
                $slot = $schedule[$i];
                SendIndividualEmailJob::dispatch($slot['account'], $email, $subject, $body, false, $tracker->id)
                    ->delay($slot['delay_at']);
            }

            $response = [
                'success' => true,
                'message' => 'Emails queued successfully!',
                'tracker_url' => route('campaigns.show', $tracker),
                'campaign_id' => $tracker->id,
                'summary' => [
                    'total_emails' => count($validEmails),
                    'valid_emails' => count($validEmails),
                    'invalid_emails' => count($invalidEmails),
                    'skipped_unsubscribed' => count($skippedUnsubscribed),
                    'send_type' => $request->send_type,
                ],
            ];

            if (! empty($invalidEmails)) {
                $response['invalid_emails'] = $invalidEmails;
            }

            if (! empty($skippedUnsubscribed)) {
                $response['skipped_unsubscribed'] = $skippedUnsubscribed;
            }

            return response()->json($response);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to queue emails: '.$e->getMessage(),
            ], 500);
        }
    }

    private function parseEmailAddresses($emailString, bool $checkSmtp = false): array
    {
        $tokens = \App\Services\EmailVerifier::parseList((string) $emailString);
        $report = app(\App\Services\EmailVerifier::class)->verifyMany($tokens, checkDns: true, checkSmtp: $checkSmtp);

        return [
            'valid' => $report['valid_emails'],
            'invalid' => $report['invalid_emails'],
            'report' => $report,
        ];
    }

    public function validateEmails(Request $request)
    {
        $deepCheck = $request->boolean('deep_check');
        $emailList = $this->parseEmailAddresses($request->recipients ?? '', $deepCheck);
        $report = $emailList['report'];

        return response()->json([
            'valid_count' => $report['valid_count'],
            'invalid_count' => $report['invalid_count'],
            'risky_count' => $report['risky_count'],
            'unknown_count' => $report['unknown_count'],
            'valid_emails' => $report['valid_emails'],
            'invalid_emails' => $report['invalid_emails'],
            'results' => $report['results'],
            'deep_check' => $deepCheck,
        ]);
    }
}
