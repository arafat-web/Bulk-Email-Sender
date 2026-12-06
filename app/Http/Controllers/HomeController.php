<?php

namespace App\Http\Controllers;

use App\Models\ContactTag;
use App\Models\EmailAccount;
use App\Models\EmailContact;
use App\Models\OneTimeSender;
use App\Models\User;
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
            'emails_sent_today'
        ));
    }

    public function savedTemplates()
    {
        return redirect()->route('email-templates.index');
    }
}
