<?php

namespace App\Services\Forecasting;

use App\Enums\InventoryTransactionType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class DemandSeriesBuilder
{
    /**
     * Weekly demand per product, zero-filled, ending at the last complete week.
     *
     * Demand comes only from transaction types that represent customers
     * (sales and returns). Receipts, transfers and adjustments are ignored.
     * A product's series starts at its first week of demand, so a product
     * launched last month is not padded with a year of false zeros.
     *
     * @param  array<int>|null  $productIds
     * @return array<int, array<string, float>>  product_id => [week_start => demand]
     */
    public function build(
        int $organizationId,
        ?CarbonImmutable $asOf = null,
        ?array $productIds = null,
    ): array {
                $asOf ??= CarbonImmutable::now();

        // Monday of the current week. The current week is incomplete,
        // and forecasting on it would teach the model a false dip.
        $calendarEnd = $asOf->startOfWeek();

        $demandTypes = collect(InventoryTransactionType::cases())
            ->filter(fn (InventoryTransactionType $type) => $type->isDemand())
            ->map(fn (InventoryTransactionType $type) => $type->value)
            ->all();

        // Series stop where the organization's data stops. Padding them with
        // zeros up to today would make stale data look like demand collapsing.
        $lastDemand = DB::table('inventory_transactions')
            ->where('organization_id', $organizationId)
            ->whereIn('type', $demandTypes)
            ->where('occurred_at', '<', $calendarEnd)
            ->max('occurred_at');

        if ($lastDemand === null) {
            return [];
        }

        $dataEnd = CarbonImmutable::parse($lastDemand)->startOfWeek()->addWeek();
        $endExclusive = $dataEnd->lt($calendarEnd) ? $dataEnd : $calendarEnd;

     $rows = DB::table('inventory_transactions')
            ->selectRaw("product_id, date_trunc('week', occurred_at)::date as week_start, -SUM(quantity_change) as demand")
            ->where('organization_id', $organizationId)
            ->whereIn('type', $demandTypes)
            ->where('occurred_at', '<', $endExclusive)
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->groupBy('product_id', 'week_start')
            ->orderBy('product_id')
            ->get();

        $series = [];

        foreach ($rows->groupBy('product_id') as $productId => $productRows) {
            $byWeek = $productRows->pluck('demand', 'week_start');
            $start = CarbonImmutable::parse($productRows->min('week_start'));

            $weeks = [];

            for ($week = $start; $week->lt($endExclusive); $week = $week->addWeek()) {
                $key = $week->toDateString();
                $weeks[$key] = max(0.0, (float) ($byWeek[$key] ?? 0));
            }

            $series[(int) $productId] = $weeks;
        }

        return $series;
    }
}