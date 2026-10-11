@php
    $barColors = [
        'critical' => 'bg-red-500',
        'reorder' => 'bg-amber-500',
        'watch' => 'bg-yellow-400',
        'healthy' => 'bg-lime-500',
    ];
    $total = array_sum($counts);
@endphp

<div class="space-y-6">
    <div>
        <flux:heading size="xl">Dashboard</flux:heading>
        @if ($run)
            <flux:subheading>
                Based on forecast run #{{ $run->id }}, completed {{ $run->completed_at?->diffForHumans() }}.
            </flux:subheading>
        @endif
    </div>

    @if (! $run)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="No forecast yet">
            Import your sales history, then run a forecast to see stock risks and recommendations here.
            @can('forecasts.view')
                <a href="{{ route('forecasts.index') }}" wire:navigate class="underline">Go to forecasts</a>
            @endcan
        </flux:callout>
    @endif

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Active products</p>
            <p class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($activeProducts) }}</p>
        </div>

        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Forecast error (WAPE)</p>
            <p class="mt-1 text-2xl font-semibold tabular-nums">
                {{ $run && isset($run->metrics['overall_wape']) ? round($run->metrics['overall_wape'] * 100, 1).'%' : '—' }}
            </p>
        </div>

        @if ($canSeeRecommendations)
            <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <p class="text-xs text-zinc-500">Need action now</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums text-red-600">
                    {{ ($counts['critical'] ?? 0) + ($counts['reorder'] ?? 0) }}
                </p>
                <p class="text-xs text-zinc-500">critical or at the reorder point</p>
            </div>

            <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <p class="text-xs text-zinc-500">Orders awaiting approval</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ $pendingCount }}</p>
                <p class="text-xs text-zinc-500">about {{ number_format($pendingValue, 0) }} at product unit cost</p>
            </div>
        @endif
    </div>

    @if ($canSeeRecommendations && $run)
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-3">Stock risk</flux:heading>

            @if ($total > 0)
                <div class="flex h-4 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                    @foreach (App\Enums\StockRisk::cases() as $level)
                        @if (($counts[$level->value] ?? 0) > 0)
                            <div class="{{ $barColors[$level->value] }}" style="width: {{ ($counts[$level->value] / $total) * 100 }}%"
                                 title="{{ $level->label() }}: {{ $counts[$level->value] }}"></div>
                        @endif
                    @endforeach
                </div>

                <div class="mt-3 flex flex-wrap gap-x-6 gap-y-1 text-sm">
                    @foreach (App\Enums\StockRisk::cases() as $level)
                        <a href="{{ route('recommendations.index', ['risk' => $level->value]) }}" wire:navigate
                           class="flex items-center gap-2 hover:underline">
                            <span class="inline-block h-3 w-3 rounded-full {{ $barColors[$level->value] }}"></span>
                            {{ $level->label() }}: <span class="font-medium tabular-nums">{{ $counts[$level->value] ?? 0 }}</span>
                        </a>
                    @endforeach
                </div>
            @else
                <p class="text-sm text-zinc-500">No recommendations in this run.</p>
            @endif
        </div>

        <div>
            <div class="mb-2 flex items-center justify-between">
                <flux:heading size="lg">Most urgent orders</flux:heading>
                <a href="{{ route('recommendations.index') }}" wire:navigate class="text-sm underline">See all</a>
            </div>

            <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="w-full text-sm">
                    <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                        <tr>
                            <th class="px-4 py-2 font-medium">Product</th>
                            <th class="px-4 py-2 font-medium">Risk</th>
                            <th class="px-4 py-2 text-right font-medium">Cover (days)</th>
                            <th class="px-4 py-2 text-right font-medium">Order qty</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @forelse ($urgent as $rec)
                            <tr wire:key="urgent-{{ $rec->id }}">
                                <td class="px-4 py-2">
                                    <p class="font-medium">{{ $rec->product->name }}</p>
                                    <p class="font-mono text-xs text-zinc-500">{{ $rec->product->sku }}</p>
                                </td>
                                <td class="px-4 py-2">
                                    <flux:badge size="sm" :color="$rec->risk_level->color()">{{ $rec->risk_level->label() }}</flux:badge>
                                </td>
                                <td class="px-4 py-2 text-right tabular-nums">
                                    {{ $rec->days_of_cover === null ? '—' : number_format($rec->days_of_cover, 0) }}
                                </td>
                                <td class="px-4 py-2 text-right font-semibold tabular-nums">{{ number_format($rec->recommended_quantity, 0) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="px-4 py-8 text-center text-zinc-500">Nothing is waiting for approval.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($run && ! empty($run->metrics['model_wins']))
        @can('forecasts.view')
            <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading size="lg" class="mb-2">Methods chosen</flux:heading>
                <div class="flex flex-wrap gap-x-6 gap-y-1 text-sm">
                    @foreach ($run->metrics['model_wins'] as $method => $count)
                        <span>{{ ucfirst(str_replace('_', ' ', $method)) }}: <span class="font-medium tabular-nums">{{ $count }}</span></span>
                    @endforeach
                </div>
            </div>
        @endcan
    @endif
</div>