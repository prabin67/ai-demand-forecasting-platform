<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryBalance extends Model
{
    use HasFactory;

    protected $fillable = [
        'quantity_on_hand',
        'quantity_reserved',
        'quantity_on_order',
        'last_movement_at',
        'recalculated_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity_on_hand' => 'decimal:3',
            'quantity_reserved' => 'decimal:3',
            'quantity_on_order' => 'decimal:3',
            'last_movement_at' => 'datetime',
            'recalculated_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * Stock physically available to promise.
     */
    public function availableQuantity(): string
    {
        return bcsub($this->quantity_on_hand, $this->quantity_reserved, 3);
    }

    /**
     * Inventory position: what the reorder decision is actually compared against.
     */
    public function inventoryPosition(): string
    {
        return bcadd($this->availableQuantity(), $this->quantity_on_order, 3);
    }
}
