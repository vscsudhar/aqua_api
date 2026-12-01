<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class DealerPayment extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $table = 'dealer_payments';

    protected $fillable = [
        'company_id',
        'payment_no',
        'idempotency_key',
        'dealer_id',
        'dealer_supply_id',
        'payment_date',
        'amount',
        'payment_method',
        'payment_mode',
        'reference_no',
        'status',
        'remarks',
        'notes',
        'collected_by',
        'created_by',
        'updated_by',
        'include_in_ledger_amount',
        'extra_amount',
        'extra_amount_category',
        'ledger_adjustment_status',
        'bottle_other_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'amount' => 'decimal:2',
            'extra_amount' => 'decimal:2',
            'include_in_ledger_amount' => 'boolean',
        ];
    }

    public function dealer(): BelongsTo
    {
        return $this->belongsTo(Dealer::class, 'dealer_id');
    }

    public function supply(): BelongsTo
    {
        return $this->belongsTo(DealerSupply::class, 'dealer_supply_id');
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function details(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DealerPaymentDetail::class, 'dealer_payment_id');
    }

    public function isSplit(): bool
    {
        return strtolower($this->payment_method ?? '') === 'split' ||
               strtolower($this->payment_mode ?? '') === 'split' ||
               $this->details()->count() > 1;
    }

    public function ledgerEntry(): HasOne
    {
        return $this->hasOne(DealerLedgerEntry::class, 'reference_id')
            ->where('entry_type', 'payment');
    }

    public function extraLedgerEntry(): HasOne
    {
        return $this->hasOne(DealerLedgerEntry::class, 'reference_id')
            ->where('entry_type', 'adjustment');
    }

    /**
     * Synchronizes this collection into the ledger immediately.
     */
    public function syncLedgerEntry(?int $userId = null): ?DealerLedgerEntry
    {
        if ($this->status !== 'completed') {
            $this->ledgerEntry()?->delete();
            $this->extraLedgerEntry()?->delete();

            return null;
        }

        $entryDate = $this->payment_date ? $this->payment_date->toDateString() : Carbon::today('Asia/Kolkata')->toDateString();
        $totalAmount = (float) $this->amount;
        $extraAmount = round(max(0.0, (float) ($this->extra_amount ?? 0.0)), 2);
        $baseAmount = round(max(0.0, $totalAmount - $extraAmount), 2);
        $dealer = $this->dealer;
        $method = $this->isSplit() ? 'SPLIT' : strtoupper($this->payment_method ?? 'CASH');

        $narration = "Collection: {$this->payment_no} via {$method}".($this->reference_no ? " (Ref: {$this->reference_no})" : '');
        if ($dealer) {
            $narration .= " from {$dealer->name}";
        }

        // Sync extra filling adjustment entry (only when extra_amount > 0 and category is 'filling' and status is 'added')
        $extraEntry = $this->extraLedgerEntry()->first();
        if ($extraAmount > 0.0001 && ($this->extra_amount_category ?? null) === 'filling' && ($this->ledger_adjustment_status ?? 'none') === 'added') {
            $extraNarration = "Extra Filling Adjustment: {$this->payment_no}".($dealer ? " from {$dealer->name}" : '');
            if ($extraEntry) {
                $extraEntry->update([
                    'entry_date' => $entryDate,
                    'reference_no' => $this->payment_no,
                    'debit' => 0.00,
                    'credit' => $extraAmount,
                    'narration' => $extraNarration,
                ]);
            } else {
                DealerLedgerEntry::create([
                    'company_id' => $this->company_id,
                    'dealer_id' => $this->dealer_id,
                    'entry_date' => $entryDate,
                    'entry_type' => 'adjustment',
                    'reference_id' => $this->id,
                    'reference_no' => $this->payment_no,
                    'debit' => 0.00,
                    'credit' => $extraAmount,
                    'narration' => $extraNarration,
                    'created_by' => $userId ?? $this->created_by,
                ]);
            }
        } elseif ($extraEntry) {
            $extraEntry->delete();
        }

        $entry = $this->ledgerEntry()->first();
        if ($baseAmount <= 0.0001) {
            if ($entry) {
                $entry->delete();
            }

            return null;
        }

        if ($entry) {
            $entry->update([
                'entry_date' => $entryDate,
                'reference_no' => $this->payment_no,
                'debit' => 0.00,
                'credit' => $baseAmount,
                'narration' => $narration,
            ]);

            return $entry;
        }

        return DealerLedgerEntry::create([
            'company_id' => $this->company_id,
            'dealer_id' => $this->dealer_id,
            'entry_date' => $entryDate,
            'entry_type' => 'payment',
            'reference_id' => $this->id,
            'reference_no' => $this->payment_no,
            'debit' => 0.00,
            'credit' => $baseAmount,
            'narration' => $narration,
            'created_by' => $userId ?? $this->created_by,
        ]);
    }
}
