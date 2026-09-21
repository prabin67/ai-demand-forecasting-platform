<div class="space-y-6" @if ($anyRunning) wire:poll.3s @endif>
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" heading="{{ session('status') }}" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">Imports</flux:heading>
            <flux:subheading>History of uploaded data files.</flux:subheading>
        </div>

        <flux:button variant="primary" icon="arrow-up-tray" :href="route('imports.create')" wire:navigate>
            New import
        </flux:button>
    </div>

    <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                <tr>
                    <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">File</th>
                    <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">Type</th>
                    <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">Status</th>
                    <th class="px-4 py-3 text-right font-medium text-zinc-700 dark:text-zinc-300">Imported</th>
                    <th class="px-4 py-3 text-right font-medium text-zinc-700 dark:text-zinc-300">Skipped</th>
                    <th class="px-4 py-3 text-right font-medium text-zinc-700 dark:text-zinc-300">Failed</th>
                    <th class="px-4 py-3 font-medium text-zinc-700 dark:text-zinc-300">When</th>
                </tr>
            </thead>

            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($runs as $run)
                    <tr wire:key="run-{{ $run->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                        <td class="px-4 py-3">
                            {{-- <a href="{{ route('imports.show', $run) }}" wire:navigate
                               class="font-medium text-zinc-900 hover:underline dark:text-white">
                                {{ $run->original_filename }}
                            </a> --}}
                        </td>
                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $run->type->label() }}</td>
                        <td class="px-4 py-3">
                            <flux:badge size="sm" :color="$run->status->color()">{{ $run->status->label() }}</flux:badge>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ number_format($run->imported_rows) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums text-zinc-500">{{ number_format($run->skipped_rows) }}</td>
                        <td class="px-4 py-3 text-right tabular-nums {{ $run->failed_rows > 0 ? 'text-red-600 dark:text-red-400' : 'text-zinc-500' }}">
                            {{ number_format($run->failed_rows) }}
                        </td>
                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $run->created_at->diffForHumans() }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-12 text-center text-zinc-500 dark:text-zinc-400">
                            No imports yet.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($runs->hasPages())
        <div>{{ $runs->links() }}</div>
    @endif
</div>