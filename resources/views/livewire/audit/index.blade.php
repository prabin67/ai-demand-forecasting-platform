<div class="space-y-6">
    <div>
        <flux:heading size="xl">Audit log</flux:heading>
        <flux:subheading>Who did what, and when. Entries cannot be edited or deleted.</flux:subheading>
    </div>

    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
        <flux:input wire:model.live.debounce.300ms="search" placeholder="Search descriptions"
                    icon="magnifying-glass" class="sm:max-w-xs" />

        <flux:select wire:model.live="area" class="sm:max-w-48">
            <flux:select.option value="">All areas</flux:select.option>
            @foreach ($areas as $value => $label)
                <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium">When</th>
                    <th class="px-4 py-3 font-medium">Who</th>
                    <th class="px-4 py-3 font-medium">What</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>

            @forelse ($logs as $log)
                <tbody wire:key="log-{{ $log->id }}" x-data="{ open: false }" class="border-t border-zinc-200 dark:border-zinc-700">
                    <tr class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                        <td class="whitespace-nowrap px-4 py-3 text-zinc-600 dark:text-zinc-400">
                            {{ $log->created_at->format('d M Y H:i') }}
                        </td>
                        <td class="px-4 py-3">{{ $log->user?->name ?? 'System' }}</td>
                        <td class="px-4 py-3">
                            <p>{{ $log->description }}</p>
                            <p class="font-mono text-xs text-zinc-500">{{ $log->event }}</p>
                        </td>
                        <td class="px-4 py-3 text-right">
                            @if ($log->properties)
                                <flux:button size="sm" variant="ghost" x-on:click="open = ! open">
                                    <span x-text="open ? 'Hide' : 'Details'"></span>
                                </flux:button>
                            @endif
                        </td>
                    </tr>

                    @if ($log->properties)
                        <tr x-show="open" x-cloak class="bg-zinc-50 dark:bg-zinc-800/40">
                            <td colspan="4" class="px-4 py-3 text-xs">
                                @if (! empty($log->properties['changes']))
                                    @foreach ($log->properties['changes'] as $field => [$old, $new])
                                        <p>
                                            <span class="font-mono">{{ $field }}</span>:
                                            {{ $old === null ? 'not set' : $old }} → <span class="font-semibold">{{ $new === null ? 'not set' : $new }}</span>
                                        </p>
                                    @endforeach
                                @else
                                    <dl class="grid gap-x-6 gap-y-1 sm:grid-cols-[max-content_1fr]">
                                        @foreach ($log->properties as $key => $value)
                                            <dt class="text-zinc-500">{{ str($key)->replace('_', ' ')->ucfirst() }}</dt>
                                            <dd>
                                                @if (is_array($value))
                                                    {{ json_encode($value) }}
                                                @elseif ($value === null || $value === '')
                                                    not set
                                                @elseif (is_bool($value))
                                                    {{ $value ? 'yes' : 'no' }}
                                                @elseif (is_string($value) && preg_match('/^-?\d+\.\d+$/', $value))
                                                    {{ App\Support\Quantity::format($value) }}
                                                @else
                                                    {{ $value }}
                                                @endif
                                            </dd>
                                        @endforeach
                                    </dl>
                                @endif
                            </td>
                        </tr>
                    @endif
                </tbody>
            @empty
                <tbody>
                    <tr>
                        <td colspan="4" class="px-4 py-12 text-center text-zinc-500">No entries match.</td>
                    </tr>
                </tbody>
            @endforelse
        </table>
    </div>

    @if ($logs->hasPages())
        <div>{{ $logs->links() }}</div>
    @endif
</div>