<?php

use App\Http\Controllers\Admin\Invoices\AdminInvoicePdfController;
use App\Http\Controllers\Admin\Proposals\ProposalPdfController;
use App\Http\Controllers\Client\ImageTools\BgRemovedImageController;
use App\Http\Controllers\Client\ImageTools\CompressedImageController;
use App\Http\Controllers\Client\Checkout\PricingCheckoutController;
use App\Http\Controllers\Client\Products\ProductDownloadController;
use App\Http\Controllers\Client\Payments\PurchasePaymentController;
use App\Http\Controllers\Client\QrCode\QrPreviewController;
use App\Http\Controllers\Client\QrCode\QrRecordImageController;
use App\Http\Controllers\Client\QrCode\QrScanController;
use App\Http\Controllers\Client\ImageTools\ResizedImageController;
use App\Http\Controllers\Client\Seo\SeoReportPdfController;
use App\Http\Controllers\Client\Payments\ServiceRenewalPaymentController;
use App\Http\Controllers\Client\Subscriptions\SubscriptionInvoiceController;
use App\Http\Controllers\Client\TempMail\TempMailAttachmentController;
use App\Http\Controllers\Client\QrCode\VcardQrImageController;
use App\Http\Controllers\Client\Whmcs\WhmcsSsoController;
use App\Http\Controllers\MetaPageViewController;
use App\Http\Controllers\NetworkLicenses\NetworkLicenseController;
use App\Http\Controllers\Shared\Invoices\PlanOrderInvoiceController;
use App\Http\Controllers\Shared\Uploads\UploadController;
use App\Http\Controllers\Shared\Invoices\WhmcsInvoiceController;
use App\Models\User;
use App\Services\SiteSitemap\SiteSitemap;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/uploads/{path}', UploadController::class)->where('path', '.*')->middleware('signed')->name('uploads.show');

/*
|--------------------------------------------------------------------------
| Email verification
|--------------------------------------------------------------------------
*/

Route::livewire('/email/verify', 'pages::client.auth.verify-email')->name('verification.notice');

Route::get('/email/verify/{id}/{hash}', function (Request $request, string $id, string $hash) {
    $user = User::findOrFail($id);

    if (! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
        abort(403);
    }

    if (! $request->hasValidSignature()) {
        abort(403);
    }

    if (! $user->hasVerifiedEmail()) {
        $user->markEmailAsVerified();
        event(new Verified($user));
    }

    return redirect()->route('verified.success');
})->middleware('signed')->name('verification.verify');

Route::post('/email/verification-notification', function (Request $request) {
    if (!Auth::check()) {
        return redirect()->route('home')->with('auth_error', 'Please login first to resend the verification email.');
    }

    if ($request->user()->hasVerifiedEmail()) {
        return redirect()->route('verified.success');
    }

    $request->user()->sendEmailVerificationNotification();

    return back()->with('auth_success', 'A fresh verification link has been sent to your email address.');
})->middleware(['auth', 'throttle:6,1'])->name('verification.send');

Route::livewire('/verified-success', 'pages::client.auth.verified-success')->name('verified.success');

/*
|--------------------------------------------------------------------------
| Reset Password
|--------------------------------------------------------------------------
*/
Route::middleware('guest')->group(function () {

    // Client password reset
    Route::livewire('/reset-password/{token}', 'pages::client.auth.reset-password')
        ->name('password.reset');

    // Admin password reset
    Route::livewire('/admin/reset-password/{token}', 'pages::admin.auth.reset-password')
        ->name('admin.password.reset');
});

/*
|--------------------------------------------------------------------------
| Client guest routes
|--------------------------------------------------------------------------
*/

Route::livewire('/', 'pages::client.home')->name('home');

// Services
Route::livewire('/services', 'pages::client.services.index')->name('client.services');
Route::livewire('/services/{slug}/options', 'pages::client.services.options')->name('client.services.options');
Route::livewire('/services/{slug}', 'pages::client.services.details')->name('client.services.details');
Route::livewire('/services/{slug}/checkout/{plan:slug}', 'pages::client.checkout.service')->name('client.services.checkout');

// projects
Route::livewire('/projects', 'pages::client.projects.index')->name('client.projects');
Route::livewire('/projects/{slug}', 'pages::client.projects.details')->name('client.projects.details');

// Tools
Route::livewire('/tools', 'pages::client.tools.index')->name('client.tools.index');

// Image tools
Route::livewire('/tools/image-compressor', 'pages::client.tools.image.image-compressor')->name('client.tools.image-compressor');
Route::livewire('/tools/bg-remover', 'pages::client.tools.image.bg-remover')->name('client.tools.bg-remover');
Route::livewire('/tools/image-resizer', 'pages::client.tools.image.image-resizer')->name('client.tools.image-resizer');

// Business Tools
Route::livewire('/tools/invoice-generator', 'pages::client.tools.invoice.invoice-generator')->name('client.tools.invoice-generator');
Route::livewire('/tools/invoice-generator/create/{invoiceTheme:slug}', 'pages::client.tools.invoice.invoice-generator')->name('client.tools.invoice-generator.create');

// QR Code tools
Route::get('/q/{token}', QrScanController::class)->where('token', '[a-f0-9]{40}')->name('qr.scan');
Route::get('/tools/qr-code/preview/{token}/{version}', QrPreviewController::class)->where('token', '[A-Za-z0-9]{40}')->where('version', '[a-f0-9]{64}')->middleware('signed')->name('qr.preview');
Route::livewire('/tools/qr-code-generator', 'pages::client.tools.qr-code.qr-code-generator')->name('client.tools.qr-code-generator');

// Virtual Card tools
Route::livewire('/tools/vcard-generator', 'pages::client.tools.v-card.vcard-generator')->name('client.tools.vcard-generator');

// Public vCard
Route::livewire('/vcard/{slug}', 'pages::client.tools.v-card.show')->name('vcard.public.show');

// pdf tools
Route::livewire('/tools/pdf-compressor', 'pages::client.tools.pdf.pdf-compressor')->name('client.tools.pdf-compressor');
Route::livewire('/tools/pdf-merger', 'pages::client.tools.pdf.pdf-merger')->name('client.tools.pdf-merger');
Route::livewire('/tools/pdf-splitter', 'pages::client.tools.pdf.pdf-splitter')->name('client.tools.pdf-splitter');

// Email tools
Route::livewire('/tools/email-validator', 'pages::client.tools.email.email-validator')->name('client.tools.email-validator');
Route::livewire('/tools/temp-mail', 'pages::client.tools.email.temp-mail')->name('client.tools.temp-mail');
Route::get('/tools/temp-mail/{mailbox}/{message}/{attachment}', TempMailAttachmentController::class)
    ->where([
        'mailbox' => '[A-Za-z0-9_-]{6,64}',
        'message' => '[A-Za-z0-9_-]{6,64}',
        'attachment' => '[A-Za-z0-9_.-]{1,64}',
    ])
    ->middleware('signed')
    ->name('client.tools.temp-mail.attachment');
Route::livewire('/tools/header-analyzer', 'pages::client.tools.email.header-analyzer')->name('client.tools.header-analyzer');

// Network tools
Route::livewire('/tools/speed-test', 'pages::client.tools.network.speed-test')->name('client.tools.speed-test');

// SEO tools
Route::livewire('/tools/seo-checker', 'pages::client.tools.seo.seo-checker')->name('client.tools.seo-checker');
Route::get('/account/seo-reports/{seoReport}/pdf', SeoReportPdfController::class)->middleware(['auth', 'throttle:20,1'])->name('client.tools.seo-report.pdf');

// Blogs
Route::livewire('/blogs', 'pages::client.blogs.index')->name('client.blogs');
Route::livewire('/blogs/{slug}', 'pages::client.blogs.details')->name('client.blogs.details');

// About
Route::livewire('/about', 'pages::client.about')->name('client.about');

// Contact
Route::livewire('/contact', 'pages::client.contact')->name('client.contact');

// Live TV
Route::livewire('/live-tv', 'pages::client.live-tv')->name('client.live-tv');

// Pricing and orders
Route::livewire('/checkout/pricing/{pricingPlan}', 'pages::client.checkout.pricing')->name('client.checkout.pricing');

// Public proposal response (signed link from email)
Route::livewire('/proposal/{proposal}/respond', 'pages::client.proposals.respond')->middleware('signed')->name('client.proposals.respond');

// Legal Pages
Route::livewire('/terms-and-conditions', 'pages::client.legal-pages.terms-conditions')->name('client.terms-conditions');
Route::livewire('/privacy-policy', 'pages::client.legal-pages.privacy-policy')->name('client.privacy-policy');

// Software products
Route::livewire('/products', 'pages::client.products.index')->name('client.products.index');
Route::livewire('/products/{slug}', 'pages::client.products.show')->name('client.products.show');

// Keep installer storage private; download access is rechecked by the controller.
Route::get('/products/{slug}/download', [ProductDownloadController::class, 'download'])
    ->middleware('auth')->name('client.products.download');
Route::livewire('/products/{slug}/download/setup', 'pages::client.products.download')
    ->middleware(['auth', 'cache.headers:private;no_store'])->name('client.products.download.setup');
Route::get('/products/{slug}/installer', [ProductDownloadController::class, 'installer'])
    ->middleware('auth')->name('client.products.installer');
Route::livewire('/products/{slug}/plans/{plan}/purchase/{cycle}', 'pages::client.checkout.product')
    ->whereNumber('plan')->whereIn('cycle', ['monthly', 'yearly', 'one_time'])->name('client.products.purchase');

Route::livewire('/sitemap', 'pages::client.sitemap.sitemap')->name('client.sitemap');

// sitemap.xml
Route::get('/sitemap.xml', function (SiteSitemap $sitemap) {
    return response($sitemap->generate()['xml'], 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
})->name('sitemap');

// robots.txt
Route::get('/robots.txt', function () {
    return response("User-agent: *\nDisallow:\n\nSitemap: ".route('sitemap')."\n", 200, ['Content-Type' => 'text/plain']);
})->name('robots');

// meta page view tracking for facebook pixel and conversion api
Route::post('/tracking/meta/page-view', MetaPageViewController::class)->middleware(['signed', 'throttle:60,1'])->name('tracking.meta');

/*
|--------------------------------------------------------------------------
| Client protected routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'verified', 'role:client,admin'])->group(function () {
    Route::livewire('account/dashboard', 'pages::client.account.dashboard')->name('account.dashboard');

    Route::livewire('account/services', 'pages::client.account.services')->name('account.services');
    Route::livewire('account/profile', 'pages::client.account.profile')->name('account.profile');
    Route::livewire('account/change-password', 'pages::client.account.change-password')->name('account.change-password');

    //Clients Automation
    Route::livewire('account/automation/{order?}', 'pages::client.account.automation.automation')->whereNumber('order')->name('account.automation');

    // WHMCS Integration
    Route::livewire('account/link-whmcs', 'pages::client.account.whmcs.link-whmcs')->name('account.link-whmcs');
    Route::livewire('account/billing-invoices', 'pages::client.account.whmcs.billing-invoices')->name('account.billing-invoices');
    Route::livewire('account/billing-services', 'pages::client.account.whmcs.billing-services')->name('account.billing-services');
    Route::livewire('account/domains', 'pages::client.account.whmcs.domains')->name('account.domains');
    Route::get('account/invoices/{invoiceId}/download', [WhmcsInvoiceController::class, 'download'])->name('account.invoice.download');
    Route::get('account/whmcs/sso', [WhmcsSsoController::class, 'redirect'])->name('account.whmcs.sso');
    Route::get('account/whmcs/domain/{domainId}', [WhmcsSsoController::class, 'domainRedirect'])->name('account.whmcs.domain-detail');
    Route::get('account/whmcs/service/{serviceId}', [WhmcsSsoController::class, 'serviceRedirect'])->name('account.whmcs.service-detail');

    // Delete account
    Route::livewire('account/delete-account', 'pages::client.account.delete-account')->name('account.delete-account');

    // Booking for yearly
    Route::post('/checkout/pricing/{pricingPlan}/booking', [PricingCheckoutController::class, 'booking'])
        ->name('client.checkout.pricing.booking');


    // Service booking success page
    Route::livewire('/services/booking/success/{booking}', 'pages::client.services.booking-success')->name('client.services.booking-success');

    // service renewal
    Route::livewire('/checkout/service-renewals/{order}', 'pages::client.checkout.service-renewal')->name('client.renewals.checkout');
    Route::post('/checkout/service-renewals/{order}/pay', [ServiceRenewalPaymentController::class, 'pay'])
        ->middleware('throttle:6,1')->name('client.renewals.pay');

    // Invoice download
    Route::get('/success/{order}/invoice/download', [PlanOrderInvoiceController::class, 'download'])->name('success.invoice.download');

    // Support tickets
    Route::livewire('/support/tickets', 'pages::client.tickets.index')->name('client.tickets.index');
    Route::livewire('/support/tickets/{ticket}/show', 'pages::client.tickets.show')->name('client.tickets.show');

    // Proposal
    Route::livewire('/account/proposals', 'pages::client.proposals.index')->name('client.proposals.index');
    Route::livewire('/account/proposals/{proposal}', 'pages::client.proposals.show')->name('client.proposals.show');

    // Workspace projects (client view)
    Route::livewire('/account/projects', 'pages::client.account.workspace.projects')->name('account.workspace-projects');
    Route::livewire('/account/projects/{project}/activity', 'pages::client.account.workspace.project-activity')->name('account.workspace-project.activity');
    Route::livewire('/account/projects/{project}/discussion', 'pages::client.account.workspace.project-discussion')->name('account.workspace-project.discussion');

    // Tool Subscriptions
    Route::livewire('/tools/subscriptions/checkout/{plan}', 'pages::client.checkout.tool-subscription')->name('client.tool-subscriptions.checkout');

    // Account subscriptions
    Route::livewire('/account/tool-subscriptions', 'pages::client.account.tool-subscriptions')->name('account.tool-subscriptions');
    Route::livewire('/account/invoices', 'pages::client.account.invoices')->name('account.invoices');
    Route::get('/account/tool-subscriptions/invoice/{invoice}/download', [SubscriptionInvoiceController::class, 'download'])->name('account.tool-subscription.invoice.download');
    Route::get('/account/products/invoices/{invoice}/download', [SubscriptionInvoiceController::class, 'download'])->name('account.products.invoice.download');
    Route::livewire('/account/products', 'pages::client.account.products')->name('account.products');

    // BG removed images backup
    Route::livewire('/account/bg-removed-images', 'pages::client.account.backup.bg-removed-images')->name('account.bg-removed-images');

    // Resized images backup
    Route::livewire('/account/resized-images', 'pages::client.account.backup.resized-images')->name('account.resized-images');

    // Compressed images backup
    Route::livewire('/account/compressed-images', 'pages::client.account.backup.compressed-images')->name('account.compressed-images');

    // PDF files backup
    Route::livewire('/account/pdf-files', 'pages::client.account.backup.pdf-files')->name('account.pdf-files');

    Route::middleware('auth')->get('/compressed-images/{image}', [CompressedImageController::class, 'show'])->name('storage.compressed-images');

    Route::post('/bg-removed-images', [BgRemovedImageController::class, 'store'])->name('bg-removed-images.store');

    Route::get('/resized-images/{path}', [ResizedImageController::class, 'show'])->where('path', '.*')->name('storage.resized-images');

    // virtual card management 
    Route::get('/account/vcards/{vcard}/qr-image', VcardQrImageController::class)->whereNumber('vcard')->name('account.vcards.qr-image');
    Route::livewire('/account/vcards', 'pages::client.account.v-card.vcards')->name('account.vcards');

    // QR Code management
    Route::get('/account/qr-codes/{qrCode}/image', QrRecordImageController::class)->whereNumber('qrCode')->name('account.qr-codes.image');
    Route::livewire('/account/qr-codes', 'pages::client.account.qr-code.qr-codes')->name('account.qr-codes');
});

Route::prefix('sslcommerz/service-renewals/{order}')->group(function () {
    Route::match(['get', 'post'], 'success', [ServiceRenewalPaymentController::class, 'success'])->name('client.renewals.success');
    Route::match(['get', 'post'], 'fail', [ServiceRenewalPaymentController::class, 'fail'])->name('client.renewals.fail');
    Route::match(['get', 'post'], 'cancel', [ServiceRenewalPaymentController::class, 'cancel'])->name('client.renewals.cancel');
    Route::post('ipn', [ServiceRenewalPaymentController::class, 'ipn'])->name('client.renewals.ipn');
});

Route::get('/checkout/payments/{payment}', [PurchasePaymentController::class, 'show'])
    ->middleware('auth')->name('purchases.show');
Route::post('/checkout/payments/{payment}/retry', [PurchasePaymentController::class, 'retry'])
    ->middleware(['auth', 'throttle:6,1'])->name('purchases.retry');
Route::prefix('sslcommerz/purchases/{payment}')->group(function () {
    Route::match(['get', 'post'], 'success', [PurchasePaymentController::class, 'success'])->name('purchases.success');
    Route::match(['get', 'post'], 'fail', [PurchasePaymentController::class, 'fail'])->name('purchases.fail');
    Route::match(['get', 'post'], 'cancel', [PurchasePaymentController::class, 'cancel'])->name('purchases.cancel');
    Route::post('ipn', [PurchasePaymentController::class, 'ipn'])->name('purchases.ipn');
});

/*
|--------------------------------------------------------------------------
| Admin guest routes
|--------------------------------------------------------------------------
*/
Route::middleware('guest')->group(function () {

    Route::livewire('/admin/login', 'pages::admin.auth.login')->name('admin.login');
    Route::livewire('/admin/forgot-password', 'pages::admin.auth.forgot-password')
        ->name('admin.password.request');

    Route::livewire('/admin/reset-password/{token}', 'pages::admin.auth.reset-password')
        ->name('admin.password.reset');
});

/*
|--------------------------------------------------------------------------
| Admin protected routes
|--------------------------------------------------------------------------
*/
Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin,manager,staff,admin_manager'])->group(function () {

    // dashboard
    Route::livewire('/dashboard', 'pages::admin.dashboard')->name('dashboard');

    // Visitor analytics
    Route::livewire('/visitors', 'pages::admin.visitors.index')->name('visitors.index');
    Route::livewire('/visitors/logs', 'pages::admin.visitors.logs')->name('visitors.logs');

    // User management
    Route::livewire('/users', 'pages::admin.users.index')->name('users.index');
    Route::livewire('/users/create', 'pages::admin.users.create')->name('users.create');
    Route::livewire('/users/{user}/edit', 'pages::admin.users.edit')->name('users.edit');

    // Department management
    Route::livewire('/departments', 'pages::admin.departments.index')->name('departments.index');
    Route::livewire('/departments/create', 'pages::admin.departments.create')->name('departments.create');
    Route::livewire('/departments/{department}/edit', 'pages::admin.departments.edit')->name('departments.edit');

    // Service management
    Route::livewire('/services', 'pages::admin.services.index')->name('services.index');
    Route::livewire('/services/create', 'pages::admin.services.create')->name('services.create');
    Route::livewire('/services/{service}/edit', 'pages::admin.services.edit')->name('services.edit');

    // Service Options management
    Route::livewire('/service-options', 'pages::admin.service-options.index')->name('service-options.index');
    Route::livewire('/service-options/create', 'pages::admin.service-options.create')->name('service-options.create');
    Route::livewire('/service-options/{serviceOption}/edit', 'pages::admin.service-options.edit')->name('service-options.edit');

    // Service plan management
    Route::livewire('/service-plans', 'pages::admin.service-plans.index')->name('service-plans.index');
    Route::livewire('/service-plans/create', 'pages::admin.service-plans.create')->name('service-plans.create');
    Route::livewire('/service-plans/{servicePlan}/edit', 'pages::admin.service-plans.edit')->name('service-plans.edit');

    // Service plan addons
    Route::livewire('/plan-addons', 'pages::admin.plan-addons.index')->name('plan-addons.index');

    // Pricing management
    Route::livewire('/pricing', 'pages::admin.pricing.index')->name('pricing.index');

    // Company Logo management
    Route::livewire('/company-logos', 'pages::admin.company-logos.index')->name('company-logos.index');
    Route::livewire('/company-logos/create', 'pages::admin.company-logos.create')->name('company-logos.create');
    Route::livewire('/company-logos/{companyLogo}/edit', 'pages::admin.company-logos.edit')->name('company-logos.edit');

    // Category management
    Route::livewire('/categories', 'pages::admin.categories.index')->name('categories.index');
    Route::livewire('/categories/create', 'pages::admin.categories.create')->name('categories.create');
    Route::livewire('/categories/{category}/edit', 'pages::admin.categories.edit')->name('categories.edit');

    // Subcategory management
    Route::livewire('/subcategories', 'pages::admin.subcategories.index')->name('subcategories.index');
    Route::livewire('/subcategories/create', 'pages::admin.subcategories.create')->name('subcategories.create');
    Route::livewire('/subcategories/{subcategory}/edit', 'pages::admin.subcategories.edit')->name('subcategories.edit');

    // Project management
    Route::livewire('/projects', 'pages::admin.projects.index')->name('projects.index');
    Route::livewire('/projects/create', 'pages::admin.projects.create')->name('projects.create');
    Route::livewire('/projects/{project}/edit', 'pages::admin.projects.edit')->name('projects.edit');

    // Blog management
    Route::livewire('/blogs', 'pages::admin.blogs.index')->name('blogs.index');
    Route::livewire('/blogs/create', 'pages::admin.blogs.create')->name('blogs.create');
    Route::livewire('/blogs/{blog}/edit', 'pages::admin.blogs.edit')->name('blogs.edit');

    // Proposal management
    Route::livewire('/proposals', 'pages::admin.proposals.index')->name('proposals.index');
    Route::livewire('/proposals/create', 'pages::admin.proposals.create')->name('proposals.create');
    Route::livewire('/proposals/{proposal}/edit', 'pages::admin.proposals.edit')->name('proposals.edit');
    Route::livewire('/proposals/{proposal}/view', 'pages::admin.proposals.view')->name('proposals.view');
    Route::get('/proposals/{proposal}/pdf', [ProposalPdfController::class, 'download'])->name('proposals.pdf');

    // Invoice management (admin-created customer invoices)
    Route::livewire('/invoices', 'pages::admin.invoices.index')->name('invoices.index');
    Route::livewire('/invoices/create', 'pages::admin.invoices.create')->name('invoices.create');
    Route::livewire('/invoices/{invoice}/edit', 'pages::admin.invoices.edit')->name('invoices.edit');
    Route::livewire('/invoices/{invoice}/view', 'pages::admin.invoices.view')->name('invoices.view');
    Route::get('/invoices/{invoice}/pdf', [AdminInvoicePdfController::class, 'download'])->name('invoices.pdf');

    // Settings
    Route::livewire('/site-settings', 'pages::admin.settings.site-setting')->name('settings.site-setting');
    Route::livewire('/invoice-templates', 'pages::admin.settings.invoice-template')->name('settings.invoice-templates');
    Route::livewire('/proposal-templates', 'pages::admin.settings.proposal-template')->name('settings.proposal-templates');
    Route::livewire('/storage', 'pages::admin.settings.storage')->name('settings.storage');

    // Order management
    Route::livewire('/orders', 'pages::admin.orders.index')->name('orders.index');
    Route::livewire('/orders/{order}/edit', 'pages::admin.orders.edit')->name('orders.edit');

    // Invoice management
    Route::get('/orders/{order}/invoice/download', [PlanOrderInvoiceController::class, 'download'])->name('orders.invoice.download');

    // Ticket management
    Route::livewire('/tickets', 'pages::admin.tickets.index')->name('tickets.index');
    Route::livewire('/tickets/{ticket}/show', 'pages::admin.tickets.show')->name('tickets.show');

    // Contact messages
    Route::livewire('/contact-messages', 'pages::admin.contact-messages.index')->name('contact-messages.index');

    // Services Management
    Route::livewire('/assigned-services', 'pages::admin.assigned-services.index')->name('assigned-services.index');
    Route::livewire('/assigned-services/create', 'pages::admin.assigned-services.create')->name('assigned-services.create');
    Route::livewire('/assigned-services/{userService}/edit', 'pages::admin.assigned-services.edit')->name('assigned-services.edit');

    // Bookings
    Route::livewire('/bookings', 'pages::admin.bookings.index')->name('bookings.index');
    Route::livewire('/bookings/{booking}/quote', 'pages::admin.bookings.quote')->name('bookings.quote');

    // Icons
    Route::livewire('/icons', 'pages::admin.icons.material-icons')->name('icons.material-icons');

    // Tool Category management
    Route::livewire('/tool-categories', 'pages::admin.tool-categories.index')->name('tool-categories.index');
    Route::livewire('/tool-categories/create', 'pages::admin.tool-categories.create')->name('tool-categories.create');
    Route::livewire('/tool-categories/{toolCategory}/edit', 'pages::admin.tool-categories.edit')->name('tool-categories.edit');

    // Tool management
    Route::livewire('/tools', 'pages::admin.tools.index')->name('tools.index');
    Route::livewire('/tools/create', 'pages::admin.tools.create')->name('tools.create');
    Route::livewire('/tools/{tool}/edit', 'pages::admin.tools.edit')->name('tools.edit');

    // Tool Plans
    Route::livewire('/tool-plans', 'pages::admin.tool-plans.index')->name('tool-plans.index');

    // Tool Subscriptions
    Route::livewire('/tool-subscriptions', 'pages::admin.tool-subscriptions.index')->name('tool-subscriptions.index');
    Route::livewire('/tool-subscriptions/create', 'pages::admin.tool-subscriptions.create')->name('tool-subscriptions.create');
    Route::livewire('/tool-subscriptions/{toolSubscription}/edit', 'pages::admin.tool-subscriptions.edit')->name('tool-subscriptions.edit');

    // Compressed Images Gallery
    Route::livewire('/compressed-images', 'pages::admin.compressed-images.index')->name('compressed-images.index');

    // Invoice theme management
    Route::livewire('/invoice-themes', 'pages::admin.invoice-themes.index')->name('invoice-themes.index');
    Route::livewire('/invoice-themes/create', 'pages::admin.invoice-themes.create')->name('invoice-themes.create');
    Route::livewire('/invoice-themes/{invoiceTheme}/edit', 'pages::admin.invoice-themes.edit')->name('invoice-themes.edit');

    // Live TV Channels
    Route::livewire('/live-tv-channels', 'pages::admin.live-tv-channels.index')->name('live-tv-channels.index');
    Route::livewire('/live-tv-channels/create', 'pages::admin.live-tv-channels.create')->name('live-tv-channels.create');
    Route::livewire('/live-tv-channels/{liveTvChannel}/edit', 'pages::admin.live-tv-channels.edit')->name('live-tv-channels.edit');

    // Home Page Settings
    Route::livewire('/home-settings', 'pages::admin.pages.home-settings')->name('pages.home-settings');

    // About Page Settings
    Route::livewire('/about-settings', 'pages::admin.pages.about-settings')->name('pages.about-settings');

    // Services Page Settings
    Route::livewire('/services-settings', 'pages::admin.pages.services-settings')->name('pages.services-settings');

    // Notification page
    Route::livewire('/notifications', 'pages::admin.notifications.index')->name('notifications.index');

    // Profile & Password
    Route::livewire('/profile', 'pages::admin.profile')->name('profile');
    Route::livewire('/change-password', 'pages::admin.change-password')->name('change-password');

    // Internal chat
    Route::livewire('/chats', 'pages::admin.chats.index')->name('chats.index');

    // WHMCS dashboard
    Route::livewire('/whmcs', 'pages::admin.whmcs.dashboard')->name('whmcs.dashboard');

    // WHMCS invoices
    Route::livewire('/whmcs/invoices', 'pages::admin.whmcs.invoices')->name('whmcs.invoices');
    Route::get('/whmcs/invoices/{invoiceId}/pdf', [WhmcsInvoiceController::class, 'adminPdf'])->whereNumber('invoiceId')->name('whmcs.invoices.pdf');
    Route::livewire('/whmcs/invoices/{invoiceId}/view', 'pages::admin.whmcs.invoice-view')->whereNumber('invoiceId')->name('whmcs.invoices.view');


    // WHMCS users
    Route::livewire('/whmcs/users', 'pages::admin.whmcs.users')->name('whmcs.users');
    Route::livewire('/whmcs/users/{userId}', 'pages::admin.whmcs.user-view')->whereNumber('userId')->name('whmcs.users.view');

    // WHMCS billing accounts
    Route::livewire('/whmcs-accounts', 'pages::admin.whmcs-accounts.index')->name('whmcs-accounts.index');

    // Workspace - Project & Task Management
    Route::livewire('/workspace/projects', 'pages::admin.workspace.projects.index')->name('workspace.projects.index');
    Route::livewire('/workspace/projects/{project}/overview', 'pages::admin.workspace.projects.overview.show')->name('workspace.projects.show.overview');
    Route::livewire('/workspace/projects/{project}/issues', 'pages::admin.workspace.projects.issues.show')->name('workspace.projects.show.issues');
    Route::livewire('/workspace/projects/{project}/activity', 'pages::admin.workspace.projects.activity.show')->name('workspace.projects.show.activity');
    Route::livewire('/workspace/projects/{project}/list', 'pages::admin.workspace.projects.list.show')->name('workspace.projects.show.list');
    Route::livewire('/workspace/tasks/{task}', 'pages::admin.workspace.tasks.show')->name('workspace.tasks.show');
    Route::livewire('/workspace/projects/{project}/discussion', 'pages::admin.workspace.projects.discussion.show')->name('workspace.projects.show.discussion');

    // Product management
    Route::livewire('/products', 'pages::admin.products.index')->name('products.index');
    Route::livewire('/network-licenses', 'pages::admin.products.licenses')->name('products.licenses');
    Route::get('/network-licenses/public-key', [NetworkLicenseController::class, 'publicKey'])->name('products.licenses.public-key');
    Route::livewire('/product-purchases', 'pages::admin.products.purchases')->name('products.purchases');
    Route::livewire('/products/create', 'pages::admin.products.form')->name('products.create');
    Route::livewire('/products/{product}/edit', 'pages::admin.products.form')->name('products.edit');
    Route::livewire('/products/{product}/plans', 'pages::admin.products.plans')->name('products.plans');

    //Automation routes
    Route::livewire('/automation', 'pages::admin.automation.automation')->name('automation');
    Route::livewire('/automation/credentials', 'pages::admin.automation.credentials')->name('automation.credentials');
    Route::livewire('/automation/integration', 'pages::admin.automation.integration')->name('automation.integration');
    Route::livewire('/automation/api-reference', 'pages::admin.automation.api')->name('automation.api');

    Route::livewire('/automation/clients', 'pages::admin.automation.clients')->name('automation.clients');
    Route::livewire('/automation/customer-setups', 'pages::admin.automation.customer-setups')->name('automation.customer-setups');
    Route::livewire('/automation/customer-setups/{setup}', 'pages::admin.automation.customer-setup-details')
        ->whereNumber('setup')->name('automation.customer-setups.show');

    // Sitemap management
    Route::livewire('/sitemap', 'pages::admin.sitemap.sitemap')->name('settings.sitemap');

    // Meta Pixel & Tag Manager management
    Route::livewire('/tracking', 'pages::admin.settings.tracking')->name('settings.tracking');
});
