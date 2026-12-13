<?php

namespace App\Models;

use App\Enums\InventoryTransactionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'type',
        'quantity_change',
        'unit_cost',
        'occurred_at',
        'reference_type',
        'reference_id',
        'batch_reference',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'type' => InventoryTransactionType::class,
            'quantity_change' => 'decimal:3',
            'unit_cost' => 'decimal:2',
            'occurred_at' => 'datetime',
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

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Only movements that represent real customer demand.
     */
    public function scopeDemandOnly(Builder $query): Builder
    {
        return $query->whereIn('type', [
            InventoryTransactionType::Sale->value,
            InventoryTransactionType::Return->value,
        ]);
    }

    public function scopeForPair(Builder $query, int $productId, int $warehouseId): Builder
    {
        return $query->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId);
    }
}
