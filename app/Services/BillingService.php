<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\CreditNote;
use App\Models\Dealer;
use App\Models\DealerLedgerEntry;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceNumberAuditLog;
use App\Models\InvoicePayment;
use App\Models\Product;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class BillingService
{
    /**
     * Calculate and format invoice item totals with verified GST tax rules (CGST/SGST vs IGST).
     */
    public function computeItemTax(
        float $quantity,
        float $unitPrice,
        float $discount,
        float $taxRate,
        bool $isInterstate
    ): array {
        $taxableAmount = round(max(0.0, ($quantity * $unitPrice) - $discount), 2);

        if ($isInterstate) {
            $cgstRate = 0.00;
            $cgstAmount = 0.00;
            $sgstRate = 0.00;
            $sgstAmount = 0.00;
            $igstRate = $taxRate;
            $igstAmount = round($taxableAmount * ($igstRate / 100), 2);
        } else {
            // Intra-state: split GST equally into CGST & SGST
            $cgstRate = round($taxRate / 2, 2);
            $cgstAmount = round($taxableAmount * ($cgstRate / 100), 2);
            $sgstRate = round($taxRate / 2, 2);
            $sgstAmount = round($taxableAmount * ($sgstRate / 100), 2);
            $igstRate = 0.00;
            $igstAmount = 0.00;
        }

        $lineTotal = round($taxableAmount + $cgstAmount + $sgstAmount + $igstAmount, 2);

        return [
            'taxable_amount' => $taxableAmount,
            'tax_rate' => $taxRate,
            'cgst_rate' => $cgstRate,
            'cgst_amount' => $cgstAmount,
            'sgst_rate' => $sgstRate,
            'sgst_amount' => $sgstAmount,
            'igst_rate' => $igstRate,
            'igst_amount' => $igstAmount,
            'line_total' => $lineTotal,
        ];
    }

    /**
     * Create or save an invoice (in draft or finalized status).
     */
    public function createInvoice(array $data, ?User $user = null): Invoice
    {
        // 1. Idempotency Check
        if (! empty($data['idempotency_key'])) {
            $existing = Invoice::where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                return $existing->load(['dealer', 'supply', 'items.product', 'payments']);
            }
        }

        return DB::transaction(function () use ($data, $user) {
            $companyId = $data['company_id'] ?? $user?->company_id ?? Auth::user()?->company_id;
            $settings = CompanySetting::getSettings($companyId ? (int) $companyId : null);
            $invoiceDate = ! empty($data['invoice_date'])
                ? Carbon::parse($data['invoice_date'], 'Asia/Kolkata')->toDateString()
                : Carbon::today('Asia/Kolkata')->toDateString();

            // Resolve Customer / Dealer / Company details
            $customerType = $data['customer_type'] ?? (!empty($data['customer_company_id']) ? 'company' : (!empty($data['dealer_id']) ? 'dealer' : 'direct'));
            $customerCompanyId = !empty($data['customer_company_id']) ? (int) $data['customer_company_id'] : null;
            $customerCompany = null;
            $dealer = null;

            if ($customerType === 'company' && $customerCompanyId) {
                $customerCompany = Company::find($customerCompanyId);
            } elseif (!empty($data['dealer_id'])) {
                $dealer = Dealer::find($data['dealer_id']);
                $customerType = 'dealer';
            }

            if ($customerCompany) {
                $rawCustName = $data['customer_name'] ?? $customerCompany->name;
                $customerName = trim(preg_replace('/\s*\((?:COMP|DEALER|CODE)[^\)]*\)/i', '', $rawCustName));
                if (empty($customerName)) {
                    $customerName = $customerCompany->name;
                }
                $customerPhone = $data['customer_phone'] ?? $customerCompany->phone;
                $customerEmail = $data['customer_email'] ?? $customerCompany->email;
                $customerAddress = $data['customer_address'] ?? $customerCompany->address;
                $customerGstin = $data['customer_gstin'] ?? $customerCompany->gstin;
            } else {
                $customerName = $data['customer_name'] ?? ($dealer?->name ?? 'Walk-in Customer');
                $customerPhone = $data['customer_phone'] ?? $dealer?->phone;
                $customerEmail = $data['customer_email'] ?? $dealer?->email;
                $customerAddress = $data['customer_address'] ?? $dealer?->address;
                $customerGstin = $data['customer_gstin'] ?? $dealer?->gstin;
            }

            // Place of Supply & Tax Treatment
            $companyStateCode = $settings->state_code ?? '33';
            if (! empty($settings->gstin) && preg_match('/^\d{2}/', trim($settings->gstin), $gm)) {
                $companyStateCode = $gm[0];
            }
            $placeOfSupply = $data['place_of_supply'] ?? ($dealer?->state_code ?? '33-Tamil Nadu');

            // Determine if interstate by checking place of supply first, then valid 2-digit GSTIN prefix
            if (isset($data['is_interstate'])) {
                $isInterstate = (bool) $data['is_interstate'];
            } else {
                $posDigits = preg_match('/^\d{2}/', trim($placeOfSupply), $pm) ? $pm[0] : null;
                $gstinDigits = preg_match('/^\d{2}/', trim($customerGstin ?? ''), $gm) ? $gm[0] : null;

                if ($posDigits !== null) {
                    $isInterstate = ($posDigits !== $companyStateCode);
                } elseif ($gstinDigits !== null) {
                    $isInterstate = ($gstinDigits !== $companyStateCode);
                } else {
                    $isInterstate = false;
                }
            }

            // Determine or validate unique Invoice No (reusing deleted numbers / manual editing)
            if (! empty($data['invoice_no'])) {
                $invoiceNo = trim($data['invoice_no']);
                if (! $this->isInvoiceNumberAvailable($companyId, $invoiceNo)) {
                    $nextAvailable = $this->getLowestAvailableInvoiceNumber($companyId);
                    throw ValidationException::withMessages([
                        'invoice_no' => ["The invoice number '{$invoiceNo}' is already in use. Next available number is '{$nextAvailable}'."],
                    ]);
                }
            } else {
                $invoiceNo = $this->getLowestAvailableInvoiceNumber($companyId);
            }

            $isFinal = filter_var($data['is_final'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $status = (! empty($data['status']) && in_array($data['status'], ['draft', 'finalized']))
                ? $data['status']
                : ($isFinal ? 'finalized' : 'draft');

            $invoice = Invoice::create([
                'company_id' => $companyId,
                'customer_type' => $customerType,
                'customer_company_id' => ($customerType === 'company') ? $customerCompanyId : null,
                'invoice_no' => $invoiceNo,
                'invoice_date' => $invoiceDate,
                'due_date' => ! empty($data['due_date']) ? Carbon::parse($data['due_date'])->toDateString() : null,
                'payment_mode' => ! empty($data['payment_mode']) ? trim($data['payment_mode']) : null,
                'dealer_id' => ($customerType === 'company') ? null : $dealer?->id,
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'customer_email' => $customerEmail,
                'customer_address' => $customerAddress,
                'customer_gstin' => $customerGstin,
                'place_of_supply' => $placeOfSupply,
                'is_interstate' => $isInterstate,
                'invoice_type' => $data['invoice_type'] ?? 'with_gst',
                'dealer_supply_id' => $data['dealer_supply_id'] ?? null,
                'subtotal' => 0.00,
                'discount_total' => 0.00,
                'taxable_amount' => 0.00,
                'cgst_amount' => 0.00,
                'sgst_amount' => 0.00,
                'igst_amount' => 0.00,
                'tax_total' => 0.00,
                'round_off' => 0.00,
                'grand_total' => 0.00,
                'paid_amount' => 0.00,
                'balance_due' => 0.00,
                'status' => $status,
                'payment_status' => 'unpaid',
                'finalized_at' => $status === 'finalized' ? now() : null,
                'finalized_by' => $status === 'finalized' ? $user?->id : null,
                'notes' => $data['notes'] ?? null,
                'terms' => !empty(trim($data['terms'] ?? '')) 
                    ? trim($data['terms']) 
                    : ($settings->invoice_footer_notes ?? null),
                'show_bank_details' => isset($data['show_bank_details']) ? (bool) $data['show_bank_details'] : false,
                'show_contact_number' => isset($data['show_contact_number']) ? (bool) $data['show_contact_number'] : true,
                'copy_type' => Invoice::normalizeCopyTypeSlug($data['copy_type'] ?? null),
                'copy_type' => Invoice::normalizeCopyTypeSlug($data['copy_type'] ?? 'original'),
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'created_by' => $user?->id,
            ]);

            // Save line items
            $this->saveInvoiceItems($invoice, $data['items'] ?? [], $isInterstate, $data['additional_taxes'] ?? null);

            // If finalized immediately and not linked to an existing supply, synchronize ledger
            if ($status === 'finalized') {
                $this->syncFinalizedLedgerEntry($invoice, $user);
            }

            // Record immediate payment if provided
            $paymentAmount = (float) ($data['payment_amount'] ?? $data['paid_amount'] ?? 0);
            if ($paymentAmount > 0) {
                $this->recordPayment($invoice, [
                    'amount' => $paymentAmount,
                    'payment_date' => $invoiceDate,
                    'payment_method' => $data['payment_method'] ?? 'cash',
                    'reference_no' => $data['payment_reference'] ?? null,
                    'notes' => 'Received at time of invoice creation',
                ], $user);
            }

            return $invoice->load(['dealer', 'supply', 'items.product', 'payments']);
        });
    }

    /**
     * Update a draft invoice. Finalized invoices are strictly protected against modification.
     */
    public function updateInvoice(Invoice $invoice, array $data, ?User $user = null): Invoice
    {
        if ($invoice->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => ['Finalized invoices cannot be modified. Issue a credit note or cancel the invoice instead.'],
            ]);
        }

        return DB::transaction(function () use ($invoice, $data, $user) {
            $settings = CompanySetting::getSettings();
            $invoiceDate = ! empty($data['invoice_date'])
                ? Carbon::parse($data['invoice_date'], 'Asia/Kolkata')->toDateString()
                : $invoice->invoice_date->toDateString();

            $dealer = null;
            if (! empty($data['dealer_id'])) {
                $dealer = Dealer::find($data['dealer_id']);
            }

            $companyStateCode = $settings->state_code ?? '33';
            if (! empty($settings->gstin) && preg_match('/^\d{2}/', trim($settings->gstin), $gm)) {
                $companyStateCode = $gm[0];
            }
            $placeOfSupply = $data['place_of_supply'] ?? $invoice->place_of_supply;
            $customerGstin = $data['customer_gstin'] ?? ($dealer?->gstin ?? $invoice->customer_gstin);

            // Determine if interstate by checking place of supply first, then valid 2-digit GSTIN prefix
            if (isset($data['is_interstate'])) {
                $isInterstate = (bool) $data['is_interstate'];
            } else {
                $posDigits = preg_match('/^\d{2}/', trim($placeOfSupply), $pm) ? $pm[0] : null;
                $gstinDigits = preg_match('/^\d{2}/', trim($customerGstin ?? ''), $gm) ? $gm[0] : null;

                if ($posDigits !== null) {
                    $isInterstate = ($posDigits !== $companyStateCode);
                } elseif ($gstinDigits !== null) {
                    $isInterstate = ($gstinDigits !== $companyStateCode);
                } else {
                    $isInterstate = false;
                }
            }

            $invoice->invoice_date = $invoiceDate;
            if (! empty($data['invoice_no']) && trim($data['invoice_no']) !== $invoice->invoice_no) {
                $newInvoiceNo = trim($data['invoice_no']);
                $companyId = $invoice->company_id;
                if (! $this->isInvoiceNumberAvailable($companyId, $newInvoiceNo, $invoice->id)) {
                    $nextAvailable = $this->getLowestAvailableInvoiceNumber($companyId);
                    throw ValidationException::withMessages([
                        'invoice_no' => ["The invoice number '{$newInvoiceNo}' is already in use. Next available number is '{$nextAvailable}'."],
                    ]);
                }

                $oldInvoiceNo = $invoice->invoice_no;

                InvoiceNumberAuditLog::create([
                    'company_id' => $companyId,
                    'invoice_id' => $invoice->id,
                    'old_invoice_no' => $oldInvoiceNo,
                    'new_invoice_no' => $newInvoiceNo,
                    'reason' => $data['reason'] ?? 'Manual edit in invoice editor',
                    'changed_by' => $user?->id,
                ]);

                $invoice->invoice_no = $newInvoiceNo;

                DealerLedgerEntry::where('company_id', $companyId)
                    ->where('reference_id', $invoice->id)
                    ->where('reference_no', $oldInvoiceNo)
                    ->update(['reference_no' => $newInvoiceNo]);
            }
            if (array_key_exists('due_date', $data)) {
                $invoice->due_date = ! empty($data['due_date']) ? Carbon::parse($data['due_date'])->toDateString() : null;
            }
            if (array_key_exists('payment_mode', $data)) {
                $invoice->payment_mode = ! empty($data['payment_mode']) ? trim($data['payment_mode']) : null;
            }
            if (isset($data['customer_type'])) {
                $invoice->customer_type = $data['customer_type'];
            }
            if (array_key_exists('customer_company_id', $data)) {
                $invoice->customer_company_id = !empty($data['customer_company_id']) ? (int) $data['customer_company_id'] : null;
                if ($invoice->customer_type === 'company' || !empty($invoice->customer_company_id)) {
                    $invoice->customer_type = 'company';
                    $invoice->dealer_id = null;
                }
            }
            if (array_key_exists('dealer_id', $data)) {
                if ($invoice->customer_type === 'company') {
                    $invoice->dealer_id = null;
                } else {
                    $invoice->dealer_id = !empty($data['dealer_id']) ? (int) $data['dealer_id'] : null;
                    if (!empty($invoice->dealer_id)) {
                        $invoice->customer_type = 'dealer';
                    }
                }
            }
            if (isset($data['customer_name'])) {
                $rawName = trim($data['customer_name']);
                if ($invoice->customer_type === 'company' || !empty($invoice->customer_company_id)) {
                    $rawName = trim(preg_replace('/\s*\((?:COMP|DEALER|CODE)[^\)]*\)/i', '', $rawName));
                }
                $invoice->customer_name = $rawName;
            }
            if (isset($data['customer_phone'])) {
                $invoice->customer_phone = $data['customer_phone'];
            }
            if (isset($data['customer_email'])) {
                $invoice->customer_email = $data['customer_email'];
            }
            if (isset($data['customer_address'])) {
                $invoice->customer_address = $data['customer_address'];
            }
            $invoice->customer_gstin = $customerGstin;
            $invoice->place_of_supply = $placeOfSupply;
            $invoice->is_interstate = $isInterstate;
            if (isset($data['invoice_type'])) {
                $invoice->invoice_type = $data['invoice_type'];
            }
            if (isset($data['notes'])) {
                $invoice->notes = $data['notes'];
            }
            if (array_key_exists('terms', $data)) {
                $invoice->terms = !empty(trim($data['terms'] ?? ''))
                    ? trim($data['terms'])
                    : ($settings->invoice_footer_notes ?? null);
            }
            if (array_key_exists('show_bank_details', $data)) {
                $invoice->show_bank_details = (bool) $data['show_bank_details'];
            }
            if (array_key_exists('show_contact_number', $data)) {
                $invoice->show_contact_number = (bool) $data['show_contact_number'];
            }
            if (array_key_exists('copy_type', $data)) {
                $invoice->copy_type = Invoice::normalizeCopyTypeSlug($data['copy_type']);
            }
            if (array_key_exists('copy_type', $data)) {
                $invoice->copy_type = Invoice::normalizeCopyTypeSlug($data['copy_type']);
            }
            $invoice->updated_by = $user?->id;

            // Re-save line items
            $invoice->items()->delete();
            $this->saveInvoiceItems(
                $invoice,
                $data['items'] ?? [],
                $isInterstate,
                array_key_exists('additional_taxes', $data) ? $data['additional_taxes'] : $invoice->additional_taxes
            );

            // Synchronize Payment for Draft Updates
            if (array_key_exists('paid_amount', $data) || array_key_exists('payment_amount', $data)) {
                $targetPaid = (float) ($data['paid_amount'] ?? $data['payment_amount'] ?? 0);
                $currentPaid = (float) $invoice->payments()->sum('amount');

                if ($targetPaid > $currentPaid) {
                    $diff = round($targetPaid - $currentPaid, 2);
                    $this->recordPayment($invoice, [
                        'amount' => $diff,
                        'payment_date' => $invoiceDate,
                        'payment_method' => $data['payment_method'] ?? 'cash',
                        'reference_no' => $data['payment_reference'] ?? null,
                        'notes' => 'Received during invoice update',
                    ], $user);
                } elseif ($targetPaid < $currentPaid) {
                    if ($targetPaid <= 0) {
                        $invoice->payments()->delete();
                    } else {
                        // Reconcile to single payment matching targetPaid
                        $invoice->payments()->delete();
                        $this->recordPayment($invoice, [
                            'amount' => $targetPaid,
                            'payment_date' => $invoiceDate,
                            'payment_method' => $data['payment_method'] ?? 'cash',
                            'reference_no' => $data['payment_reference'] ?? null,
                            'notes' => 'Updated payment amount',
                        ], $user);
                    }
                }
            }

            // Always re-calculate final payment totals and balance against current grand_total
            $finalPaid = (float) $invoice->payments()->sum('amount');
            $invoice->paid_amount = round($finalPaid, 2);
            $invoice->balance_due = round(max(0.0, (float) $invoice->grand_total - $finalPaid), 2);
            if ($invoice->paid_amount >= (float) $invoice->grand_total && (float) $invoice->grand_total > 0) {
                $invoice->payment_status = 'paid';
            } elseif ($invoice->paid_amount > 0) {
                $invoice->payment_status = 'partially_paid';
            } else {
                $invoice->payment_status = 'unpaid';
            }

            // If updating status to finalized
            $isFinal = filter_var($data['is_final'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ((isset($data['status']) && $data['status'] === 'finalized') || $isFinal) {
                $invoice->status = 'finalized';
                $invoice->finalized_at = now();
                $invoice->finalized_by = $user?->id;
                $invoice->save();

                $this->syncFinalizedLedgerEntry($invoice, $user);
            } else {
                $invoice->save();
            }

            return $invoice->load(['dealer', 'supply', 'items.product', 'payments']);
        });
    }

    /**
     * Finalize an invoice: locks it from further modifications and records ledger debit if standalone sale.
     */
    public function finalizeInvoice(Invoice $invoice, ?User $user = null): Invoice
    {
        if ($invoice->status === 'finalized') {
            return $invoice;
        }

        if ($invoice->status === 'cancelled') {
            throw ValidationException::withMessages([
                'status' => ['Cancelled invoices cannot be finalized.'],
            ]);
        }

        return DB::transaction(function () use ($invoice, $user) {
            $invoice->status = 'finalized';
            $invoice->finalized_at = now();
            $invoice->finalized_by = $user?->id;
            $invoice->save();

            // Synchronize ledger debit if standalone sale
            $this->syncFinalizedLedgerEntry($invoice, $user);

            return $invoice->load(['dealer', 'supply', 'items.product', 'payments']);
        });
    }

    /**
     * Cancel an invoice with reason and credit offset if needed.
     */
    public function cancelInvoice(Invoice $invoice, string $reason, ?User $user = null): Invoice
    {
        if ($invoice->status === 'cancelled') {
            return $invoice;
        }

        return DB::transaction(function () use ($invoice, $reason, $user) {
            $invoice->status = 'cancelled';
            $invoice->cancellation_reason = $reason;
            $invoice->cancelled_at = now();
            $invoice->cancelled_by = $user?->id;
            $invoice->save();

            return $invoice->load(['dealer', 'supply', 'items.product', 'payments']);
        });
    }

    /**
     * Create a formal credit note for an invoice.
     */
    public function createCreditNote(Invoice $invoice, array $data, ?User $user = null): CreditNote
    {
        return DB::transaction(function () use ($invoice, $data, $user) {
            $companyId = $data['company_id'] ?? $invoice->company_id ?? $user?->company_id ?? Auth::user()?->company_id;
            $date = ! empty($data['credit_note_date'])
                ? Carbon::parse($data['credit_note_date'])->toDateString()
                : Carbon::today('Asia/Kolkata')->toDateString();

            $dateSlug = Carbon::parse($date)->format('Ymd');
            $cnQuery = CreditNote::withoutGlobalScopes();
            if (method_exists(CreditNote::class, 'withTrashed')) {
                $cnQuery = CreditNote::withoutGlobalScopes()->withTrashed();
            }
            if ($companyId) {
                $cnQuery->where('company_id', $companyId);
            }
            $count = (clone $cnQuery)->whereDate('credit_note_date', $date)->count() + 1;
            do {
                $cnNo = sprintf('CN-%s-%04d', $dateSlug, $count);
                $count++;
            } while ((clone $cnQuery)->where('credit_note_no', $cnNo)->exists());

            $subtotal = (float) ($data['subtotal'] ?? $invoice->taxable_amount);
            $taxAmount = (float) ($data['tax_amount'] ?? $invoice->tax_total);
            $totalAmount = (float) ($data['total_amount'] ?? ($subtotal + $taxAmount));

            $creditNote = CreditNote::create([
                'company_id' => $companyId,
                'credit_note_no' => $cnNo,
                'credit_note_date' => $date,
                'invoice_id' => $invoice->id,
                'dealer_id' => $invoice->dealer_id,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'reason' => $data['reason'] ?? 'Goods returned / rate revision',
                'notes' => $data['notes'] ?? null,
                'created_by' => $user?->id,
            ]);

            return $creditNote;
        });
    }

    /**
     * Record a payment receipt against an invoice.
     */
    public function recordPayment(Invoice $invoice, array $data, ?User $user = null): InvoicePayment
    {
        return DB::transaction(function () use ($invoice, $data, $user) {
            $companyId = $data['company_id'] ?? $invoice->company_id ?? $user?->company_id ?? Auth::user()?->company_id;
            $paymentDate = ! empty($data['payment_date'])
                ? Carbon::parse($data['payment_date'])->toDateString()
                : Carbon::today('Asia/Kolkata')->toDateString();

            $dateSlug = Carbon::parse($paymentDate)->format('Ymd');
            $payQuery = InvoicePayment::withoutGlobalScopes();
            if (method_exists(InvoicePayment::class, 'withTrashed')) {
                $payQuery = InvoicePayment::withoutGlobalScopes()->withTrashed();
            }
            if ($companyId) {
                $payQuery->where('company_id', $companyId);
            }
            $count = (clone $payQuery)->whereDate('payment_date', $paymentDate)->count() + 1;
            do {
                $paymentNo = sprintf('INV-PAY-%s-%04d', $dateSlug, $count);
                $count++;
            } while ((clone $payQuery)->where('payment_no', $paymentNo)->exists());

            $amount = (float) $data['amount'];

            $payment = InvoicePayment::create([
                'company_id' => $companyId,
                'invoice_id' => $invoice->id,
                'payment_no' => $paymentNo,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'payment_method' => $data['payment_method'] ?? 'cash',
                'reference_no' => $data['reference_no'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $user?->id,
            ]);

            // Recompute invoice payment totals
            $totalPaid = (float) $invoice->payments()->sum('amount');
            $invoice->paid_amount = round($totalPaid, 2);
            $invoice->balance_due = round(max(0.0, (float) $invoice->grand_total - $totalPaid), 2);

            if ($invoice->paid_amount >= (float) $invoice->grand_total) {
                $invoice->payment_status = 'paid';
            } elseif ($invoice->paid_amount > 0) {
                $invoice->payment_status = 'partially_paid';
            } else {
                $invoice->payment_status = 'unpaid';
            }
            $invoice->save();

            return $payment;
        });
    }

    /**
     * Save line items and recalculate invoice totals.
     */
    protected function saveInvoiceItems(Invoice $invoice, array $items, bool $isInterstate, ?array $additionalTaxesInput = null): void
    {
        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['At least one invoice line item is required.'],
            ]);
        }

        $isWithoutGst = ($invoice->invoice_type ?? 'with_gst') === 'without_gst';
        $subtotal = 0.00;
        $discountTotal = 0.00;
        $taxableAmountTotal = 0.00;
        $cgstTotal = 0.00;
        $sgstTotal = 0.00;
        $igstTotal = 0.00;

        foreach ($items as $itemData) {
            $product = ! empty($itemData['product_id']) ? Product::find($itemData['product_id']) : null;
            $qty = (float) $itemData['quantity'];
            $price = (float) $itemData['unit_price'];
            $discount = isset($itemData['discount_amount']) ? (float) $itemData['discount_amount'] : 0.00;
            $taxableAmount = round(max(0.0, ($qty * $price) - $discount), 2);

            if ($isWithoutGst) {
                $cgstRate = 0.00;
                $cgstAmount = 0.00;
                $sgstRate = 0.00;
                $sgstAmount = 0.00;
                $igstRate = 0.00;
                $igstAmount = 0.00;
                $taxRate = 0.00;
            } elseif ($isInterstate) {
                if (isset($itemData['igst_rate']) && ((float) $itemData['igst_rate'] > 0 || (isset($itemData['tax_rate']) && (float) $itemData['tax_rate'] == 0))) {
                    $igstRate = (float) $itemData['igst_rate'];
                } elseif (isset($itemData['tax_rate'])) {
                    $igstRate = (float) $itemData['tax_rate'];
                } elseif (isset($itemData['cgst_rate']) || isset($itemData['sgst_rate'])) {
                    $combined = (float) ($itemData['cgst_rate'] ?? 0.00) + (float) ($itemData['sgst_rate'] ?? 0.00);
                    $igstRate = $combined > 0 ? $combined : (float) ($product?->tax_rate ?? 0.00);
                } else {
                    $igstRate = (float) ($product?->tax_rate ?? 0.00);
                }
                $calc = $this->computeItemTax($qty, $price, $discount, $igstRate, true);
                $cgstRate = $calc['cgst_rate'];
                $cgstAmount = $calc['cgst_amount'];
                $sgstRate = $calc['sgst_rate'];
                $sgstAmount = $calc['sgst_amount'];
                $igstRate = $calc['igst_rate'];
                $igstAmount = $calc['igst_amount'];
                $taxRate = $calc['tax_rate'];
            } elseif (isset($itemData['cgst_rate']) || isset($itemData['sgst_rate'])) {
                $cgstRate = (float) ($itemData['cgst_rate'] ?? 0.00);
                $sgstRate = (float) ($itemData['sgst_rate'] ?? 0.00);
                $igstRate = 0.00;
                $igstAmount = 0.00;
                if ($cgstRate == 0.00 && $sgstRate == 0.00 && ! isset($itemData['tax_rate']) && $product !== null) {
                    $calc = $this->computeItemTax($qty, $price, $discount, (float) $product->tax_rate, false);
                    $cgstRate = $calc['cgst_rate'];
                    $cgstAmount = $calc['cgst_amount'];
                    $sgstRate = $calc['sgst_rate'];
                    $sgstAmount = $calc['sgst_amount'];
                    $taxRate = $calc['tax_rate'];
                } else {
                    $cgstAmount = round($taxableAmount * ($cgstRate / 100), 2);
                    $sgstAmount = round($taxableAmount * ($sgstRate / 100), 2);
                    $taxRate = $cgstRate + $sgstRate;
                }
            } else {
                $taxRate = isset($itemData['tax_rate']) ? (float) $itemData['tax_rate'] : (float) ($product?->tax_rate ?? 0.00);
                $calc = $this->computeItemTax($qty, $price, $discount, $taxRate, false);
                $cgstRate = $calc['cgst_rate'];
                $cgstAmount = $calc['cgst_amount'];
                $sgstRate = $calc['sgst_rate'];
                $sgstAmount = $calc['sgst_amount'];
                $igstRate = $calc['igst_rate'];
                $igstAmount = $calc['igst_amount'];
            }
            $lineTotal = round($taxableAmount + $cgstAmount + $sgstAmount + $igstAmount, 2);

            $subtotal += round($qty * $price, 2);
            $discountTotal += $discount;
            $taxableAmountTotal += $taxableAmount;
            $cgstTotal += $cgstAmount;
            $sgstTotal += $sgstAmount;
            $igstTotal += $igstAmount;

            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'product_id' => $product?->id,
                'item_description' => $itemData['item_description'] ?? ($product?->name ?? 'Custom Item'),
                'hsn_sac' => $itemData['hsn_sac'] ?? ($product?->hsn_code ?? '2201'),
                'quantity' => $qty,
                'unit' => $itemData['unit'] ?? ($product?->unit ?? 'Unit'),
                'unit_price' => $price,
                'discount_amount' => $discount,
                'taxable_amount' => $taxableAmount,
                'tax_rate' => $taxRate,
                'cgst_rate' => $cgstRate,
                'cgst_amount' => $cgstAmount,
                'sgst_rate' => $sgstRate,
                'sgst_amount' => $sgstAmount,
                'igst_rate' => $igstRate,
                'igst_amount' => $igstAmount,
                'line_total' => $lineTotal,
                'notes' => $itemData['notes'] ?? null,
            ]);
        }

        if ($igstTotal > 0 && $cgstTotal == 0 && $sgstTotal == 0) {
            $invoice->is_interstate = true;
        } elseif ($cgstTotal > 0 || $sgstTotal > 0) {
            $invoice->is_interstate = false;
        }

        // Additional Taxes (for IGST mode)
        $additionalTaxes = [];
        $additionalTaxTotal = 0.00;
        if ($isInterstate && !$isWithoutGst && !empty($additionalTaxesInput)) {
            foreach ($additionalTaxesInput as $taxEntry) {
                $tName = trim($taxEntry['name'] ?? '');
                $tRate = (float) ($taxEntry['rate'] ?? 0);
                if (!empty($tName) && $tRate > 0) {
                    $tAmt = round($taxableAmountTotal * ($tRate / 100), 2);
                    $additionalTaxTotal += $tAmt;
                    $additionalTaxes[] = [
                        'name' => $tName,
                        'rate' => $tRate,
                        'amount' => $tAmt,
                    ];
                }
            }
        }

        $invoice->additional_taxes = !empty($additionalTaxes) ? $additionalTaxes : null;
        $invoice->additional_tax_total = round($additionalTaxTotal, 2);

        $taxTotal = round($cgstTotal + $sgstTotal + $igstTotal + $additionalTaxTotal, 2);
        $rawGrand = round($taxableAmountTotal + $taxTotal, 2);
        $roundedGrand = (float) ceil((string) $rawGrand);
        $roundOff = round($roundedGrand - $rawGrand, 2);
        if ($roundOff < 0.00001) {
            $roundOff = 0.00;
            $roundedGrand = $rawGrand;
        }

        $invoice->subtotal = $subtotal;
        $invoice->discount_total = $discountTotal;
        $invoice->taxable_amount = $taxableAmountTotal;
        $invoice->cgst_amount = $cgstTotal;
        $invoice->sgst_amount = $sgstTotal;
        $invoice->igst_amount = $igstTotal;
        $invoice->tax_total = $taxTotal;
        $invoice->raw_grand_total = $rawGrand;
        $invoice->round_off = $roundOff;
        $invoice->grand_total = $roundedGrand;

        // Query valid existing payments to maintain exact accounting
        $totalPaid = (float) $invoice->payments()->sum('amount');
        $invoice->paid_amount = round($totalPaid, 2);
        $invoice->balance_due = round(max(0.0, (float) $roundedGrand - $totalPaid), 2);
        if ($invoice->paid_amount >= (float) $roundedGrand && (float) $roundedGrand > 0) {
            $invoice->payment_status = 'paid';
        } elseif ($invoice->paid_amount > 0) {
            $invoice->payment_status = 'partially_paid';
        } else {
            $invoice->payment_status = 'unpaid';
        }
        $invoice->save();
    }

    /**
     * Synchronize finalized invoice with dealer ledger if standalone sale.
     * Prevents double counting if derived from an existing dealer supply.
     * Note: Invoices are strictly separated from dealer accounting and do NOT create dealer ledger entries.
     */
    protected function syncFinalizedLedgerEntry(Invoice $invoice, ?User $user = null): void
    {
        // Invoices must NOT affect dealer accounting, dealer statement, or dealer ledger
        return;
    }

    /**
     * Render professional A4 PDF for an invoice.
     */
    public function renderInvoicePdf(Invoice $invoice, ?string $copyType = null)
    {
        $invoice->loadMissing(['company', 'dealer', 'supply', 'items.product', 'payments']);
        $companyId = $invoice->company_id ?: ($invoice->company?->id ?: 1);
        $settings = CompanySetting::withoutGlobalScopes()->where('company_id', $companyId)->first() 
            ?? CompanySetting::getSettings($companyId);
        $company = $invoice->company ?: Company::find($companyId);

        $logoUrl = $settings->logo_url ?: $company?->logo_url;
        if (! $logoUrl && $companyId != 1) {
            $defaultSettings = CompanySetting::withoutGlobalScopes()->where('company_id', 1)->first();
            $logoUrl = $defaultSettings?->logo_url;
        }

        // Resolve local logo file as base64 data URI so DomPDF never stalls on remote HTTP lookups
        $logoSrc = null;
        $logoPath = $settings->logo_path ?: $company?->logo_path;
        if ($logoPath && Storage::disk('public')->exists($logoPath)) {
            $fullLogoPath = Storage::disk('public')->path($logoPath);
            if (file_exists($fullLogoPath)) {
                $mime = @mime_content_type($fullLogoPath) ?: 'image/png';
                $logoSrc = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($fullLogoPath));
            }
        }

        $resolvedCopyType = $invoice->resolveCopyTypeLabel($copyType);

        $pdf = Pdf::loadView('invoices.pdf', [
            'invoice' => $invoice,
            'settings' => $settings,
            'logoUrl' => $logoSrc,
            'amountInWords' => $this->numberToIndianWords((float) $invoice->grand_total),
            'copyType' => $resolvedCopyType,
            'isHtmlView' => false,
        ])->setPaper('a4', 'portrait')
          ->setOption([
              'defaultMediaType' => 'print',
              'isRemoteEnabled' => false,
              'isHtml5ParserEnabled' => true,
              'chroot' => [public_path(), base_path(), storage_path()],
              'defaultFont' => 'DejaVu Sans',
          ]);

        return $pdf;
    }

    /**
     * Generate an invoice PDF, save it to private temporary storage, clean up expired files,
     * and return a temporary signed download URL + metadata.
     */
    public function generateAndStoreInvoicePdf(Invoice $invoice, ?string $copyType = null): array
    {
        $copySlug = Invoice::normalizeCopyTypeSlug($copyType ?: $invoice->copy_type);
        $safeInvoiceNo = preg_replace('/[\\\\\/:*?"<>|]/', '_', $invoice->invoice_no ?? (string) $invoice->id);
        $copySuffix = match ($copySlug) {
            'duplicate' => 'Duplicate_Copy',
            'triplicate' => 'Triplicate_Copy',
            default => 'Original_Copy',
        };
        $downloadFilename = "Invoice_{$safeInvoiceNo}_{$copySuffix}.pdf";

        // Cleanup temporary invoice PDFs older than 60 minutes
        $disk = Storage::disk('local');
        $dir = 'temp_invoices';
        if ($disk->exists($dir)) {
            $cutoff = now()->subMinutes(60)->getTimestamp();
            foreach ($disk->files($dir) as $existingFile) {
                if ($disk->lastModified($existingFile) < $cutoff) {
                    $disk->delete($existingFile);
                }
            }
        }

        $pdf = $this->renderInvoicePdf($invoice, $copySlug);
        $token = substr(hash('sha256', $invoice->id.'|'.$copySlug.'|'.microtime(true)), 0, 12);
        $storageFilename = "invoice_{$invoice->id}_{$copySlug}_{$token}.pdf";
        $storagePath = "{$dir}/{$storageFilename}";
        $disk->put($storagePath, $pdf->output());

        $expiresAt = now()->addMinutes(30);
        $downloadUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'invoices.signed.download',
            $expiresAt,
            [
                'id' => $invoice->id,
                'copy_type' => $copySlug,
                'file' => $storageFilename,
            ]
        );

        return [
            'download_url' => $downloadUrl,
            'copy_type' => $copySlug,
            'file_type' => 'application/pdf',
            'filename' => $downloadFilename,
            'storage_path' => $storagePath,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Prepare view payloads for bulk invoice HTML/PDF rendering with cached company settings & logos.
     */
    public function buildBulkInvoicePayloads(\Illuminate\Support\Collection $invoices, ?string $copyType = null, bool $forPdf = true): array
    {
        $copySlug = Invoice::normalizeCopyTypeSlug($copyType);
        $companyCache = [];
        $payloads = [];

        foreach ($invoices as $invoice) {
            $invoice->loadMissing(['company', 'dealer', 'supply', 'items.product', 'payments']);
            $companyId = $invoice->company_id ?: ($invoice->company?->id ?: 1);

            if (! isset($companyCache[$companyId])) {
                $settings = CompanySetting::withoutGlobalScopes()->where('company_id', $companyId)->first()
                    ?? CompanySetting::getSettings($companyId);
                $company = $invoice->company ?: Company::find($companyId);

                $logoUrl = $settings->logo_url ?: $company?->logo_url;
                if (! $logoUrl && $companyId != 1) {
                    $defaultSettings = CompanySetting::withoutGlobalScopes()->where('company_id', 1)->first();
                    $logoUrl = $defaultSettings?->logo_url;
                }

                $logoSrc = null;
                $logoPath = $settings->logo_path ?: $company?->logo_path;
                if ($logoPath && Storage::disk('public')->exists($logoPath)) {
                    $fullLogoPath = Storage::disk('public')->path($logoPath);
                    if (file_exists($fullLogoPath)) {
                        $mime = @mime_content_type($fullLogoPath) ?: 'image/png';
                        $logoSrc = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($fullLogoPath));
                    }
                }

                $companyCache[$companyId] = [
                    'settings' => $settings,
                    'logoUrl' => $forPdf ? $logoSrc : ($logoUrl ?: $logoSrc),
                ];
            }

            $resolvedCopyType = $invoice->resolveCopyTypeLabel($copySlug);

            $payloads[] = [
                'invoice' => $invoice,
                'settings' => $companyCache[$companyId]['settings'],
                'logoUrl' => $companyCache[$companyId]['logoUrl'],
                'amountInWords' => $this->numberToIndianWords((float) $invoice->grand_total),
                'copyType' => $resolvedCopyType,
            ];
        }

        return $payloads;
    }

    /**
     * Generate a single combined A4 PDF containing all selected invoices (each starting on a new page),
     * save it to private temporary storage, and return a temporary signed download URL.
     */
    public function generateAndStoreBulkInvoicePdf(\Illuminate\Support\Collection $invoices, ?string $copyType = null): array
    {
        $copySlug = Invoice::normalizeCopyTypeSlug($copyType);

        // Cleanup temporary invoice PDFs older than 60 minutes
        $disk = Storage::disk('local');
        $dir = 'temp_invoices';
        if ($disk->exists($dir)) {
            $cutoff = now()->subMinutes(60)->getTimestamp();
            foreach ($disk->files($dir) as $existingFile) {
                if ($disk->lastModified($existingFile) < $cutoff) {
                    $disk->delete($existingFile);
                }
            }
        }

        $payloads = $this->buildBulkInvoicePayloads($invoices, $copySlug, true);

        $pdf = Pdf::loadView('invoices.bulk', [
            'invoicePayloads' => $payloads,
            'isHtmlView' => false,
            'copyLabel' => $invoices->first()?->resolveCopyTypeLabel($copySlug) ?? 'ORIGINAL FOR BUYER',
        ])->setPaper('a4', 'portrait')
          ->setOption([
              'defaultMediaType' => 'print',
              'isRemoteEnabled' => false,
              'isHtml5ParserEnabled' => true,
              'chroot' => [public_path(), base_path(), storage_path()],
              'defaultFont' => 'DejaVu Sans',
          ]);

        $idsSlug = $invoices->pluck('id')->implode(',');
        $token = substr(hash('sha256', $idsSlug.'|'.$copySlug.'|'.microtime(true)), 0, 16);
        $storageFilename = "bulk_{$copySlug}_{$token}.pdf";
        $storagePath = "{$dir}/{$storageFilename}";
        $disk->put($storagePath, $pdf->output());

        $expiresAt = now()->addMinutes(30);
        $downloadUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'invoices.signed.bulk-download',
            $expiresAt,
            [
                'file' => $storageFilename,
                'copy_type' => $copySlug,
            ]
        );

        return [
            'download_url' => $downloadUrl,
            'file_type' => 'application/pdf',
            'filename' => 'Marina_Aqua_Invoices_Bulk.pdf',
            'invoice_count' => $invoices->count(),
            'copy_type' => $copySlug,
            'storage_path' => $storagePath,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Render combined A4 HTML for bulk printing.
     */
    public function renderBulkInvoiceHtml(\Illuminate\Support\Collection $invoices, ?string $copyType = null, ?string $bulkDownloadUrl = null): string
    {
        $copySlug = Invoice::normalizeCopyTypeSlug($copyType);
        $payloads = $this->buildBulkInvoicePayloads($invoices, $copySlug, false);

        return view('invoices.bulk', [
            'invoicePayloads' => $payloads,
            'isHtmlView' => true,
            'copyLabel' => $invoices->first()?->resolveCopyTypeLabel($copySlug) ?? 'ORIGINAL FOR BUYER',
            'bulkDownloadUrl' => $bulkDownloadUrl,
        ])->render();
    }

    /**
     * Bulk delete authorized invoices inside a database transaction, returning per-invoice results.
     */
    public function bulkDeleteInvoices(array $invoiceIds, ?User $user = null): array
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $invoiceIds)));
        $invoicesById = Invoice::whereIn('id', $uniqueIds)->get()->keyBy('id');

        $deletedIds = [];
        $failed = [];

        DB::transaction(function () use ($uniqueIds, $invoicesById, $user, &$deletedIds, &$failed) {
            foreach ($uniqueIds as $id) {
                $invoice = $invoicesById->get($id);
                if (! $invoice) {
                    $failed[] = [
                        'id' => $id,
                        'reason' => 'Invoice not found or unauthorized.',
                    ];
                    continue;
                }

                $this->deleteInvoice($invoice, $user);
                $deletedIds[] = $id;
            }
        });

        return [
            'deleted_ids' => $deletedIds,
            'deleted_count' => count($deletedIds),
            'failed' => $failed,
        ];
    }

    /**
     * Render professional HTML invoice view.
     * Always reloads the invoice fresh from the database before building the cache key
     * so that any payment updates made during the same request cycle are reflected.
     */
    public function renderInvoiceHtml(Invoice $invoice, ?string $copyType = null)
    {
        // Refresh from DB to pick up the latest paid_amount / balance_due / updated_at
        // that may have been written by recordPayment() or updateInvoice() earlier in the
        // same or a previous request.
        $invoice = $invoice->fresh(['company', 'dealer', 'supply', 'items.product', 'payments'])
            ?? $invoice->load(['company', 'dealer', 'supply', 'items.product', 'payments']);

        $companyId = $invoice->company_id ?: ($invoice->company?->id ?: 1);
        $settings = CompanySetting::withoutGlobalScopes()->where('company_id', $companyId)->first()
            ?? CompanySetting::getSettings($companyId);
        $company = $invoice->company ?: Company::find($companyId);

        $logoUrl = $settings->logo_url ?: $company?->logo_url;
        if (! $logoUrl && $companyId != 1) {
            $defaultSettings = CompanySetting::withoutGlobalScopes()->where('company_id', 1)->first();
            $logoUrl = $defaultSettings?->logo_url;
        }

        // Recalculate the live payment sum from the DB to guard against stale model state.
        $livePaySum = (float) $invoice->payments()->sum('amount');

        $resolvedCopyType = $invoice->resolveCopyTypeLabel($copyType);
        $copyHash = md5($resolvedCopyType);

        // Cache key includes the live payment sum, copy type, and updated_at timestamp so the HTML is
        // regenerated whenever the invoice, its payments, or copy type change.
        $printSuffix = request()->boolean('print') ? 'print' : 'view';
        $cacheKey = "invoice_html_view_v2_{$invoice->id}_{$invoice->updated_at?->timestamp}_{$livePaySum}_{$copyHash}_{$printSuffix}";

        return Cache::remember($cacheKey, 3600, function () use ($invoice, $settings, $logoUrl, $livePaySum, $resolvedCopyType) {
            // Use the live sum for display so the rendered HTML is always accurate.
            $grandTotal = (float) $invoice->grand_total;
            $invoice->paid_amount  = round($livePaySum, 2);
            $invoice->balance_due  = round(max(0.0, $grandTotal - $livePaySum), 2);
            $invoice->payment_status = match (true) {
                $livePaySum >= $grandTotal && $grandTotal > 0 => 'paid',
                $livePaySum > 0                               => 'partially_paid',
                default                                       => 'unpaid',
            };

            return view('invoices.pdf', [
                'invoice'       => $invoice,
                'settings'      => $settings,
                'logoUrl'       => $logoUrl,
                'amountInWords' => $this->numberToIndianWords($grandTotal),
                'copyType'      => $resolvedCopyType,
                'isHtmlView'    => true,
            ])->render();
        });
    }

    /**
     * Convert numeric monetary amount into Indian Rupee words (e.g. "Rupees Eleven Thousand Nine Hundred Ninety Seven Only").
     */
    public function numberToIndianWords(float $number): string
    {
        $words = [
            0 => '', 1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four',
            5 => 'Five', 6 => 'Six', 7 => 'Seven', 8 => 'Eight', 9 => 'Nine',
            10 => 'Ten', 11 => 'Eleven', 12 => 'Twelve', 13 => 'Thirteen',
            14 => 'Fourteen', 15 => 'Fifteen', 16 => 'Sixteen', 17 => 'Seventeen',
            18 => 'Eighteen', 19 => 'Nineteen', 20 => 'Twenty', 30 => 'Thirty',
            40 => 'Forty', 50 => 'Fifty', 60 => 'Sixty', 70 => 'Seventy',
            80 => 'Eighty', 90 => 'Ninety',
        ];

        $convertBelowHundred = function (int $n) use ($words): string {
            if ($n <= 0) {
                return '';
            }
            if ($n < 21) {
                return $words[$n];
            }
            $tens = intdiv($n, 10) * 10;
            $ones = $n % 10;

            return trim($words[$tens].($ones > 0 ? ' '.$words[$ones] : ''));
        };

        $convertIndian = function (int $n) use (&$convertIndian, $convertBelowHundred): string {
            if ($n <= 0) {
                return '';
            }
            $parts = [];
            if ($n >= 10000000) {
                $parts[] = $convertIndian(intdiv($n, 10000000)).' Crore';
                $n %= 10000000;
            }
            if ($n >= 100000) {
                $parts[] = $convertBelowHundred(intdiv($n, 100000)).' Lakh';
                $n %= 100000;
            }
            if ($n >= 1000) {
                $parts[] = $convertBelowHundred(intdiv($n, 1000)).' Thousand';
                $n %= 1000;
            }
            if ($n >= 100) {
                $parts[] = $convertBelowHundred(intdiv($n, 100)).' Hundred';
                $n %= 100;
            }
            if ($n > 0) {
                $parts[] = $convertBelowHundred($n);
            }

            return trim(implode(' ', $parts));
        };

        $whole = (int) floor(abs($number));
        $paise = (int) round((abs($number) - $whole) * 100);
        if ($paise >= 100) {
            $whole += 1;
            $paise -= 100;
        }

        $rupeesText = $whole > 0 ? 'Rupees '.$convertIndian($whole) : 'Zero Rupees';
        $paiseText = $paise > 0 ? ' and '.$convertBelowHundred($paise).' Paise' : '';

        return $rupeesText.$paiseText.' Only';
    }

    /**
     * Identify the lowest available positive invoice number for the company (reusing deleted numbers).
     */
    public function getLowestAvailableInvoiceNumber(int $companyId, ?string $prefix = null): string
    {
        $settings = CompanySetting::where('company_id', $companyId)->first() ?? CompanySetting::first();
        // Prefix is optional! If prefix is null or empty, sequence numbers alone are generated.
        $rawPrefix = $prefix !== null ? $prefix : ($settings?->invoice_prefix ?? '');
        $hasPrefix = ! empty(trim($rawPrefix));
        $cleanPrefix = $hasPrefix ? rtrim(trim($rawPrefix), '-') : '';
        $defaultPadding = (int) ($settings?->invoice_number_padding ?? 0);
        $startNum = (int) ($settings?->next_invoice_number ?: 1);

        // Fetch existing invoice numbers for the company (ignoring permanently deleted invoices)
        $existingInvoices = Invoice::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->pluck('invoice_no')
            ->toArray();

        if (empty($existingInvoices)) {
            if ($hasPrefix) {
                return $defaultPadding > 1
                    ? sprintf("%s-%0{$defaultPadding}d", $cleanPrefix, $startNum)
                    : sprintf("%s-%d", $cleanPrefix, $startNum);
            }
            return $defaultPadding > 1
                ? sprintf("%0{$defaultPadding}d", $startNum)
                : (string) $startNum;
        }

        // Group invoice numbers by prefix
        $groups = [];
        foreach ($existingInvoices as $no) {
            if (preg_match('/^(.*?)(\d+)$/', trim($no), $m)) {
                $p = $m[1];
                $num = (int) $m[2];
                $padLen = strlen($m[2]);
                $groups[$p]['numbers'][] = $num;
                $groups[$p]['pad_lens'][] = $padLen;
            }
        }

        if (empty($groups)) {
            if ($hasPrefix) {
                return $cleanPrefix . '-1';
            }
            return '1';
        }

        // Target prefix: match requested prefix (or empty string if no prefix)
        $targetPrefix = null;
        if (! $hasPrefix) {
            // User requested no prefix: check if empty prefix group exists
            if (isset($groups[''])) {
                $targetPrefix = '';
            }
        } else {
            foreach (array_keys($groups) as $p) {
                if (stripos(rtrim($p, '-'), $cleanPrefix) !== false) {
                    $targetPrefix = $p;
                    break;
                }
            }
        }

        // If no matching group exists, start with startNum
        if ($targetPrefix === null) {
            if ($hasPrefix) {
                $targetPrefix = $cleanPrefix . '-';
                $candidate = $startNum;
                $padLen = $defaultPadding;
                $candidateNo = ($padLen > 1 && $padLen > strlen((string) $candidate))
                    ? $targetPrefix . sprintf("%0{$padLen}d", $candidate)
                    : $targetPrefix . $candidate;

                while (! $this->isInvoiceNumberAvailable($companyId, $candidateNo)) {
                    $candidate++;
                    $candidateNo = ($padLen > 1 && $padLen > strlen((string) $candidate))
                        ? $targetPrefix . sprintf("%0{$padLen}d", $candidate)
                        : $targetPrefix . $candidate;
                }
                return $candidateNo;
            } else {
                $candidate = $startNum;
                $padLen = $defaultPadding;
                $candidateNo = ($padLen > 1 && $padLen > strlen((string) $candidate))
                    ? sprintf("%0{$padLen}d", $candidate)
                    : (string) $candidate;

                while (! $this->isInvoiceNumberAvailable($companyId, $candidateNo)) {
                    $candidate++;
                    $candidateNo = ($padLen > 1 && $padLen > strlen((string) $candidate))
                        ? sprintf("%0{$padLen}d", $candidate)
                        : (string) $candidate;
                }
                return $candidateNo;
            }
        }

        $numbers = array_unique($groups[$targetPrefix]['numbers']);
        sort($numbers);

        $padLen = max($groups[$targetPrefix]['pad_lens']);

        $numSet = array_flip($numbers);
        $min = reset($numbers);
        $max = end($numbers);

        // Find lowest available number: check for gaps starting from min
        $candidate = null;
        for ($i = $min; $i <= $max; $i++) {
            if (! isset($numSet[$i])) {
                $candidate = $i;
                break;
            }
        }

        // If no gaps between min and max, next is max + 1
        if ($candidate === null) {
            $candidate = $max + 1;
        }

        $candidateNo = ($padLen > 1 && $padLen > strlen((string) $candidate))
            ? $targetPrefix . sprintf("%0{$padLen}d", $candidate)
            : $targetPrefix . $candidate;

        // Concurrency safeguard: ensure candidate is not currently taken
        while (! $this->isInvoiceNumberAvailable($companyId, $candidateNo)) {
            $candidate++;
            $candidateNo = ($padLen > 1 && $padLen > strlen((string) $candidate))
                ? $targetPrefix . sprintf("%0{$padLen}d", $candidate)
                : $targetPrefix . $candidate;
        }

        return $candidateNo;
    }

    /**
     * Check if an invoice number is available for use within the company.
     */
    public function isInvoiceNumberAvailable(int $companyId, string $invoiceNo, ?int $excludeInvoiceId = null): bool
    {
        $query = Invoice::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('invoice_no', trim($invoiceNo))
            ->whereNull('deleted_at');

        if ($excludeInvoiceId) {
            $query->where('id', '!=', $excludeInvoiceId);
        }

        return ! $query->exists();
    }

    /**
     * Dedicated method to change an existing invoice number with audit trail and reference synchronization.
     */
    public function updateInvoiceNumber(Invoice $invoice, string $newInvoiceNo, ?string $reason = null, ?User $user = null): Invoice
    {
        $newInvoiceNo = trim($newInvoiceNo);
        if ($newInvoiceNo === $invoice->invoice_no) {
            return $invoice;
        }

        $companyId = $invoice->company_id;
        if (! $this->isInvoiceNumberAvailable($companyId, $newInvoiceNo, $invoice->id)) {
            $nextAvailable = $this->getLowestAvailableInvoiceNumber($companyId);
            throw ValidationException::withMessages([
                'invoice_no' => ["The invoice number '{$newInvoiceNo}' is already in use. Next available number is '{$nextAvailable}'."],
            ]);
        }

        return DB::transaction(function () use ($invoice, $newInvoiceNo, $reason, $user, $companyId) {
            $oldInvoiceNo = $invoice->invoice_no;

            // Audit record
            InvoiceNumberAuditLog::create([
                'company_id' => $companyId,
                'invoice_id' => $invoice->id,
                'old_invoice_no' => $oldInvoiceNo,
                'new_invoice_no' => $newInvoiceNo,
                'reason' => $reason ?? 'Manual edit in invoice manager',
                'changed_by' => $user?->id,
            ]);

            $invoice->invoice_no = $newInvoiceNo;
            $invoice->updated_by = $user?->id;
            $invoice->save();

            // Update dealer ledger references if any
            DealerLedgerEntry::where('company_id', $companyId)
                ->where('reference_id', $invoice->id)
                ->where('reference_no', $oldInvoiceNo)
                ->update(['reference_no' => $newInvoiceNo]);

            return $invoice;
        });
    }

    /**
     * Delete an invoice permanently, immediately releasing its invoice number for reuse.
     */
    public function deleteInvoice(Invoice $invoice, ?User $user = null): bool
    {
        return DB::transaction(function () use ($invoice) {
            // Delete invoice line items
            $invoice->items()->forceDelete();

            // Delete associated payments and credit notes if any
            $invoice->payments()->forceDelete();
            $invoice->creditNotes()->forceDelete();

            // Remove dealer ledger entries
            DealerLedgerEntry::where('company_id', $invoice->company_id)
                ->where('reference_id', $invoice->id)
                ->delete();

            // Permanently delete invoice to release invoice number
            return (bool) $invoice->forceDelete();
        });
    }
}
