<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_no' => $this->invoice_no,
            'invoice_date' => $this->invoice_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'dealer_id' => $this->dealer_id,
            'customer_type' => $this->customer_type ?? (!empty($this->customer_company_id) ? 'company' : (!empty($this->dealer_id) ? 'dealer' : 'direct')),
            'customer_company_id' => $this->customer_company_id,
            'customer_company' => $this->whenLoaded('customerCompany', fn () => [
                'id' => $this->customerCompany->id,
                'name' => $this->customerCompany->name,
                'code' => $this->customerCompany->company_code,
                'phone' => $this->customerCompany->phone,
                'gstin' => $this->customerCompany->gstin,
            ]),
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'customer_email' => $this->customer_email,
            'customer_address' => $this->customer_address,
            'customer_gstin' => $this->customer_gstin,
            'place_of_supply' => $this->place_of_supply,
            'is_interstate' => (bool) $this->is_interstate,
            'invoice_type' => $this->invoice_type ?? ((float) $this->tax_total > 0 ? 'with_gst' : 'without_gst'),
            'copy_type' => \App\Models\Invoice::normalizeCopyTypeSlug($this->copy_type),
            'dealer_supply_id' => $this->dealer_supply_id,
            'dealer_supply_no' => $this->supply?->supply_no,
            'subtotal' => (float) $this->subtotal,
            'discount_total' => (float) $this->discount_total,
            'taxable_amount' => (float) $this->taxable_amount,
            'cgst_amount' => (float) $this->cgst_amount,
            'sgst_amount' => (float) $this->sgst_amount,
            'igst_amount' => (float) $this->igst_amount,
            'tax_total' => (float) $this->tax_total,
            'raw_grand_total' => (float) ($this->raw_grand_total ?? ($this->grand_total - $this->round_off)),
            'round_off' => (float) $this->round_off,
            'grand_total' => (float) $this->grand_total,
            'paid_amount' => (float) $this->paid_amount,
            'balance_due' => (float) $this->balance_due,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'payment_mode' => $this->payment_mode,
            'additional_taxes' => $this->additional_taxes,
            'additional_tax_total' => (float) ($this->additional_tax_total ?? 0.0),
            'cancellation_reason' => $this->cancellation_reason,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancelled_by' => $this->canceller?->name,
            'finalized_at' => $this->finalized_at?->toIso8601String(),
            'finalized_by' => $this->finalizer?->name,
            'notes' => $this->notes,
            'terms' => $this->terms,
            'show_bank_details' => (bool) ($this->show_bank_details ?? false),
            'show_contact_number' => (bool) ($this->show_contact_number ?? true),
            'items_count' => $this->whenCounted('items'),
            'items' => InvoiceItemResource::collection($this->whenLoaded('items')),
            'payments' => InvoicePaymentResource::collection($this->whenLoaded('payments')),
            'credit_notes' => CreditNoteResource::collection($this->whenLoaded('creditNotes')),
            'dealer' => $this->whenLoaded('dealer', fn () => [
                'id' => $this->dealer->id,
                'name' => $this->dealer->name,
                'code' => $this->dealer->code,
                'phone' => $this->dealer->phone,
                'gstin' => $this->dealer->gstin,
            ]),
            'created_by' => $this->creator?->name,
            'html_url' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'invoices.signed.view',
                now()->addMinutes(30),
                ['id' => $this->id, 'copy_type' => \App\Models\Invoice::normalizeCopyTypeSlug($this->copy_type)]
            ),
            'pdf_url' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'invoices.signed.download',
                now()->addMinutes(30),
                ['id' => $this->id, 'copy_type' => \App\Models\Invoice::normalizeCopyTypeSlug($this->copy_type)]
            ),
            'print_url' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'invoices.signed.print',
                now()->addMinutes(30),
                ['id' => $this->id, 'copy_type' => \App\Models\Invoice::normalizeCopyTypeSlug($this->copy_type), 'print' => 1]
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
