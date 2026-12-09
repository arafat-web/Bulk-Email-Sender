<?php

namespace App\Http\Controllers;

use App\Models\EmailAccount;
use App\Models\WarmupLog;
use App\Services\WarmupService;
use Illuminate\Http\Request;

class WarmupController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index()
    {
        $accounts = EmailAccount::orderByDesc('warmup_enabled')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $today = now()->toDateString();

        $warmupSentTodayByAccount = WarmupLog::whereDate('created_at', $today)
            ->whereIn('status', ['queued', 'sent', 'replied'])
            ->selectRaw('from_account_id, COUNT(*) as cnt')
            ->groupBy('from_account_id')
            ->pluck('cnt', 'from_account_id');

        $recentLogs = WarmupLog::with(['fromAccount', 'toAccount'])
            ->latest('id')
            ->limit(40)
            ->get();

        $stats = [
            'warming_inboxes' => $accounts->where('warmup_enabled', true)->where('is_active', true)->count(),
            'total_inboxes' => $accounts->where('is_active', true)->count(),
            'sent_today' => WarmupLog::whereDate('created_at', $today)->whereIn('status', ['queued', 'sent', 'replied'])->count(),
            'total_replied' => WarmupLog::where('status', 'replied')->count(),
            'rescued_from_spam' => WarmupLog::where('moved_from_spam', true)->count(),
        ];

        return view('warmup.index', compact('accounts', 'warmupSentTodayByAccount', 'recentLogs', 'stats'));
    }

    public function toggle(EmailAccount $emailAccount)
    {
        $enable = ! $emailAccount->warmup_enabled;
        $data = ['warmup_enabled' => $enable];

        if ($enable && ! $emailAccount->warmup_started_at) {
            $data['warmup_started_at'] = now()->toDateString();
        }

        $emailAccount->update($data);

        return back()->with('success', $enable
            ? "Automated warmup enabled for {$emailAccount->email}."
            : "Automated warmup paused for {$emailAccount->email}.");
    }

    public function updateSettings(Request $request, EmailAccount $emailAccount)
    {
        $validated = $request->validate([
            'warmup_enabled' => 'nullable|boolean',
            'warmup_start_limit' => 'required|integer|min:1|max:500',
            'warmup_daily_increment' => 'required|integer|min:0|max:200',
            'warmup_max_limit' => 'required|integer|min:1|max:5000|gte:warmup_start_limit',
            'warmup_reply_rate' => 'required|integer|min:0|max:100',
            'daily_limit' => 'nullable|integer|min:1|max:10000',
            'min_delay_seconds' => 'nullable|integer|min:0|max:3600',
            'max_delay_seconds' => ['nullable', 'integer', 'min:0', 'max:3600', function ($attr, $val, $fail) use ($request) {
                if ($val !== null && $request->filled('min_delay_seconds') && (int) $val < (int) $request->input('min_delay_seconds')) {
                    $fail('The max delay must be greater than or equal to the min delay.');
                }
            }],
        ]);

        $enabled = $request->boolean('warmup_enabled');
        $validated['warmup_enabled'] = $enabled;

        if ($enabled && ! $emailAccount->warmup_started_at) {
            $validated['warmup_started_at'] = now()->toDateString();
        }

        $emailAccount->update($validated);

        return back()->with('success', "Warmup & throttle settings saved for {$emailAccount->email}.");
    }

    public function runNow(Request $request, WarmupService $warmupService)
    {
        $accountId = $request->filled('account_id') ? (int) $request->get('account_id') : null;
        $result = $warmupService->runWarmupCycle($accountId, maxPerAccountPerTick: 5);

        return back()->with($result['queued'] > 0 ? 'success' : 'warning', $result['message']);
    }
}
