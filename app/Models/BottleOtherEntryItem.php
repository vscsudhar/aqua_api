<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class BottleOtherEntryItem extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $table = 'bottle_other_entry_items';

    protected $fillable = [
        'bottle_other_entry_id',
        'company_id',
        'product_id',
        'quantity',
        'amount',
        'total_amount',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'amount' => 'float',
            'total_amount' => 'float',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (BottleOtherEntryItem $item) {
            $qty = (int) $item->quantity;
            $amt = (float) $item->amount;
            $item->total_amount = round($qty * $amt, 2);
        });
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(BottleOtherEntry::class, 'bottle_other_entry_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
