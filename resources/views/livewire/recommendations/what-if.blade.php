<div class="space-y-6">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">What if: {{ $rec->product->name }}</flux:heading>
            <flux:subheading>
                <span class="font-mono">{{ $rec->product->sku }}</span>
                · {{ $rec->supplier?->name ?? 'No supplier' }}
            </flux:subheading>
        </div>

        <flux:button variant="ghost" :href="route('recommendations.index', ['q' => $rec->product->sku])" wire:navigate>
            Back to recommendations
        </flux:button>
    </div>

    @if (! $scenario)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="No forecast for this product">
            The forecast behind this recommendation is no longer available.
        </flux:callout>
    @else
        <flux:callout icon="information-circle" heading="Nothing on this page is saved">
            Change an assumption to see how the plan would respond. The calculation is the one the planner uses,
            so with no changes the Scenario column matches the current plan.
        </flux:callout>

        <div class="grid gap-6 lg:grid-cols-3">
            <div class="space-y-4 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading size="lg">Assumptions</flux:heading>

                <flux:input
                    wire:model.live.debounce.500ms="serviceLevel"
                    type="number" step="0.1" min="50" max="99.9"
                    label="Service level (%)"
                    description="Target chance of not running out while an order is on its way."
                />

                <flux:input
                    wire:model.live.debounce.500ms="leadDays"
                    type="number" step="1" min="1" max="365"
                    label="Lead time (days)"
                />

                <flux:input
                    wire:model.live.debounce.500ms="leadStdDays"
                    type="number" step="0.5" min="0" max="180"
                    label="Lead time variation (± days)"
                />

                <flux:input
                    wire:model.live.debounce.500ms="demandChange"
                    type="number" step="5" min="-90" max="300"
                    label="Demand change (%)"
                    description="Scales the forecast and its error. Negative for a slowdown."
                />

                <flux:input
                    wire:model.live.debounce.500ms="coverWeeks"
                    type="number" step="1" min="0" max="52"
                    label="Weeks of cover to buy"
                    description="Used when there is no cost per order below."
                />

                <div class="space-y-4 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    <flux:heading size="sm">Cost of ordering</flux:heading>

                    <flux:input
                        wire:model.live.debounce.500ms="orderCost"
                        type="number" step="0.01" min="0.01"
                        label="Cost per order"
                        description="Shipping, handling and admin each time an order is placed, in your currency. Blank sizes orders by weeks of cover instead."
                    />

                    <flux:input
                        wire:model.live.debounce.500ms="holdingRate"
                        type="number" step="0.5" min="0.1" max="100"
                        label="Holding cost per year (% of unit cost)"
                        description="What it costs to keep a unit in stock for a year."
                    />
                </div>

                <flux:button variant="ghost" wire:click="resetScenario">Reset to current plan</flux:button>
            </div>

            <div class="space-y-6 lg:col-span-2">
                <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                            <tr>
                                <th class="px-4 py-3 font-medium">Measure</th>
                                <th class="px-4 py-3 text-right font-medium">Current plan</th>
                                <th class="px-4 py-3 text-right font-medium">Scenario</th>
                                <th class="px-4 py-3 text-right font-medium">Change</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                            @foreach ($rows as $row)
                                <tr wire:key="row-{{ $loop->index }}">
                                    <td class="px-4 py-3">{{ $row['label'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums text-zinc-500">{{ $row['base'] }}</td>
                                    <td class="px-4 py-3 text-right font-semibold tabular-nums">{{ $row['scenario'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums text-zinc-500">{{ $row['change'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($sizing !== null)
                    <div class="rounded-lg border border-zinc-200 p-4 text-sm dark:border-zinc-700">
                        <flux:heading size="sm" class="mb-1">Order size by cost</flux:heading>
                        <p>
                            The cheapest order size over a year is about
                            <span class="font-semibold tabular-nums">{{ number_format($sizing['eoq'], 0) }}</span>
                            units.
                            @if ($sizing['reason'])
                                The order size used here is
                                <span class="font-semibold tabular-nums">{{ number_format($sizing['lot'], 0) }}</span>
                                units, which is
                                <span class="font-semibold tabular-nums">{{ number_format($sizing['weeks'], 1) }}</span>
                                weeks of demand, {{ $sizing['reason'] }}.
                            @else
                                That is
                                <span class="font-semibold tabular-nums">{{ number_format($sizing['weeks'], 1) }}</span>
                                weeks of demand.
                            @endif
                            A smaller order means paying for orders more often; a larger one means holding more stock.
                            Yearly cost at the order size used:
                            <span class="font-semibold tabular-nums">{{ config('foresight.currency') }} {{ number_format($scenario['annual_ordering_cost'] + $scenario['annual_holding_cost'], 0) }}</span>
                            ({{ number_format($scenario['annual_ordering_cost'], 0) }} ordering, {{ number_format($scenario['annual_holding_cost'], 0) }} holding, including safety stock).
                            The supplier's minimum and multiple can make the real order larger.
                        </p>
                    </div>
                @elseif ($orderCostSet)
                    <p class="text-xs text-zinc-500">
                        Orders are sized by weeks of cover because the product has no unit cost to hold stock at,
                        or no demand is forecast. Add a unit cost to size orders by cost.
                    </p>
                @else
                    <p class="text-xs text-zinc-500">
                        Orders are sized by weeks of cover. Enter a cost per order (and make sure the product has a unit cost)
                        to size them by cost instead.
                    </p>
                @endif

                <p class="text-xs text-zinc-500">
                    Stock position is held at {{ $assumptions['position'] }}, as it was when this recommendation was generated.
                    Supplier minimum order: {{ $assumptions['minimum'] }}{{ $assumptions['multiple'] ? ', in multiples of '.$assumptions['multiple'] : '' }}.
                </p>

                <div>
                    <flux:heading size="lg" class="mb-1">What a higher service level costs</flux:heading>
                    <flux:text size="sm" class="mb-2">
                        With the other assumptions as set on the left. Yearly cost is ordering plus holding, safety stock included;
                        it appears when a cost per order is set. It does not include the cost of running out.
                    </flux:text>

                    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                                <tr>
                                    <th class="px-4 py-2 font-medium">Service level</th>
                                    <th class="px-4 py-2 text-right font-medium">Safety stock</th>
                                    <th class="px-4 py-2 text-right font-medium">Reorder point</th>
                                    <th class="px-4 py-2 text-right font-medium">Safety stock value ({{ config('foresight.currency') }})</th>
                                    <th class="px-4 py-2 text-right font-medium">Yearly cost ({{ config('foresight.currency') }})</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                                @foreach ($tradeoff as $line)
                                    <tr wire:key="tradeoff-{{ $loop->index }}">
                                        <td class="px-4 py-2">{{ $line['level'] }}</td>
                                        <td class="px-4 py-2 text-right tabular-nums">{{ $line['safety_stock'] }}</td>
                                        <td class="px-4 py-2 text-right tabular-nums">{{ $line['reorder_point'] }}</td>
                                        <td class="px-4 py-2 text-right tabular-nums">{{ $line['value'] }}</td>
                                        <td class="px-4 py-2 text-right tabular-nums">{{ $line['yearly_cost'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
