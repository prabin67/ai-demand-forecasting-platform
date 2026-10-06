<div class="space-y-6" @unless ($run->status->isFinished()) wire:poll.3s @endunless>
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ $run->original_filename }}</flux:heading>
            <flux:subheading>
                {{ $run->type->label() }} · uploaded {{ $run->created_at->diffForHumans() }}
                @if ($run->user) by {{ $run->user->name }} @endif
            </flux:subheading>
        </div>

        <flux:button variant="ghost" :href="route('imports.index')" wire:navigate>Back to imports</flux:button>
    </div>

    <div class="grid grid-cols-2 gap-4 sm:grid-cols-5">
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Status</p>
            <div class="mt-1"><flux:badge :color="$run->status->color()">{{ $run->status->label() }}</flux:badge></div>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Total rows</p>
            <p class="mt-1 text-xl font-semibold tabular-nums">{{ number_format($run->total_rows) }}</p>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Imported</p>
            <p class="mt-1 text-xl font-semibold tabular-nums text-lime-600">{{ number_format($run->imported_rows) }}</p>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Skipped (duplicates)</p>
            <p class="mt-1 text-xl font-semibold tabular-nums">{{ number_format($run->skipped_rows) }}</p>
        </div>
        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <p class="text-xs text-zinc-500">Failed</p>
            <p class="mt-1 text-xl font-semibold tabular-nums {{ $run->failed_rows > 0 ? 'text-red-600' : '' }}">
                {{ number_format($run->failed_rows) }}
            </p>
        </div>
    </div>

    @if ($run->error_message)
        <flux:callout variant="danger" icon="x-circle" heading="Import failed">
            {{ $run->error_message }}
        </flux:callout>
    @endif

    @if ($run->duration() !== null)
        <flux:text size="sm">Completed in {{ $run->duration() }} {{ Str::plural('second', $run->duration()) }}.</flux:text>
    @endif

    <div>
        <flux:heading size="lg" class="mb-3">Row errors</flux:heading>

        <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left dark:bg-zinc-800">
                    <tr>
                        <th class="px-4 py-3 font-medium">Row</th>
                        <th class="px-4 py-3 font-medium">Column</th>
                        <th class="px-4 py-3 font-medium">Problem</th>
                        <th class="px-4 py-3 font-medium">Row data</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($errors as $error)
                        <tr wire:key="error-{{ $error->id }}">
                            <td class="px-4 py-3 tabular-nums">{{ $error->row_number }}</td>
                            <td class="px-4 py-3 font-mono text-xs">{{ $error->column ?? '—' }}</td>
                            <td class="px-4 py-3 text-red-600 dark:text-red-400">{{ $error->message }}</td>
                            <td class="px-4 py-3 font-mono text-xs text-zinc-500">
                                {{ collect($error->row_data)->map(fn ($v, $k) => "$k=$v")->implode(', ') }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-4 py-10 text-center text-zinc-500">
                                {{ $run->status->isFinished() ? 'No row errors.' : 'Import in progress…' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($errors->hasPages())
            <div class="mt-4">{{ $errors->links() }}</div>
        @endif
    </div>
</div>