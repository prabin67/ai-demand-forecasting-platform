<div class="space-y-6">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ $product->name }}</flux:heading>
            <flux:subheading>
                <span class="font-mono">{{ $product->sku }}</span>
                @if ($product->category) · {{ $product->category->name }} @endif
            </flux:subheading>
        </div>

        <flux:button variant="ghost" :href="route('forecasts.index')" wire:navigate>Back to forecasts</flux:button>
    </div>

    @if (! $item)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="No forecast for this product">
            It may have too little sales history (at least 28 weeks are needed), or no forecast has been run yet.
        </flux:callout>
    @else
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <p class="text-xs text-zinc-500">Method chosen</p>
                <p class="mt-1 text-lg font-semibold">{{ ucfirst(str_replace('_', ' ', $item->selected_model)) }}</p>
            </div>
            <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <p class="text-xs text-zinc-500">Error (WAPE)</p>
                <p class="mt-1 text-lg font-semibold tabular-nums">
                    {{ $item->wape === null ? '—' : round((float) $item->wape * 100, 1).'%' }}
                </p>
            </div>
            <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <p class="text-xs text-zinc-500">Average miss per week</p>
                <p class="mt-1 text-lg font-semibold tabular-nums">{{ number_format((float) $item->mae, 1) }}</p>
            </div>
            <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <p class="text-xs text-zinc-500">Bias per week</p>
                <p class="mt-1 text-lg font-semibold tabular-nums">{{ number_format((float) $item->bias, 1) }}</p>
                <p class="text-xs text-zinc-500">Positive means over-forecast</p>
            </div>
        </div>

        @if ($chart)
            <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="mb-2 flex flex-wrap items-center gap-4 text-xs text-zinc-600 dark:text-zinc-400">
                    <span class="flex items-center gap-1"><span class="inline-block h-0.5 w-5 bg-zinc-500"></span> Weekly demand</span>
                    <span class="flex items-center gap-1"><span class="inline-block h-0.5 w-5 bg-blue-500"></span> Forecast</span>
                    <span class="flex items-center gap-1"><span class="inline-block h-3 w-5 bg-blue-500/20"></span> 80% range</span>
                </div>

                <svg viewBox="0 0 {{ $chart['width'] }} {{ $chart['height'] }}" class="w-full" role="img"
                     aria-label="Weekly demand history and forecast">
                    @foreach ($chart['ticks'] as $tick)
                        <line x1="{{ $chart['left'] }}" x2="{{ $chart['right'] }}" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}"
                              class="stroke-zinc-200 dark:stroke-zinc-700" stroke-width="1" />
                        <text x="{{ $chart['left'] - 6 }}" y="{{ $tick['y'] + 4 }}" text-anchor="end"
                              class="fill-zinc-500" font-size="11">{{ $tick['label'] }}</text>
                    @endforeach

                         @foreach ($chart['columns'] as $i => $column)
                        <rect x="{{ $column['x'] }}" y="12" width="{{ $column['width'] }}" height="240"
                              class="fill-transparent hover:fill-zinc-500/10">
                            <title>Week starting {{ $tips[$i] ?? '' }}</title>
                        </rect>
                    @endforeach

                    @if ($chart['band'] !== '')
                        <polygon points="{{ $chart['band'] }}" class="fill-blue-500/20" />
                    @endif

                    @if ($chart['split_x'] !== null)
                        <line x1="{{ $chart['split_x'] }}" x2="{{ $chart['split_x'] }}" y1="12" y2="252"
                              class="stroke-zinc-400" stroke-width="1" stroke-dasharray="4 4" />
                    @endif

                    <polyline points="{{ $chart['history'] }}" fill="none" class="stroke-zinc-500" stroke-width="1.5" />

                    @if ($chart['forecast'] !== '')
                        <polyline points="{{ $chart['forecast'] }}" fill="none" class="stroke-blue-500" stroke-width="2" />
                    @endif

                    @if ($labels['start'])
                        <text x="{{ $chart['left'] }}" y="{{ $chart['label_y'] }}" text-anchor="start" class="fill-zinc-500" font-size="11">{{ $labels['start'] }}</text>
                    @endif
                    @if ($chart['split_x'] !== null)
                        <text x="{{ $chart['split_x'] }}" y="{{ $chart['label_y'] }}" text-anchor="middle" class="fill-zinc-500" font-size="11">{{ $labels['split'] }}</text>
                    @endif
                    @if ($chart['end_x'] !== null)
                        <text x="{{ $chart['end_x'] }}" y="{{ $chart['label_y'] }}" text-anchor="end" class="fill-zinc-500" font-size="11">{{ $labels['end'] }}</text>
                    @endif
                </svg>
            </div>
        @endif

        <div class="grid gap-6 lg:grid-cols-2">
            <div>
                <flux:heading size="lg" class="mb-2">How the methods compared</flux:heading>
                <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                            <tr>
                                <th class="px-4 py-2 font-medium">Method</th>
                                <th class="px-4 py-2 text-right font-medium">Avg miss</th>
                                <th class="px-4 py-2 text-right font-medium">WAPE</th>
                                <th class="px-4 py-2 text-right font-medium">Bias</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                            @foreach (collect($item->model_scores ?? [])->sortBy('mae') as $name => $score)
                                <tr class="{{ $name === $item->selected_model ? 'bg-lime-50 dark:bg-lime-950/30' : '' }}">
                                    <td class="px-4 py-2">
                                        {{ ucfirst(str_replace('_', ' ', $name)) }}
                                        @if ($name === $item->selected_model)
                                            <flux:badge size="sm" color="lime" class="ml-1">chosen</flux:badge>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ number_format($score['mae'], 1) }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">
                                        {{ $score['wape'] === null ? '—' : round($score['wape'] * 100, 1).'%' }}
                                    </td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ number_format($score['bias'], 1) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-zinc-500">
                     These scores come from the {{ $run->holdout_periods }} weeks before the most recent
                    {{ $run->holdout_periods }}. The method with the smallest average miss is chosen, then judged
                    on the most recent weeks, which it never saw. The figures at the top of the page show that judgment.
                    A method is left out if the product has too little history for it.
                </p>
            </div>

            <div>
                <flux:heading size="lg" class="mb-2">Stock decision</flux:heading>
                @if ($recommendation)
                    <div class="space-y-1 rounded-lg border border-zinc-200 p-4 text-sm dark:border-zinc-700">
                        <p>
                            <flux:badge size="sm" :color="$recommendation->risk_level->color()">{{ $recommendation->risk_level->label() }}</flux:badge>
                            <span class="ml-1 text-zinc-500">{{ round($recommendation->stockout_risk * 100) }}% chance of a stockout before a new order arrives</span>
                        </p>
                        <p>Stock position: <span class="tabular-nums">{{ number_format($recommendation->inventory_position, 0) }}</span></p>
                        <p>Reorder point: <span class="tabular-nums">{{ number_format($recommendation->reorder_point, 0) }}</span>
                            (demand over lead time {{ number_format($recommendation->lead_time_demand, 0) }} + safety stock {{ number_format($recommendation->safety_stock, 0) }})</p>
                        <p>Recommended order:
                            <span class="font-semibold tabular-nums">{{ $recommendation->recommended_quantity > 0 ? number_format($recommendation->recommended_quantity, 0) : 'none needed' }}</span></p>
                        @can('reorder.view')
                            <p class="pt-2">
                                <a class="text-sm underline" wire:navigate
                                   href="{{ route('recommendations.index', ['q' => $product->sku]) }}">Open in recommendations</a>
                            </p>
                        @endcan
                    </div>
                @else
                    <p class="text-sm text-zinc-500">No recommendation for this product yet.</p>
                @endif
            </div>
        </div>

        <div>
            <flux:heading size="lg" class="mb-2">Forecast by week</flux:heading>
            <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="w-full text-sm">
                    <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                        <tr>
                            <th class="px-4 py-2 font-medium">Week starting</th>
                            <th class="px-4 py-2 text-right font-medium">Forecast</th>
                            <th class="px-4 py-2 text-right font-medium">Low (80%)</th>
                            <th class="px-4 py-2 text-right font-medium">High (80%)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @foreach ($forecasts as $row)
                            <tr wire:key="f-{{ $row->id }}">
                                <td class="px-4 py-2">{{ $row->period_start->format('d M Y') }}</td>
                                <td class="px-4 py-2 text-right font-medium tabular-nums">{{ number_format((float) $row->forecast_quantity, 1) }}</td>
                                <td class="px-4 py-2 text-right tabular-nums text-zinc-500">{{ number_format((float) $row->lower_bound, 1) }}</td>
                                <td class="px-4 py-2 text-right tabular-nums text-zinc-500">{{ number_format((float) $row->upper_bound, 1) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>