<div class="space-y-6" @if ($busy) wire:poll.3s @endif>
    <x-notice :message="$notice" property="notice" />

    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">Forecasts</flux:heading>
            <flux:subheading>Weekly demand forecasts, with the method chosen for each product.</flux:subheading>
        </div>

        @can('forecasts.run')
            <flux:button
                variant="primary"
                icon="play"
                wire:click="runForecast"
                wire:loading.attr="disabled"
                wire:target="runForecast"
                :disabled="$busy"
            >
                {{ $busy ? 'Running…' : 'Run forecast' }}
            </flux:button>
        @endcan
    </div>
    @if ($busy)
        <flux:callout icon="arrow-path" heading="A forecast is running">
            It forecasts every product and then plans reorders. This page updates by itself, and you can leave it.
            If it stays on Pending for more than a few minutes, check that the queue worker is running.
        </flux:callout>
    @endif

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium">Run</th>
                    <th class="px-4 py-3 font-medium">Status</th>
                    <th class="px-4 py-3 text-right font-medium">Forecasted</th>
                    <th class="px-4 py-3 text-right font-medium">Skipped</th>
                    <th class="px-4 py-3 text-right font-medium">WAPE</th>
                    <th class="px-4 py-3 font-medium">Started</th>
                    <th class="px-4 py-3 font-medium">By</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($runs as $run)
                    <tr wire:key="run-{{ $run->id }}">
                        <td class="px-4 py-3 font-medium">#{{ $run->id }}</td>
                        <td class="px-4 py-3">
                            <flux:badge size="sm" :color="$run->status->color()">{{ $run->status->label() }}</flux:badge>
                            @if ($run->error_message)
                                <p class="mt-1 max-w-xs truncate text-xs text-red-600" title="{{ $run->error_message }}">
                                    {{ $run->error_message }}
                                </p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ $run->products_forecasted }}</td>
                        <td class="px-4 py-3 text-right tabular-nums text-zinc-500">{{ $run->products_skipped }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">
                            {{ isset($run->metrics['overall_wape']) ? round($run->metrics['overall_wape'] * 100, 1).'%' : '—' }}
                        </td>
                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">
                            {{ $run->started_at?->diffForHumans() ?? $run->created_at->diffForHumans() }}
                        </td>
                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $run->user?->name ?? '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-10 text-center text-zinc-500">No forecasts yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($latest && $items)
        <div class="space-y-3">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <flux:heading size="lg">Accuracy by product, run #{{ $latest->id }}</flux:heading>
                    <flux:text size="sm">
                        Least accurate first. The method was chosen on earlier weeks, then scored on the latest
                        {{ $latest->holdout_periods }} weeks, which played no part in choosing it.
                    </flux:text>
                </div>

                <flux:input
                    wire:model.live.debounce.300ms="search"
                    placeholder="Search by name or SKU"
                    icon="magnifying-glass"
                    class="sm:max-w-xs"
                />
            </div>

            <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="w-full text-sm">
                    <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                        <tr>
                            <th class="px-4 py-3 font-medium">Product</th>
                            <th class="px-4 py-3 font-medium">Method</th>
                            <th class="px-4 py-3 text-right font-medium">History (weeks)</th>
                            <th class="px-4 py-3 text-right font-medium">WAPE</th>
                            <th class="px-4 py-3 text-right font-medium">Bias</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @forelse ($items as $item)
                            <tr wire:key="item-{{ $item->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                                <td class="px-4 py-3">
                                    <p class="font-medium">{{ $item->product->name }}</p>
                                    <p class="font-mono text-xs text-zinc-500">{{ $item->product->sku }}</p>
                                </td>
                                <td class="px-4 py-3">{{ ucfirst(str_replace('_', ' ', $item->selected_model)) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ $item->history_periods }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">
                                    {{ $item->wape === null ? '—' : round((float) $item->wape * 100, 1).'%' }}
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ number_format((float) $item->bias, 1) }}</td>
                                <td class="px-4 py-3 text-right">
                                    <flux:button size="sm" variant="ghost" :href="route('forecasts.product', $item->product_id)" wire:navigate>
                                        View
                                    </flux:button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-10 text-center text-zinc-500">No products match that search.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($items->hasPages())
                <div>{{ $items->links() }}</div>
            @endif
        </div>
    @endif
</div>