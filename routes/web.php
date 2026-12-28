<?php

use App\Http\Controllers\CampaignTrackerController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\ContactTagController;
use App\Http\Controllers\EmailAccountController;
use App\Http\Controllers\EmailKeywordController;
use App\Http\Controllers\EmailTemplateController;
use App\Http\Controllers\EmailTrackingController;
use App\Http\Controllers\GreenApiInstanceController;
use App\Http\Controllers\GreenApiWebhookController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\IndividualEmailController;
use App\Http\Controllers\InstantCampaignController;
use App\Http\Controllers\MessagingCampaignController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\UniboxController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Controllers\WarmupController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

// Route::get('/', function () {
//     return view('home');
// });

Auth::routes(['register' => false, 'verify' => false, 'reset' => false]);

// All application routes require authentication
Route::middleware('auth')->group(function () {
    // Dashboard & Home Routes
    Route::get('/', [HomeController::class, 'index'])->name('home');
    Route::get('/instant/campaign', [InstantCampaignController::class, 'create'])->name('instant.campaign.create');
    Route::post('/instant/campaign', [InstantCampaignController::class, 'import'])->middleware('throttle:5,1')->name('instant.campaign.import');
    Route::get('/saved/templates', [HomeController::class, 'savedTemplates'])->name('saved.templates');

    // Email Account Management Routes
    Route::resource('email-accounts', EmailAccountController::class)->except(['show']);
    Route::post('/email-accounts/{emailAccount}/set-default', [EmailAccountController::class, 'setDefault'])->name('email-accounts.set-default');
    Route::post('/email-accounts/{emailAccount}/toggle-active', [EmailAccountController::class, 'toggleActive'])->name('email-accounts.toggle-active');
    Route::post('/email-accounts/{emailAccount}/test', [EmailAccountController::class, 'test'])->name('email-accounts.test');

    // Email Template Management Routes
    Route::resource('email-templates', EmailTemplateController::class);
    Route::post('/email-templates/{emailTemplate}/toggle-active', [EmailTemplateController::class, 'toggleActive'])->name('email-templates.toggle-active');
    Route::post('/email-templates/{emailTemplate}/duplicate', [EmailTemplateController::class, 'duplicate'])->name('email-templates.duplicate');
    Route::get('/api/email-templates/{emailTemplate}', [EmailTemplateController::class, 'getTemplate'])->name('email-templates.get');

    // Keyword Config — admin-defined dynamic placeholders like [company_name], [name], [phone], [email]
    Route::resource('keywords', EmailKeywordController::class)->except(['show']);
    Route::post('/keywords/{keyword}/toggle-active', [EmailKeywordController::class, 'toggleActive'])->name('keywords.toggle-active');
    Route::post('/keywords/preview', [EmailKeywordController::class, 'preview'])->name('keywords.preview');
    Route::get('/api/keywords', [EmailKeywordController::class, 'list'])->name('keywords.list');

    // Profile Management Routes
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('/settings/password', [ProfileController::class, 'showPasswordForm'])->name('settings.password');
    Route::put('/settings/password', [ProfileController::class, 'updatePassword'])->name('settings.password.update');

    // Individual Email Routes
    Route::get('/individual-emails', [IndividualEmailController::class, 'create'])->name('individual-emails.create');
    Route::post('/individual-emails/send', [IndividualEmailController::class, 'send'])->middleware('throttle:10,1')->name('individual-emails.send');
    Route::post('/individual-emails/validate', [IndividualEmailController::class, 'validateEmails'])->middleware('throttle:30,1')->name('individual-emails.validate');

    // Contact Management Routes
    Route::get('/contacts/import/form', [ContactController::class, 'importForm'])->name('contacts.import.form');
    Route::post('/contacts/import', [ContactController::class, 'import'])->name('contacts.import');
    Route::post('/contacts/bulk-action', [ContactController::class, 'bulkAction'])->name('contacts.bulk-action');
    Route::post('/contacts/verify-whatsapp', [ContactController::class, 'verifyWhatsapp'])->middleware('throttle:20,1')->name('contacts.verify-whatsapp');
    Route::get('/contacts/ids', [ContactController::class, 'ids'])->name('contacts.ids');
    Route::get('/contacts/export', [ContactController::class, 'export'])->name('contacts.export');
    Route::resource('contacts', ContactController::class);

    // Realtime campaign tracker — live counters, per-recipient status, retry.
    Route::get('/campaigns/failures', [CampaignTrackerController::class, 'failures'])->name('campaigns.failures');
    Route::post('/campaigns/failures/sync', [CampaignTrackerController::class, 'syncFailures'])->name('campaigns.failures.sync');
    Route::post('/campaigns/failures/retry-all', [CampaignTrackerController::class, 'retryAllFailures'])->name('campaigns.failures.retry-all');
    Route::post('/campaigns/failures/forget-all', [CampaignTrackerController::class, 'forgetAllFailures'])->name('campaigns.failures.forget-all');
    Route::get('/campaigns', [CampaignTrackerController::class, 'index'])->name('campaigns.index');
    Route::get('/campaigns/{campaign}', [CampaignTrackerController::class, 'show'])->name('campaigns.show');
    Route::get('/campaigns/{campaign}/live', [CampaignTrackerController::class, 'live'])->name('campaigns.live');
    Route::get('/campaigns/{campaign}/feed', [CampaignTrackerController::class, 'feed'])->name('campaigns.feed');
    Route::get('/campaigns/{campaign}/export', [CampaignTrackerController::class, 'export'])->name('campaigns.export');
    Route::get('/campaigns/{campaign}/report', [CampaignTrackerController::class, 'report'])->name('campaigns.report');
    Route::post('/campaigns/{campaign}/retry-failed', [CampaignTrackerController::class, 'retryFailed'])->name('campaigns.retry-failed');

    // Contact Tag Management Routes
    Route::resource('tags', ContactTagController::class)->except(['show']);

    // Unibox (Unified Inbox for replies across all connected IMAP accounts)
    Route::get('/unibox', [UniboxController::class, 'index'])->name('unibox.index');
    Route::post('/unibox/sync', [UniboxController::class, 'sync'])->name('unibox.sync');
    Route::post('/unibox/{message}/reply', [UniboxController::class, 'reply'])->name('unibox.reply');
    Route::post('/unibox/{message}/toggle-read', [UniboxController::class, 'toggleRead'])->name('unibox.toggle-read');
    Route::post('/unibox/{message}/toggle-star', [UniboxController::class, 'toggleStar'])->name('unibox.toggle-star');
    Route::post('/unibox/{message}/toggle-archive', [UniboxController::class, 'toggleArchive'])->name('unibox.toggle-archive');
    Route::delete('/unibox/{message}', [UniboxController::class, 'destroy'])->name('unibox.destroy');

    // Automated Email Warmup & Per-Inbox Throttle Dashboard
    Route::get('/warmup', [WarmupController::class, 'index'])->name('warmup.index');
    Route::post('/warmup/run', [WarmupController::class, 'runNow'])->name('warmup.run');
    Route::post('/warmup/{emailAccount}/toggle', [WarmupController::class, 'toggle'])->name('warmup.toggle');
    Route::put('/warmup/{emailAccount}/settings', [WarmupController::class, 'updateSettings'])->name('warmup.settings');

    // GREEN-API Unified Channel Instances (WhatsApp / Telegram / MAX)
    Route::resource('green-api-instances', GreenApiInstanceController::class);
    Route::post('/green-api-instances/{greenApiInstance}/set-default', [GreenApiInstanceController::class, 'setDefault'])->name('green-api-instances.set-default');
    Route::post('/green-api-instances/{greenApiInstance}/toggle-active', [GreenApiInstanceController::class, 'toggleActive'])->name('green-api-instances.toggle-active');
    Route::post('/green-api-instances/{greenApiInstance}/status', [GreenApiInstanceController::class, 'checkStatus'])->name('green-api-instances.status');
    Route::get('/green-api-instances/{greenApiInstance}/qr', [GreenApiInstanceController::class, 'fetchQr'])->name('green-api-instances.qr');
    Route::post('/green-api-instances/{greenApiInstance}/link-phone', [GreenApiInstanceController::class, 'linkPhone'])->name('green-api-instances.link-phone');
    Route::post('/green-api-instances/{greenApiInstance}/reboot', [GreenApiInstanceController::class, 'reboot'])->name('green-api-instances.reboot');
    Route::post('/green-api-instances/{greenApiInstance}/logout', [GreenApiInstanceController::class, 'logoutInstance'])->name('green-api-instances.logout');
    Route::post('/green-api-instances/{greenApiInstance}/configure-webhook', [GreenApiInstanceController::class, 'configureWebhook'])->name('green-api-instances.configure-webhook');
    Route::post('/green-api-instances/{greenApiInstance}/test-send', [GreenApiInstanceController::class, 'testSend'])->middleware('throttle:15,1')->name('green-api-instances.test-send');
    Route::post('/green-api-instances/{greenApiInstance}/poll', [GreenApiInstanceController::class, 'pollNow'])->name('green-api-instances.poll');

    // GREEN-API Bulk Messaging Campaigns
    Route::resource('messaging-campaigns', MessagingCampaignController::class)->except(['edit', 'update']);
    Route::get('/messaging-campaigns/{messagingCampaign}/live', [MessagingCampaignController::class, 'live'])->name('messaging-campaigns.live');
    Route::post('/messaging-campaigns/{messagingCampaign}/pause', [MessagingCampaignController::class, 'pause'])->name('messaging-campaigns.pause');
    Route::post('/messaging-campaigns/{messagingCampaign}/resume', [MessagingCampaignController::class, 'resume'])->name('messaging-campaigns.resume');
    Route::post('/messaging-campaigns/{messagingCampaign}/retry-failed', [MessagingCampaignController::class, 'retryFailed'])->name('messaging-campaigns.retry-failed');
});

// Public unsubscribe routes (NO auth — recipients click from their inbox).
// GET shows a confirmation page, POST confirms, /one-click serves Gmail/Yahoo RFC 8058.
Route::get('/unsubscribe', [UnsubscribeController::class, 'show'])->name('unsubscribe.show');
Route::post('/unsubscribe', [UnsubscribeController::class, 'store'])->name('unsubscribe.store');
Route::post('/unsubscribe/one-click', [UnsubscribeController::class, 'oneClick'])->name('unsubscribe.one-click');

// Public open & click tracking endpoints (NO auth — hit from recipient inboxes).
Route::get('/t/o/{token}.png', [EmailTrackingController::class, 'open'])->where('token', '[A-Za-z0-9]+')->name('track.open');
Route::get('/t/c/{token}/{link}', [EmailTrackingController::class, 'click'])->where(['token' => '[A-Za-z0-9]+', 'link' => '[0-9]+'])->name('track.click');

// Public GREEN-API webhook endpoint (NO auth — verified via per-instance secret).
Route::post('/webhooks/green-api/{instance}/{secret}', [GreenApiWebhookController::class, 'handle'])
    ->name('webhooks.green-api');
