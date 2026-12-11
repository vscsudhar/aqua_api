<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class BottleOtherEntry extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $table = 'bottle_other_entries';

    protected $fillable = [
        'company_id',
        'entry_date',
        'product_id',
        'quantity',
        'amount',
        'total_amount',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'quantity' => 'integer',
            'amount' => 'float',
            'total_amount' => 'float',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (BottleOtherEntry $entry) {
            if (! $entry->isDirty('total_amount') && $entry->product_id !== null) {
                $qty = (int) $entry->quantity;
                $amt = (float) $entry->amount;
                $entry->total_amount = round($qty * $amt, 2);
            }
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(BottleOtherEntryItem::class, 'bottle_other_entry_id');
    }

    /**
     * Return child items, or synthesize a single item for legacy single-product rows.
     */
    public function resolvedItems(): Collection
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->with('product')->get();
        if ($items->isNotEmpty()) {
            return $items;
        }

        if ($this->product_id !== null) {
            return collect([
                (object) [
                    'id' => null,
                    'product_id' => (int) $this->product_id,
                    'product' => $this->product,
                    'quantity' => (int) $this->quantity,
                    'amount' => (float) $this->amount,
                    'total_amount' => (float) $this->total_amount,
                ],
            ]);
        }

        return collect();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
