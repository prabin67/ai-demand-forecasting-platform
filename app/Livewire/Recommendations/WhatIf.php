<?php

namespace App\Livewire\Recommendations;

use App\Models\DemandForecast;
use App\Models\ReorderRecommendation;
use App\Models\ReorderRule;
use App\Models\SupplierProduct;
use App\Services\Inventory\InventoryMath;
use App\Services\Inventory\ReorderCalculator;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class WhatIf extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $recommendationId;

    // Untyped on purpose: a cleared number input arrives as '' and a typed float would throw.
    public $serviceLevel;

    public $leadDays;

    public $leadStdDays;

    public $demandChange = 0;

    public $coverWeeks;

    // Cost of one order and yearly holding cost (% of unit cost). A blank order cost means
    // orders are sized by weeks of cover, as before. Untyped like the fields above.
    /** @var float|int|string|null */
    public $orderCost = '';

    /** @var float|int|string|null */
    public $holdingRate = '';

    // The last cost values that passed validation. The scenario is calculated from these, so a
    // bad entry shows its message and leaves the last good scenario on screen.
    /** @var float|int|string|null */
    #[Locked]
    public $appliedOrderCost = '';

    /** @var float|int|string|null */
    #[Locked]
    public $appliedHoldingRate = '';

    public function mount(ReorderRecommendation $recommendation): void
    {
        $this->authorize('reorder.view');

        $this->recommendationId = $recommendation->id;
        $this->loadBaseline($recommendation);
    }

    /** @return array<string, array<int, string>> */
    protected function rules(): array
    {
        return [
            // Blank is allowed: it means orders are sized by weeks of cover.
            'orderCost' => ['nullable', 'numeric', 'min:0.01', 'max:1000000000'],
            'holdingRate' => ['required', 'numeric', 'between:0.1,100'],
        ];
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'orderCost.numeric' => 'Enter the cost per order as a number, or leave it blank to size orders by weeks of cover.',
            'orderCost.min' => 'The cost per order must be at least 0.01. Leave it blank to size orders by weeks of cover.',
            'orderCost.max' => 'The cost per order is too large. Enter 1,000,000,000 or less.',
            'holdingRate.required' => 'Enter the holding cost as a percentage between 0.1 and 100.',
            'holdingRate.numeric' => 'Enter the holding cost as a number between 0.1 and 100.',
            'holdingRate.between' => 'The holding cost must be between 0.1% and 100% of the unit cost a year.',
        ];
    }

    public function updatedOrderCost(): void
    {
        $this->resetErrorBag('orderCost');
        $this->validateOnly('orderCost');
        $this->appliedOrderCost = $this->orderCost;
    }

    public function updatedHoldingRate(): void
    {
        $this->resetErrorBag('holdingRate');
        $this->validateOnly('holdingRate');
        $this->appliedHoldingRate = $this->holdingRate;
    }

    public function resetScenario(): void
    {
        $this->resetErrorBag();
        $this->loadBaseline(ReorderRecommendation::findOrFail($this->recommendationId));
    }

    private function loadBaseline(ReorderRecommendation $rec): void
    {
        $rule = ReorderRule::query()->where('product_id', $rec->product_id)->first();

        $this->serviceLevel = round($rec->service_level * 100, 1);
        $this->leadDays = $rec->lead_time_days;
        $this->leadStdDays = $rec->lead_time_std_days;
        $this->demandChange = 0;
        $this->coverWeeks = (int) ($rule?->cover_weeks ?? config('inventory.default_cover_weeks'));

        $orderCost = $rec->order_cost ?? $this->source($rec)->order_cost ?? config('inventory.default_order_cost');
        $this->orderCost = is_numeric($orderCost) && (float) $orderCost > 0 ? round((float) $orderCost, 2) : '';

        $this->holdingRate = round(
            (float) ($rec->holding_cost_rate ?? config('inventory.default_holding_rate', 0.2)) * 100,
            1,
        );

        $this->appliedOrderCost = $this->orderCost;
        $this->appliedHoldingRate = $this->holdingRate;
    }

    private function source(ReorderRecommendation $rec): ?SupplierProduct
    {
        if ($rec->supplier_id === null) {
            return null;
        }

        return SupplierProduct::query()
            ->where('organization_id', $rec->organization_id)
            ->where('supplier_id', $rec->supplier_id)
            ->where('product_id', $rec->product_id)
            ->first();
    }

    public function render(): View
    {
        // Resolved by id through the tenant scope, like every other action.
        $rec = ReorderRecommendation::with(['product', 'supplier'])->findOrFail($this->recommendationId);

        $weekly = DemandForecast::query()
            ->where('forecast_run_id', $rec->forecast_run_id)
            ->where('product_id', $rec->product_id)
            ->orderBy('period_start')
            ->get()
            ->map(fn ($row) => (float) $row->forecast_quantity)
            ->all();

        if ($weekly === []) {
            return view('livewire.recommendations.what-if', [
                'rec' => $rec, 'scenario' => null, 'rows' => [], 'tradeoff' => [], 'assumptions' => [],
                'sizing' => null, 'orderCostSet' => false,
            ]);
        }

        $source = $this->source($rec);

        $minimum = (int) ($source?->minimum_order_quantity ?? 1);
        $multiple = $source?->order_multiple !== null ? (int) $source->order_multiple : null;

        $serviceLevel = $this->number($this->serviceLevel, $rec->service_level * 100, 50, 99.9) / 100;
        $leadDays = $this->number($this->leadDays, $rec->lead_time_days, 1, 365);
        $leadStd = $this->number($this->leadStdDays, $rec->lead_time_std_days, 0, 180);
        $factor = 1 + $this->number($this->demandChange, 0, -90, 300) / 100;
        $cover = (int) round($this->number($this->coverWeeks, (float) config('inventory.default_cover_weeks'), 0, 52));

        // A change in demand scales the forecast and its error together.
        $scaled = array_map(fn (float $value) => $value * $factor, $weekly);
        $std = $rec->demand_std * $factor;

        $cost = $source?->unit_cost ?? $rec->product->unit_cost;
        $unitCost = $cost === null ? null : (float) $cost;

        // Orders are sized by cost only when there is an order cost and a unit cost to hold stock at.
        $orderCost = is_numeric($this->appliedOrderCost) && (float) $this->appliedOrderCost > 0
            ? min(1_000_000_000.0, (float) $this->appliedOrderCost)
            : null;
        $holdingRate = $this->number($this->appliedHoldingRate, (float) config('inventory.default_holding_rate', 0.2) * 100, 0, 100) / 100;
        $holdingPerUnit = $unitCost === null ? null : $holdingRate * $unitCost;

        $run = fn (float $level) => ReorderCalculator::calculate(
            weekly: $scaled,
            weeklyStd: $std,
            position: $rec->inventory_position,
            leadDays: $leadDays,
            leadStdDays: $leadStd,
            serviceLevel: $level,
            coverWeeks: $cover,
            minimum: $minimum,
            multiple: $multiple,
            orderCost: $orderCost,
            holdingPerUnit: $holdingPerUnit,
        );

        $scenario = $run($serviceLevel);

        $tradeoff = collect([0.90, 0.95, 0.975, 0.99, 0.995])->map(function (float $level) use ($run, $unitCost) {
            $result = $run($level);

            $yearly = $result['annual_ordering_cost'] === null
                ? null
                : $result['annual_ordering_cost'] + $result['annual_holding_cost'];

            return [
                'level' => rtrim(rtrim(number_format($level * 100, 1), '0'), '.').'%',
                'safety_stock' => number_format($result['safety_stock'], 0),
                'reorder_point' => number_format($result['reorder_point'], 0),
                'value' => $unitCost === null ? '—' : number_format($result['safety_stock'] * $unitCost, 0),
                'yearly_cost' => $yearly === null ? '—' : number_format($yearly, 0),
            ];
        })->all();

        $sizing = $this->sizing($scenario, $minimum, $multiple);

        return view('livewire.recommendations.what-if', [
            'rec' => $rec,
            'scenario' => $scenario,
            'rows' => $this->rows($rec, $scenario, $unitCost, $sizing),
            'sizing' => $sizing,
            'orderCostSet' => $orderCost !== null,
            'tradeoff' => $tradeoff,
            'assumptions' => [
                'position' => number_format($rec->inventory_position, 0),
                'minimum' => $minimum,
                'multiple' => $multiple,
            ],
        ]);
    }

    /**
     * What order size the cost model arrived at, and what the screen actually uses.
     * The cheapest size is rounded to the supplier's minimum and multiple, then kept between
     * the shortest and longest cycle allowed, so the two can differ and the screen says why.
     *
     * @param  array<string, mixed>  $s
     * @return array{eoq: float, lot: float, weeks: float, reason: string|null}|null
     */
    private function sizing(array $s, int $minimum, ?int $multiple): ?array
    {
        $eoq = $s['economic_order_quantity'];
        $weeks = $s['order_cycle_weeks'];

        if ($eoq === null || $weeks === null || $weeks <= 0) {
            return null;
        }

        $shortest = (float) config('inventory.min_cycle_weeks', 1);
        $longest = (float) config('inventory.max_cycle_weeks', 26);

        // The lot used is the gap between the order-up-to level and the reorder point.
        $lot = $s['order_up_to_level'] - $s['reorder_point'];
        $demandPerWeek = $lot / $weeks;
        $wanted = $demandPerWeek > 0 ? InventoryMath::orderQuantity($eoq, $minimum, $multiple) / $demandPerWeek : $weeks;

        $reason = match (true) {
            $wanted > $longest => 'capped at the limit of '.rtrim(rtrim(number_format($longest, 1), '0'), '.').' weeks',
            $wanted < $shortest => 'raised to the minimum of '.rtrim(rtrim(number_format($shortest, 1), '0'), '.').($shortest == 1.0 ? ' week' : ' weeks'),
            abs($lot - $eoq) >= 0.5 => "rounded to the supplier's minimum and multiple",
            default => null,
        };

        return ['eoq' => (float) $eoq, 'lot' => (float) $lot, 'weeks' => (float) $weeks, 'reason' => $reason];
    }

    private function number(mixed $value, float $fallback, float $min, float $max): float
    {
        $number = is_numeric($value) ? (float) $value : $fallback;

        return min($max, max($min, $number));
    }

    /**
     * Rows are formatted here so the view stays plain markup.
     *
     * @param  array<string, mixed>  $s
     * @param  array{eoq: float, lot: float, weeks: float, reason: string|null}|null  $sizing
     * @return array<int, array{label: string, base: string, scenario: string, change: string}>
     */
    private function rows(ReorderRecommendation $rec, array $s, ?float $unitCost, ?array $sizing = null): array
    {
        $row = function (string $label, ?float $base, ?float $now, int $decimals = 0, string $suffix = ''): array {
            // Nothing to show for the scenario: blank both columns.
            if ($now === null) {
                return ['label' => $label, 'base' => '—', 'scenario' => '—', 'change' => ''];
            }

            // The current plan has no value (for example it was not sized by cost): show the scenario alone.
            if ($base === null) {
                return ['label' => $label, 'base' => '—', 'scenario' => number_format($now, $decimals).$suffix, 'change' => ''];
            }

            $diff = $now - $base;

            return [
                'label' => $label,
                'base' => number_format($base, $decimals).$suffix,
                'scenario' => number_format($now, $decimals).$suffix,
                'change' => abs($diff) < 0.5 * 10 ** -$decimals
                    ? '—'
                    : ($diff > 0 ? '+' : '−').number_format(abs($diff), $decimals).$suffix,
            ];
        };

        $rows = [
            $row('Demand over lead time', $rec->lead_time_demand, $s['lead_time_demand']),
            $row('Safety stock', $rec->safety_stock, $s['safety_stock']),
            $row('Reorder point', $rec->reorder_point, $s['reorder_point']),
            $row('Order-up-to level', $rec->order_up_to_level, $s['order_up_to_level']),
            $row('Chance of a stockout', $rec->stockout_risk * 100, $s['stockout_risk'] * 100, 1, '%'),
            [
                'label' => 'Risk level',
                'base' => $rec->risk_level->label(),
                'scenario' => $s['risk_level']->label(),
                'change' => $rec->risk_level === $s['risk_level'] ? '—' : 'changed',
            ],
            $row('Recommended order', $rec->recommended_quantity, (float) $s['recommended_quantity']),
            $row('Days of cover', $rec->days_of_cover, $s['days_of_cover']),
        ];

        if ($unitCost !== null) {
            $rows[] = $row('Safety stock value ('.config('foresight.currency').')', $rec->safety_stock * $unitCost, $s['safety_stock'] * $unitCost);
        }

        if ($s['economic_order_quantity'] !== null) {
            $currency = config('foresight.currency');
            $baseTotal = $rec->annual_ordering_cost === null || $rec->annual_holding_cost === null
                ? null
                : $rec->annual_ordering_cost + $rec->annual_holding_cost;

            $rows[] = $row('Economic order quantity', $rec->economic_order_quantity, $s['economic_order_quantity']);
            $rows[] = $row('Order size used (units)', null, $sizing['lot'] ?? null);
            $rows[] = $row('Order cycle (weeks)', null, $s['order_cycle_weeks'], 1);
            $rows[] = $row("Yearly ordering cost ({$currency})", $rec->annual_ordering_cost, $s['annual_ordering_cost']);
            $rows[] = $row("Yearly holding cost ({$currency})", $rec->annual_holding_cost, $s['annual_holding_cost']);
            $rows[] = $row("Yearly total ({$currency})", $baseTotal, $s['annual_ordering_cost'] + $s['annual_holding_cost']);
        }

        return $rows;
    }
}
