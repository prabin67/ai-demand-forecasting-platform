<?php

namespace App\Models;

use App\Enums\PurchaseOrderStatus;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrder extends Model
{
    use BelongsToOrganization;

    // Written only by PurchaseOrderService, never from a request.
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => PurchaseOrderStatus::class,
            'expected_at' => 'date',
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Order value as an exact decimal string, truncated to two places.
     */
    public function total(): string
    {
        $sum = '0';

        foreach ($this->items as $item) {
            $sum = bcadd($sum, bcmul((string) $item->quantity, (string) ($item->unit_cost ?? '0'), 5), 5);
        }

        return bcadd($sum, '0', 2);
    }

    /**
     * Days between sending and receiving, once both have happened.
     */
    public function actualLeadDays(): ?int
    {
        if ($this->sent_at === null || $this->received_at === null) {
            return null;
        }

        return (int) round(abs($this->sent_at->diffInDays($this->received_at)));
    }
}
