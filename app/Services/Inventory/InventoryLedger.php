<?php

namespace App\Services\Inventory;

use App\Enums\InventoryTransactionType;
use App\Models\InventoryBalance;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class InventoryLedger
{
    /**
     * Record a movement and update the cached balance atomically.
     */
    public function record(
        Product $product,
        Warehouse $warehouse,
        InventoryTransactionType $type,
        string|float|int $quantityChange,
        array $attributes = [],
    ): InventoryTransaction {
        if ($product->organization_id !== $warehouse->organization_id) {
            throw new InvalidArgumentException(
                'Product and warehouse must belong to the same organization.'
            );
        }

        return DB::transaction(function () use ($product, $warehouse, $type, $quantityChange, $attributes) {
            $this->lock($product->id, $warehouse->id);
            $transaction = new InventoryTransaction(array_merge([
                'type' => $type,
                'quantity_change' => $quantityChange,
                'occurred_at' => now(),
            ], $attributes));

            $transaction->organization_id = $product->organization_id;
            $transaction->product_id = $product->id;
            $transaction->warehouse_id = $warehouse->id;
            $transaction->save();

            $this->recalculate($product->id, $warehouse->id, $product->organization_id);

            return $transaction;
        });
    }

    /**
     * Rebuild a cached balance by replaying the ledger.
     *
     * This is the reason the cache can be trusted: it is always
     * reproducible from the transactions, which are never edited.
     */
    public function recalculate(int $productId, int $warehouseId, int $organizationId): InventoryBalance
    {
        return DB::transaction(function () use ($productId, $warehouseId, $organizationId) {
            $this->lock($productId, $warehouseId);
            $query = InventoryTransaction::query()
                ->forPair($productId, $warehouseId);

            $onHand = $query->clone()->sum('quantity_change');
            $lastMovement = $query->clone()->max('occurred_at');

            // Open purchase orders are the source of truth for stock on order.
            $onOrder = DB::table('purchase_order_items as i')
                ->join('purchase_orders as p', 'p.id', '=', 'i.purchase_order_id')
                ->where('p.organization_id', $organizationId)
                ->where('p.status', 'sent')
                ->where('p.warehouse_id', $warehouseId)
                ->where('i.product_id', $productId)
                ->sum('i.quantity');

            $balance = InventoryBalance::query()
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->first() ?? new InventoryBalance;

            $balance->organization_id = $organizationId;
            $balance->product_id = $productId;
            $balance->warehouse_id = $warehouseId;
            $balance->quantity_on_hand = $onHand;
            $balance->quantity_on_order = $onOrder;
            $balance->last_movement_at = $lastMovement;
            $balance->recalculated_at = now();
            $balance->save();

            return $balance;
        });
    }

    /**
     * Makes writers of one product's stock in one warehouse take turns, until the surrounding
     * transaction ends. A PostgreSQL advisory lock, so nothing is left locked if a request dies.
     */
    public function lock(int $productId, int $warehouseId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The stock lock must be taken inside a transaction.');
        }

        DB::select('select pg_advisory_xact_lock(?, ?)', [$productId, $warehouseId]);
    }

    /**
     * Current stock straight from the ledger, bypassing the cache.
     * Used to verify that the cache has not drifted.
     */
    public function quantityFromLedger(int $productId, int $warehouseId): string
    {
        $sum = InventoryTransaction::query()
            ->forPair($productId, $warehouseId)
            ->sum('quantity_change');

        return number_format((float) $sum, 3, '.', '');
    }
}
