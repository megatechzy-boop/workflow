<?php

use App\Http\Controllers\Admin\MailTestController;
use App\Http\Controllers\Admin\ProblemController;
use App\Http\Controllers\Admin\BillingController;
use App\Http\Controllers\Admin\ExpenseController;
use App\Http\Controllers\Admin\PackageController;
use App\Http\Controllers\Admin\ReviewTemplateController;
use App\Http\Controllers\Admin\SalaryController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AdController;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\AudienceController;
use App\Http\Controllers\PixelController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CalendarImportController;
use App\Http\Controllers\CalendarItemController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ContentController;
use App\Http\Controllers\CustomerBillController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GbpPostController;
use App\Http\Controllers\GoogleController;
use App\Http\Controllers\CrmDashboardController;
use App\Http\Controllers\CrmLeadController;
use App\Http\Controllers\SalesDocumentController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\LeaderboardController;
use App\Http\Controllers\MetaController;
use App\Http\Controllers\MetaInboxController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\TaskController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

// Public forms (no login): website enquiry, and each client's private onboarding link
Route::view('privacy', 'legal.privacy')->name('privacy');

// Meta fetches post media from short-lived signed links (no login)
Route::get('meta/media/{media}', [MetaController::class, 'media'])->middleware('signed')->name('meta.media');
Route::get('gbp/media/{post}', [GbpPostController::class, 'media'])->middleware('signed')->name('gbp.media');
// WhatsApp Cloud API webhook (Meta signs each POST with the app secret)
Route::get('webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->name('whatsapp.webhook');
Route::post('webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])->middleware('throttle:600,1');
Route::post('webhooks/cashfree', [\App\Http\Controllers\PayController::class, 'cashfreeWebhook'])->middleware('throttle:600,1');
Route::post('webhooks/razorpay', [\App\Http\Controllers\PayController::class, 'webhook'])->middleware('throttle:600,1');
// A bill's "Pay online" page for the client (signed link from the bill / WhatsApp, no login)
Route::get('pay/{invoice}', [\App\Http\Controllers\PayController::class, 'show'])->middleware('signed')->name('pay.show');
Route::post('pay/{invoice}/order', [\App\Http\Controllers\PayController::class, 'order'])->middleware(['signed', 'throttle:20,1'])->name('pay.order');
// A bill / receipt sent to the client on WhatsApp (signed link, no login; PDF download + UPI QR + Pay online)
Route::get('bill/{invoice}', [\App\Http\Controllers\CustomerBillController::class, 'publicInvoice'])->middleware(['signed', 'throttle:60,1'])->name('bill.public');
Route::get('receipt/{payment}', [\App\Http\Controllers\CustomerBillController::class, 'publicReceipt'])->middleware(['signed', 'throttle:60,1'])->name('receipt.public');
Route::post('pay/{invoice}/done', [\App\Http\Controllers\PayController::class, 'done'])->middleware(['signed', 'throttle:20,1'])->name('pay.done');
Route::post('webhooks/website-lead', [LeadController::class, 'website'])->middleware('throttle:30,1')->name('webhooks.website-lead');
Route::get('enquiry', [LeadController::class, 'form'])->name('enquiry.form');
Route::post('enquiry', [LeadController::class, 'submit'])->middleware('throttle:5,1')->name('enquiry.submit');
Route::get('enquiry/thanks', [LeadController::class, 'thanks'])->name('enquiry.thanks');
// ₹499 Instagram audit: form → lead → Cashfree (signed link of the order) → the website's thank-you page
Route::get('audit', [\App\Http\Controllers\AuditController::class, 'form'])->name('audit.form');
Route::post('audit', [\App\Http\Controllers\AuditController::class, 'submit'])->middleware('throttle:10,1')->name('audit.submit');
Route::get('audit/{order}', [\App\Http\Controllers\AuditController::class, 'pay'])->middleware(['signed', 'throttle:60,1'])->name('audit.pay');
Route::post('audit/{order}/checkout', [\App\Http\Controllers\AuditController::class, 'checkout'])->middleware(['signed', 'throttle:20,1'])->name('audit.checkout');
Route::get('onboarding/thanks', [OnboardingController::class, 'thanks'])->name('onboarding.thanks');
Route::get('onboarding/{token}', [OnboardingController::class, 'form'])->name('onboarding.form');
Route::post('onboarding/{token}', [OnboardingController::class, 'submit'])->middleware('throttle:10,1')->name('onboarding.submit');

Route::get('/dashboard', DashboardController::class)->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');

    // Content calendar (permissions in CalendarPolicy)
    Route::resource('calendars', CalendarController::class)->except(['edit', 'update']);
    Route::post('calendars/{calendar}/submit', [CalendarController::class, 'submit'])->name('calendars.submit');
    Route::post('calendars/{calendar}/review', [CalendarController::class, 'review'])->name('calendars.review');
    Route::post('calendars/{calendar}/items-review', [CalendarController::class, 'reviewItemsBulk'])->name('calendars.items.reviewBulk');
    Route::post('calendars/{calendar}/items/{item}/review', [CalendarController::class, 'reviewItem'])->scopeBindings()->name('calendars.items.review');
    Route::post('calendars/{calendar}/assign', [TaskController::class, 'assign'])->name('calendars.assign');
    Route::get('tasks', [TaskController::class, 'index'])->name('tasks.index');
    Route::get('tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
    Route::post('tasks/{task}/reshoot', [\App\Http\Controllers\ReshootController::class, 'store'])->name('tasks.reshoot.store');
    Route::delete('tasks/{task}/reshoot', [\App\Http\Controllers\ReshootController::class, 'destroy'])->name('tasks.reshoot.destroy');

    // Content upload + approval (permissions in ContentPolicy)
    Route::post('tasks/{task}/contents', [ContentController::class, 'store'])->name('tasks.contents.store');
    Route::get('contents', [ContentController::class, 'index'])->name('contents.index');
    Route::post('contents/bulk-approve', [ContentController::class, 'bulkApprove'])->name('contents.bulkApprove');
    Route::get('contents/{content}', [ContentController::class, 'show'])->name('contents.show');
    Route::post('contents/{content}/resubmit', [ContentController::class, 'resubmit'])->name('contents.resubmit');
    Route::post('contents/{content}/replace', [ContentController::class, 'replace'])->name('contents.replace');
    Route::post('contents/{content}/review', [ContentController::class, 'review'])->name('contents.review');
    Route::post('contents/{content}/comments', [ContentController::class, 'comment'])->name('contents.comment');
    Route::post('contents/{content}/caption', [ContentController::class, 'updateCaption'])->name('contents.caption');
    Route::post('contents/{content}/caption-ai', [ContentController::class, 'aiCaption'])->name('contents.captionAi');
    Route::post('contents/{content}/customer-review', [ContentController::class, 'customerReview'])->name('contents.customerReview');
    Route::get('quick-post', [ContentController::class, 'quickCreate'])->name('contents.quick');
    Route::post('quick-post', [ContentController::class, 'quickStore'])->name('contents.quickStore');
    Route::post('contents/{content}/status', [ContentController::class, 'markStatus'])->name('contents.status');
    Route::post('contents/{content}/reopen', [ContentController::class, 'reopen'])->name('contents.reopen');
    Route::post('contents/{content}/send-back', [ContentController::class, 'sendBack'])->name('contents.sendBack');
    Route::post('contents/{content}/meta', [MetaController::class, 'publish'])->name('contents.meta');
    Route::delete('contents/{content}/meta', [MetaController::class, 'unschedule'])->name('contents.meta.unschedule');
    Route::post('meta-posts/{metaPost}/boost', [MetaController::class, 'boost'])->name('contents.boost');
    // Paths avoid the words "ads" and "pixel": ad blockers stop such links and the app then shows "offline"
    Route::get('campaigns', [AdController::class, 'index'])->name('ads.index');
    Route::get('campaigns/create', [AdController::class, 'create'])->name('ads.create');
    Route::post('campaigns', [AdController::class, 'store'])->name('ads.store');
    Route::post('campaigns/{ad}/status', [AdController::class, 'status'])->name('ads.status');
    Route::get('audiences', [AudienceController::class, 'index'])->name('ads.audiences');
    Route::post('audiences', [AudienceController::class, 'store'])->name('ads.audiences.store');
    Route::delete('audiences/{audience}', [AudienceController::class, 'destroy'])->name('ads.audiences.destroy');
    Route::get('site-code', [PixelController::class, 'index'])->name('ads.pixel');
    Route::post('site-code/{client}', [PixelController::class, 'store'])->name('ads.pixel.store');
    Route::post('site-code/{client}/conversions', [PixelController::class, 'conversion'])->name('ads.pixel.conversion');
    Route::get('comments', [MetaInboxController::class, 'comments'])->name('meta.comments');
    Route::post('comments/{comment}/reply', [MetaInboxController::class, 'reply'])->name('meta.comments.reply');
    Route::post('comments/{comment}/ai', [MetaInboxController::class, 'aiReply'])->name('meta.comments.ai');
    Route::post('comments/{comment}/ignore', [MetaInboxController::class, 'ignore'])->name('meta.comments.ignore');
    Route::get('meta-leads', [MetaInboxController::class, 'leads'])->name('meta.leads');
    Route::get('meta-leads/export', [MetaInboxController::class, 'exportLeads'])->name('meta.leads.export');
    Route::get('reviews', [ReviewController::class, 'index'])->name('reviews.index');
    Route::get('review-qr', [ReviewController::class, 'qr'])->name('reviews.qr');
    Route::post('reviews/{review}/reply', [ReviewController::class, 'reply'])->name('reviews.reply');
    Route::post('reviews/{review}/ignore', [ReviewController::class, 'ignore'])->name('reviews.ignore');
    Route::post('reviews/{review}/ai', [ReviewController::class, 'aiReply'])->name('reviews.ai');
    Route::post('reviews/backfill/{client}', [ReviewController::class, 'backfill'])->name('reviews.backfill');
    Route::resource('gbp-posts', GbpPostController::class)->except('show');
    Route::get('gbp-posts/{gbpPost}/image', [GbpPostController::class, 'image'])->name('gbp-posts.image');
    Route::post('contents/{content}/gbp', [GbpPostController::class, 'fromContent'])->name('contents.gbp');
    Route::post('contents/{content}/gbp-ai', [GbpPostController::class, 'contentAi'])->name('contents.gbpAi');
    Route::put('meta-leads/{lead}', [MetaInboxController::class, 'updateLead'])->name('meta.leads.update');
    Route::post('meta-leads/{lead}/remarks', [MetaInboxController::class, 'remark'])->name('meta.leads.remark');
    Route::get('media/{media}', [ContentController::class, 'media'])->name('media.show');
    Route::get('media/{media}/download', [ContentController::class, 'download'])->name('media.download');
    Route::get('media/{media}/thumb', [\App\Http\Controllers\VideoThumbController::class, 'showMedia'])->name('media.thumb');
    Route::post('media/{media}/thumb', [\App\Http\Controllers\VideoThumbController::class, 'storeMedia'])->name('media.thumb.store');
    Route::get('contents/{content}/download-all', [ContentController::class, 'downloadAll'])->name('contents.downloadAll');
    Route::post('contents/{content}/comments/{comment}/fixed', [ContentController::class, 'toggleFixed'])->name('contents.comments.fixed');
    Route::get('leaderboard', [LeaderboardController::class, 'index'])->name('leaderboard');
    Route::get('whatsapp', [WhatsAppController::class, 'index'])->name('whatsapp.index');
    Route::post('whatsapp/new', [WhatsAppController::class, 'newChat'])->name('whatsapp.new');
    Route::get('whatsapp/file/{message}', [WhatsAppController::class, 'media'])->name('whatsapp.media');
    Route::get('whatsapp/lead/{lead}', [WhatsAppController::class, 'lead'])->name('whatsapp.lead');
    Route::get('whatsapp/{chat}', [WhatsAppController::class, 'show'])->name('whatsapp.show');
    Route::get('whatsapp/{chat}/poll', [WhatsAppController::class, 'poll'])->name('whatsapp.poll');
    Route::post('whatsapp/{chat}/send', [WhatsAppController::class, 'send'])->name('whatsapp.send');
    Route::post('whatsapp/{chat}/template', [WhatsAppController::class, 'template'])->name('whatsapp.template');
    Route::post('whatsapp/{chat}/done', [\App\Http\Controllers\WhatsAppToolsController::class, 'done'])->name('whatsapp.done');
    Route::post('whatsapp/{chat}/assign', [\App\Http\Controllers\WhatsAppToolsController::class, 'assign'])->name('whatsapp.assign');
    Route::post('whatsapp/{chat}/lead', [\App\Http\Controllers\WhatsAppToolsController::class, 'addLead'])->name('whatsapp.add-lead');
    Route::post('whatsapp/{chat}/bill/{invoice}', [\App\Http\Controllers\WhatsAppToolsController::class, 'bill'])->name('whatsapp.bill');
    Route::post('whatsapp/{chat}/document', [\App\Http\Controllers\WhatsAppToolsController::class, 'document'])->name('whatsapp.document');
    Route::post('whatsapp/{chat}/ai', [\App\Http\Controllers\WhatsAppToolsController::class, 'ai'])->middleware('throttle:10,1')->name('whatsapp.ai');
    Route::get('schedule', [ScheduleController::class, 'index'])->name('schedule');
    Route::get('reports/monthly', [ReportController::class, 'monthly'])->name('reports.monthly');
    Route::get('reports/posting', [ReportController::class, 'posting'])->name('reports.posting');
    Route::get('reports/campaigns', [ReportController::class, 'ads'])->name('reports.ads');
    Route::get('reports/leads', [ReportController::class, 'leads'])->name('reports.leads');
    Route::get('reports/google', [ReportController::class, 'google'])->name('reports.google');
    Route::get('calendars/{calendar}/import', [CalendarImportController::class, 'create'])->name('calendars.import');
    Route::post('calendars/{calendar}/import', [CalendarImportController::class, 'store'])->name('calendars.import.store');

    // Brand library (customer/team photos-videos)
    Route::get('assets', [AssetController::class, 'index'])->name('assets.index');
    Route::post('assets', [AssetController::class, 'store'])->name('assets.store');
    Route::get('assets/zip', [AssetController::class, 'zip'])->middleware('throttle:20,1')->name('assets.zip');
    Route::post('assets/bulk', [AssetController::class, 'bulk'])->name('assets.bulk');
    Route::get('assets/{asset}', [AssetController::class, 'show'])->name('assets.show');
    Route::get('assets/{asset}/download', [AssetController::class, 'download'])->name('assets.download');
    Route::get('assets/{asset}/thumb', [\App\Http\Controllers\VideoThumbController::class, 'showAsset'])->name('assets.thumb');
    Route::post('assets/{asset}/thumb', [\App\Http\Controllers\VideoThumbController::class, 'storeAsset'])->name('assets.thumb.store');
    Route::patch('assets/{asset}', [AssetController::class, 'rename'])->name('assets.rename');
    Route::patch('assets/{asset}/post', [AssetController::class, 'link'])->name('assets.link');
    Route::post('assets/{asset}/pin', [AssetController::class, 'pin'])->name('assets.pin');
    Route::delete('assets/{asset}', [AssetController::class, 'destroy'])->name('assets.destroy');

    Route::get('check-in', [AttendanceController::class, 'gate'])->name('attendance.gate');
    Route::post('attendance/check-in', [AttendanceController::class, 'checkIn'])->name('attendance.checkIn');
    Route::post('attendance/check-out', [AttendanceController::class, 'checkOut'])->name('attendance.checkOut');
    Route::post('daily-tasks/{dailyTask}/done', [\App\Http\Controllers\DailyTaskCheckController::class, 'store'])->name('daily-tasks.done');
    Route::delete('daily-tasks/{dailyTask}/done', [\App\Http\Controllers\DailyTaskCheckController::class, 'destroy'])->name('daily-tasks.undo');

    Route::post('push-subscriptions', [PushSubscriptionController::class, 'store'])->name('push.store');
    Route::delete('push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push.destroy');

    // Group chat (room = team | client:{id} | internal:{id})
    Route::get('chat', [ChatController::class, 'index'])->name('chat.index');
    Route::get('chat/{room}/messages', [ChatController::class, 'poll'])->where('room', '[a-z]+(:[0-9]+)?')->name('chat.poll');
    Route::post('chat/{room}/messages', [ChatController::class, 'store'])->where('room', '[a-z]+(:[0-9]+)?')->name('chat.store');
    Route::get('chat/attachment/{message}', [ChatController::class, 'attachment'])->name('chat.attachment');
    Route::delete('chat/message/{message}', [ChatController::class, 'destroy'])->name('chat.destroy');
    Route::get('chat/message/{message}/seen', [ChatController::class, 'seen'])->name('chat.seen');
    Route::post('chat/message/{message}/pin', [ChatController::class, 'pin'])->name('chat.pin');
    Route::post('chat/{room}/mute', [ChatController::class, 'mute'])->where('room', '[a-z]+(:[0-9]+)?')->name('chat.mute');
    Route::get('chat/{room}/posts', [ChatController::class, 'posts'])->where('room', '[a-z]+(:[0-9]+)?')->name('chat.posts');
    Route::get('chat/{room}/media', [ChatController::class, 'media'])->where('room', '[a-z]+(:[0-9]+)?')->name('chat.media');

    Route::get('my-bills/{invoice}', [CustomerBillController::class, 'invoice'])->name('my.invoice');
    Route::get('my-receipts/{payment}', [CustomerBillController::class, 'receipt'])->name('my.receipt');

    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/{id}', [NotificationController::class, 'open'])->name('notifications.open');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.readAll');
    Route::resource('calendars.items', CalendarItemController::class)->except(['index', 'show'])->scoped();
});

Route::middleware(['auth', 'permission:manage_clients'])->group(function () {
    Route::resource('clients', ClientController::class)->except('show');
    Route::post('clients/{client}/onboarding-link', [OnboardingController::class, 'makeLink'])->name('clients.onboardingLink');
    Route::get('leads', [LeadController::class, 'index'])->name('leads.index');
    Route::post('leads/{lead}/convert', [LeadController::class, 'convert'])->name('leads.convert');
});

// Sales > Email: the shared sales@ mailbox (Admin + people with "Sales email")
Route::middleware(['auth', 'permission:sales_email'])->prefix('crm/email')->name('crm.email.')->group(function () {
    Route::get('/', [\App\Http\Controllers\SalesEmailController::class, 'index'])->name('index');
    Route::get('new', [\App\Http\Controllers\SalesEmailController::class, 'create'])->name('create');
    Route::post('/', [\App\Http\Controllers\SalesEmailController::class, 'send'])->middleware('throttle:20,1')->name('send');
    Route::get('file/{email}/{index}', [\App\Http\Controllers\SalesEmailController::class, 'file'])->whereNumber('index')->name('file');
    Route::get('with/{address}', [\App\Http\Controllers\SalesEmailController::class, 'show'])->where('address', '[^/]+')->name('show');
});

// CRM: Sales Executives (own leads) and Admin (all leads, assigns)
Route::middleware(['auth', 'permission:crm_access'])->prefix('crm')->name('crm.')->group(function () {
    Route::get('dashboard', CrmDashboardController::class)->name('dashboard');
    Route::get('leads', [CrmLeadController::class, 'index'])->name('leads.index');
    Route::get('leads/create', [CrmLeadController::class, 'create'])->name('leads.create');
    Route::post('leads', [CrmLeadController::class, 'store'])->name('leads.store');
    Route::get('leads/{lead}', [CrmLeadController::class, 'show'])->name('leads.show');
    Route::get('leads/{lead}/edit', [CrmLeadController::class, 'edit'])->name('leads.edit');
    Route::put('leads/{lead}', [CrmLeadController::class, 'update'])->name('leads.update');
    Route::post('leads/{lead}/stage', [CrmLeadController::class, 'stage'])->name('leads.stage');
    Route::post('leads/{lead}/notes', [CrmLeadController::class, 'note'])->name('leads.notes');
    Route::post('leads/{lead}/assign', [CrmLeadController::class, 'assign'])->name('leads.assign');
    Route::post('leads/{lead}/follow-ups', [CrmLeadController::class, 'storeFollowUp'])->name('leads.follow-ups.store');
    Route::post('follow-ups/{followUp}/done', [CrmLeadController::class, 'doneFollowUp'])->name('follow-ups.done');
    Route::post('audits/{order}/sent', [\App\Http\Controllers\AuditController::class, 'sent'])->name('audits.sent');
    Route::post('audits/{order}/refunded', [\App\Http\Controllers\AuditController::class, 'refunded'])->name('audits.refunded');
    Route::get('follow-ups', [CrmLeadController::class, 'followUps'])->name('follow-ups.index');
    Route::post('follow-ups/{followUp}/whatsapp', [CrmLeadController::class, 'remindFollowUp'])->name('follow-ups.whatsapp');
    // Sales > Documents: common files for the sales team (Admin uploads, renames, deletes)
    Route::get('documents', [SalesDocumentController::class, 'index'])->name('documents.index');
    Route::post('documents', [SalesDocumentController::class, 'store'])->name('documents.store');
    Route::put('documents/{document}', [SalesDocumentController::class, 'update'])->name('documents.update');
    Route::delete('documents/{document}', [SalesDocumentController::class, 'destroy'])->name('documents.destroy');
    Route::get('documents/{document}/file', [SalesDocumentController::class, 'file'])->name('documents.file');
});
// A sales document sent to a client on WhatsApp: signed link (7 days), no login
Route::get('d/{document}', [SalesDocumentController::class, 'public'])->middleware(['signed', 'throttle:60,1'])->name('sales-documents.public');

// The browser reports an upload that broke on the way (Settings > Problem log)
Route::post('upload-chunk', [\App\Http\Controllers\UploadChunkController::class, 'store'])->middleware(['auth', 'throttle:600,1'])->name('uploads.chunk');
Route::post('problems/upload', [ProblemController::class, 'upload'])->middleware(['auth', 'throttle:20,1'])->name('problems.upload');

// Client brief: also for Social Media Managers (checked in the controller)
Route::get('clients/{client}/brief', [OnboardingController::class, 'brief'])->middleware('auth')->name('clients.brief');

Route::middleware(['auth', 'permission:manage_users'])->prefix('admin')->name('admin.')->group(function () {
    Route::resource('users', UserController::class)->except('show');
});

// Only Admins can change role permissions
Route::middleware(['auth', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
    Route::put('roles', [RoleController::class, 'update'])->name('roles.update');
    Route::post('mail-test', MailTestController::class)->name('mail.test');
    Route::get('problems', [ProblemController::class, 'index'])->name('problems.index');
    Route::get('storage', [\App\Http\Controllers\Admin\StorageController::class, 'index'])->name('storage.index');
    Route::get('payments', [\App\Http\Controllers\Admin\PaymentSettingsController::class, 'index'])->name('payments.index');
    Route::post('payments/check', [\App\Http\Controllers\Admin\PaymentSettingsController::class, 'check'])->middleware('throttle:10,1')->name('payments.check');
    Route::post('problems/{problem}/solve', [ProblemController::class, 'solve'])->name('problems.solve');
    Route::resource('packages', PackageController::class)->except('show');
    Route::get('meta', [MetaController::class, 'index'])->name('meta.index');
    Route::get('meta/connect', [MetaController::class, 'connect'])->name('meta.connect');
    Route::get('meta/callback', [MetaController::class, 'callback'])->name('meta.callback');
    Route::get('whatsapp', [WhatsAppController::class, 'settings'])->name('whatsapp.settings');
    Route::post('whatsapp/connect', [WhatsAppController::class, 'connect'])->name('whatsapp.connect');
    Route::post('whatsapp/linked', [WhatsAppController::class, 'linked'])->name('whatsapp.linked');
    Route::post('whatsapp/templates/ready', [WhatsAppController::class, 'readyTemplates'])->name('whatsapp.templates.ready');
    Route::post('whatsapp/templates', [WhatsAppController::class, 'storeTemplate'])->name('whatsapp.templates.store');
    Route::delete('whatsapp/templates', [WhatsAppController::class, 'destroyTemplate'])->name('whatsapp.templates.destroy');
    Route::put('whatsapp/menu', [\App\Http\Controllers\WhatsAppToolsController::class, 'menu'])->name('whatsapp.menu');
    Route::post('whatsapp/replies', [\App\Http\Controllers\WhatsAppToolsController::class, 'storeReply'])->name('whatsapp.replies.store');
    Route::put('whatsapp/replies/{reply}', [\App\Http\Controllers\WhatsAppToolsController::class, 'updateReply'])->name('whatsapp.replies.update');
    Route::delete('whatsapp/replies/{reply}', [\App\Http\Controllers\WhatsAppToolsController::class, 'destroyReply'])->name('whatsapp.replies.destroy');
    Route::get('google', [GoogleController::class, 'index'])->name('google.index');
    Route::get('google/connect', [GoogleController::class, 'connect'])->name('google.connect');
    Route::post('google/refresh', [GoogleController::class, 'refresh'])->name('google.refresh');
    Route::post('google/sync-reviews', [GoogleController::class, 'syncReviews'])->name('google.syncReviews');
    Route::put('google/locations/{location}', [GoogleController::class, 'link'])->name('google.link');
    Route::resource('review-templates', ReviewTemplateController::class)->except(['show', 'destroy']);
    Route::post('review-templates/{reviewTemplate}/duplicate', [ReviewTemplateController::class, 'duplicate'])->name('review-templates.duplicate');

    // Module 7: office (Admin only)
    Route::get('attendance', [AttendanceController::class, 'index'])->name('attendance.index');
    Route::get('daily-tasks', [\App\Http\Controllers\Admin\DailyTaskController::class, 'index'])->name('daily-tasks.index');
    Route::post('daily-tasks', [\App\Http\Controllers\Admin\DailyTaskController::class, 'store'])->name('daily-tasks.store');
    Route::post('daily-tasks/ready', [\App\Http\Controllers\Admin\DailyTaskController::class, 'storeReady'])->name('daily-tasks.ready');
    Route::put('daily-tasks/{dailyTask}', [\App\Http\Controllers\Admin\DailyTaskController::class, 'update'])->name('daily-tasks.update');
    Route::delete('daily-tasks/{dailyTask}', [\App\Http\Controllers\Admin\DailyTaskController::class, 'destroy'])->name('daily-tasks.destroy');
    Route::post('attendance', [AttendanceController::class, 'update'])->name('attendance.update');
    Route::get('salary', [SalaryController::class, 'index'])->name('salary.index');
    Route::put('salary/{user}', [SalaryController::class, 'setSalary'])->name('salary.set');
    Route::post('salary/{user}/pay', [SalaryController::class, 'pay'])->name('salary.pay');
    Route::delete('salary/{user}/pay', [SalaryController::class, 'unpay'])->name('salary.unpay');
    Route::get('billing', [BillingController::class, 'index'])->name('billing.index');
    Route::post('billing/generate', [BillingController::class, 'generate'])->name('billing.generate');
    Route::get('billing/create', [BillingController::class, 'create'])->name('billing.create');
    Route::post('billing', [BillingController::class, 'store'])->name('billing.store');
    Route::post('billing/send-all', [BillingController::class, 'sendAll'])->name('billing.sendAll');
    Route::get('billing/{invoice}', [BillingController::class, 'show'])->name('billing.show');
    Route::get('billing/{invoice}/edit', [BillingController::class, 'edit'])->name('billing.edit');
    Route::put('billing/{invoice}', [BillingController::class, 'update'])->name('billing.update');
    Route::post('billing/{invoice}/send', [BillingController::class, 'send'])->name('billing.send');
    Route::delete('billing/{invoice}', [BillingController::class, 'destroy'])->name('billing.destroy');
    Route::put('billing/{invoice}/amount', [BillingController::class, 'amount'])->name('billing.amount');
    Route::post('billing/{invoice}/payments', [BillingController::class, 'pay'])->name('billing.pay');
    Route::get('receipts/{payment}', [BillingController::class, 'receipt'])->name('billing.receipt');
    Route::post('billing/{invoice}/whatsapp', [BillingController::class, 'whatsappInvoice'])->name('billing.whatsapp');
    Route::post('receipts/{payment}/whatsapp', [BillingController::class, 'whatsappReceipt'])->name('billing.receipt.whatsapp');
    Route::delete('receipts/{payment}', [BillingController::class, 'destroyPayment'])->name('billing.receipt.destroy');
    Route::get('expenses', [ExpenseController::class, 'index'])->name('expenses.index');
    Route::post('expenses', [ExpenseController::class, 'store'])->name('expenses.store');
    Route::delete('expenses/{expense}', [ExpenseController::class, 'destroy'])->name('expenses.destroy');
});

// Google OAuth comes back here (this exact URL is set in Google Cloud: /google/callback)
Route::get('google/callback', [GoogleController::class, 'callback'])->middleware(['auth', 'role:admin'])->name('google.callback');

require __DIR__.'/auth.php';
