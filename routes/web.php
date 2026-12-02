<?php

use App\Http\Controllers\AttachmentDownloadController;
use App\Http\Controllers\InvoiceDownloadController;
use App\Http\Controllers\SiteLogDownloadController;
use App\Http\Middleware\EnsureUserHasClientAccess;
use App\Http\Middleware\EnsureUserHasOnboarded;
use App\Http\Middleware\EnsureUserIsStudioAdmin;
use Illuminate\Support\Facades\Route;

Route::livewire('/', 'pages::home')->name('home');

// Legacy WordPress URLs that no longer exist. Kept so inbound links and
// search results land on the home page instead of a 404.
Route::permanentRedirect('welcome-to-rsc-media', '/');

Route::name('legal.')->group(function () {
    Route::livewire('privacy', 'pages::legal.privacy')->name('privacy');
    Route::livewire('cookies', 'pages::legal.cookies')->name('cookies');
});

// The welcome link from a studio-created account. Signed and time limited, and
// the page itself refuses anyone who has already chosen a password.
Route::livewire('set-password/{user}', 'pages::auth.set-password')
    ->middleware('signed')
    ->name('password.set');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('welcome', 'pages::onboarding')->name('onboarding');

    Route::get('files/{attachment}', AttachmentDownloadController::class)->name('attachments.download');

    Route::prefix('client')->middleware(EnsureUserHasOnboarded::class)->name('client.')->group(function () {
        Route::livewire('/', 'pages::client.dashboard')->name('dashboard');
        Route::livewire('tickets', 'pages::client.tickets')->name('tickets');
        Route::livewire('projects', 'pages::client.projects')->name('projects');
        Route::livewire('team', 'pages::client.team')->name('team');
        Route::livewire('plan', 'pages::client.plan')->name('plan');
        Route::livewire('health', 'pages::client.health')->name('health');
        Route::get('health/{site}/log', SiteLogDownloadController::class)->name('health.log');

        Route::middleware(EnsureUserHasClientAccess::class.':billing')->group(function () {
            Route::livewire('invoices', 'pages::client.invoices')->name('invoices');
            Route::livewire('invoices/{invoice:number}', 'pages::client.invoice')->name('invoices.show');
            Route::get('invoices/{invoice:number}/pdf', InvoiceDownloadController::class)->name('invoices.pdf');
        });
    });

    Route::prefix('admin')->name('admin.')->middleware(EnsureUserIsStudioAdmin::class)->group(function () {
        Route::livewire('/', 'pages::admin.queue')->name('queue');
        Route::livewire('enquiries', 'pages::admin.enquiries')->name('enquiries');
        Route::livewire('proposals', 'pages::admin.proposals')->name('proposals');
        Route::livewire('jobs', 'pages::admin.jobs')->name('jobs');
        Route::livewire('invoices', 'pages::admin.invoices')->name('invoices');
        Route::get('invoices/{invoice:number}/pdf', InvoiceDownloadController::class)->name('invoices.pdf');
        Route::livewire('health', 'pages::admin.health')->name('health');
        Route::livewire('import', 'pages::admin.import')->name('import');
        Route::livewire('settings', 'pages::admin.settings')->name('settings');
    });
});

require __DIR__.'/settings.php';
