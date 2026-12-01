<?php

namespace App\Http\Requests\Supply;

use Illuminate\Foundation\Http\FormRequest;

class StoreDealerSupplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'dealer_id' => ['required', 'exists:dealers,id'],
            'supply_date' => ['nullable', 'date'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'adjustment_amount' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit' => ['nullable', 'string', 'max:50'],
            'items.*.custom_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            // Optional immediate payment
            'payment_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'payment_date' => ['nullable', 'date'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'payment_notes' => ['nullable', 'string', 'max:500'],
            'include_in_ledger_amount' => ['nullable', 'boolean'],
            'extra_amount' => ['nullable', 'numeric', 'min:0'],
            'extra_amount_category' => ['nullable', 'string', 'in:filling,refill,bottle,others'],
            'confirm_extra_adjustment' => ['nullable', 'boolean'],
            'bottle_product_id' => ['nullable', 'exists:products,id'],
            'payment_splits' => ['nullable', 'array'],
            'payment_splits.*.payment_mode' => ['required_with:payment_splits', 'string'],
            'payment_splits.*.amount' => ['required_with:payment_splits', 'numeric', 'gt:0'],
            'payment_splits.*.reference_no' => ['nullable', 'string', 'max:100'],
            'payment_splits.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
