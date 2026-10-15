<div class="space-y-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" heading="{{ session('status') }}" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">Warehouses</flux:heading>
            <flux:subheading>Where stock is held. Imports without a warehouse code use the default.</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" :href="route('warehouses.create')" wire:navigate>New warehouse</flux:button>
    </div>

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium">Code</th>
                    <th class="px-4 py-3 font-medium">Name</th>
                    <th class="px-4 py-3 font-medium">City</th>
                    <th class="px-4 py-3 text-right font-medium">Products held</th>
                    <th class="px-4 py-3 font-medium">Status</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($warehouses as $warehouse)
                    <tr wire:key="wh-{{ $warehouse->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                        <td class="px-4 py-3 font-mono text-xs">{{ $warehouse->code }}</td>
                        <td class="px-4 py-3 font-medium">{{ $warehouse->name }}</td>
                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $warehouse->city ?? '—' }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ $warehouse->inventory_balances_count }}</td>
                        <td class="px-4 py-3">
                            @if ($warehouse->is_default)
                                <flux:badge size="sm" color="blue">Default</flux:badge>
                            @endif
                            <flux:badge size="sm" :color="$warehouse->is_active ? 'lime' : 'zinc'">
                                {{ $warehouse->is_active ? 'Active' : 'Inactive' }}
                            </flux:badge>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <flux:button size="sm" variant="ghost" :href="route('warehouses.edit', $warehouse->id)" wire:navigate>Edit</flux:button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-12 text-center text-zinc-500">No warehouses yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>