<?php

namespace App\Enums;

enum InventoryTransactionType: string
{
    case Receipt = 'receipt';
    case Sale = 'sale';
    case Adjustment = 'adjustment';
    case TransferIn = 'transfer_in';
    case TransferOut = 'transfer_out';
    case Return = 'return';
    case Damage = 'damage';
    case OpeningBalance = 'opening_balance';

    /**
     * Whether this type represents real customer demand.
     *
     * Forecasting must train on demand only — not on restocking,
     * transfers between warehouses, or stock corrections.
     */
    public function isDemand(): bool
    {
        return in_array($this, [self::Sale, self::Return], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Receipt => 'Receipt',
            self::Sale => 'Sale',
            self::Adjustment => 'Adjustment',
            self::TransferIn => 'Transfer In',
            self::TransferOut => 'Transfer Out',
            self::Return => 'Customer Return',
            self::Damage => 'Damage / Write-off',
            self::OpeningBalance => 'Opening Balance',
        };
    }
}
