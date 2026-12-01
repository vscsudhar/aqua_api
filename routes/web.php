<?php

use App\Http\Controllers\Api\InvoiceController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/invoices', function () {
    return redirect('/');
});

Route::get('/invoices/{id}', [InvoiceController::class, 'showHtml'])->name('invoices.show-direct')->middleware('signed');
Route::get('/invoices/{id}/html', [InvoiceController::class, 'showHtml'])->name('invoices.show-html')->middleware('signed');
Route::get('/invoices/{id}/pdf', [InvoiceController::class, 'downloadPdf'])->name('invoices.download-pdf')->middleware('signed');
Route::get('/invoices/{id}/print', [InvoiceController::class, 'showHtml'])->name('invoices.print-pdf')->middleware('signed');
