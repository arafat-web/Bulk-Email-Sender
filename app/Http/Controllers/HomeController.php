<?php

namespace App\Http\Controllers;

use App\Models\ContactTag;
use App\Models\EmailAccount;
use App\Models\EmailContact;
use App\Models\InboxMessage;
use App\Models\OneTimeSender;
use App\Models\User;
use App\Models\WarmupLog;
use Illuminate\Contracts\Support\Renderable;

class HomeController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Show the application dashboard.
     *
     * @return Renderable
     */
    public function index()
    {
        $total_time = OneTimeSender::count();
        $campaign_sent = (int) OneTimeSender::where('type', 'instant')->sum('sent_count');
        $individual_sent = (int) OneTimeSender::where('type', 'individual')->sum('sent_count');
        $total_sent = $campaign_sent + $individual_sent;
        $total_user = User::count();
        $total_email_accounts = EmailAccount::count();
        $operations = OneTimeSender::latest()->take(10)->get();

        // Live tracker: campaigns still sending (for the dashboard widget).
        $active_campaigns = OneTimeSender::whereIn('status', ['processing', 'queued'])
            ->latest()
            ->take(3)
            ->get();

        // Contact statistics
        $total_contacts = EmailContact::where('user_id', auth()->id())->count();
        $active_contacts = EmailContact::where('user_id', auth()->id())->where('status', 'active')->count();
        $total_tags = ContactTag::where('user_id', auth()->id())->count();
        $recent_contacts = EmailContact::where('user_id', auth()->id())
            ->with('tags')
            ->latest()
            ->take(5)
            ->get();

        // Email activity statistics
        $emails_sent_today = EmailContact::where('user_id', auth()->id())
            ->whereDate('last_emailed_at', today())
            ->count();

        // Deliverability, Warmup, Throttling & Unibox statistics
        $activeAccounts = EmailAccount::active()->get();
        $active_inboxes = $activeAccounts->count();
        $imap_connected_inboxes = $activeAccounts->filter(fn (EmailAccount $a) => $a->hasImapConfigured())->count();
        $warming_inboxes = $activeAccounts->where('warmup_enabled', true)->count();
        $randomized_inboxes = $activeAccounts->filter(fn (EmailAccount $a) => $a->effectiveDelayRange() !== null)->count();

        $quota_sent_today = $activeAccounts->sum(fn (EmailAccount $a) => $a->sentTodayCount());
        $cappedAccounts = $activeAccounts->filter(fn (EmailAccount $a) => $a->effectiveDailyLimit() !== null);
        $quota_daily_cap = $cappedAccounts->isNotEmpty()
            ? $cappedAccounts->sum(fn (EmailAccount $a) => (int) $a->effectiveDailyLimit())
            : null;
        $quota_used_pct = ($quota_daily_cap && $quota_daily_cap > 0)
            ? (int) min(100, round(($quota_sent_today / $quota_daily_cap) * 100))
            : 0;

        $warmup_sent_today = WarmupLog::whereDate('created_at', today())
            ->whereIn('status', ['queued', 'sent', 'replied'])
            ->count();
        $warmup_replied_total = WarmupLog::where('status', 'replied')->count();

        $unibox_unread = InboxMessage::visibleInUnibox()->inbound()->unread()->count();
        $unibox_total = InboxMessage::visibleInUnibox()->inbound()->where('is_archived', false)->count();

        return view('home', compact(
            'total_time',
            'total_sent',
            'campaign_sent',
            'individual_sent',
            'total_user',
            'total_email_accounts',
            'operations',
            'active_campaigns',
            'total_contacts',
            'active_contacts',
            'total_tags',
            'recent_contacts',
            'emails_sent_today',
            'active_inboxes',
            'imap_connected_inboxes',
            'warming_inboxes',
            'randomized_inboxes',
            'quota_sent_today',
            'quota_daily_cap',
            'quota_used_pct',
            'warmup_sent_today',
            'warmup_replied_total',
            'unibox_unread',
            'unibox_total'
        ));
    }

    public function savedTemplates()
    {
        return redirect()->route('email-templates.index');
    }
}
