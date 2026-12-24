<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class SupplierProduct extends Pivot
{
    use HasFactory;

    protected $table = 'supplier_products';

    public $incrementing = true;

    protected $fillable = [
        'supplier_sku',
        'unit_cost',
        'order_cost',
        'lead_time_days',
        'lead_time_std_dev_days',
        'minimum_order_quantity',
        'order_multiple',
        'is_preferred',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'unit_cost' => 'decimal:2',
            'order_cost' => 'decimal:2',
            'is_preferred' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
