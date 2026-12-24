<?php

use App\Http\Controllers\InvoiceDownloadController;
use App\Http\Controllers\InvoiceSettingsPreviewController;
use App\Livewire\Invoices\Index as InvoicesIndex;
use Illuminate\Support\Facades\Route;

// Story 0110 (FD-11): the list has its own group so opening and filtering it never consumes the
// `invoice-downloads` throttle that downloads and the settings preview share.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('invoices', InvoicesIndex::class)->middleware(['can:invoices.view'])->name('invoices.index');
});

// No `can:` here on purpose: DownloadInvoice authorizes `view` through LogRefusedPrivilegedAttempt so
// a refusal is logged (a `can:` refusal would not be).
Route::middleware(['auth', 'verified', 'throttle:invoice-downloads'])->group(function () {
    Route::get('invoices/{invoice}/pdf', InvoiceDownloadController::class)->name('invoices.download');
    Route::get('invoice-settings/preview/{template}', InvoiceSettingsPreviewController::class)->name('invoice-settings.preview');
});
