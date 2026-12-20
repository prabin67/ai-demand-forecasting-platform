<div class="mx-auto max-w-2xl space-y-6">
    <div>
        <flux:heading size="xl">Import data</flux:heading>
        <flux:subheading>Upload a CSV file to load historical data.</flux:subheading>
    </div>

    @if ($productCount === 0)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="No products yet">
            Sales rows are matched to products by SKU. Add your products before importing sales history,
            or every row will be rejected.
        </flux:callout>
    @endif

    @if ($warehouseCount === 0)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="No warehouses yet">
            Rows without a warehouse code need a default warehouse to fall back on.
        </flux:callout>
    @endif

    <form wire:submit="save" class="space-y-6">
        <flux:select wire:model.live="type" label="What are you importing?">
            @foreach ($typeOptions as $option)
                <flux:select.option value="{{ $option['value'] }}">
                    {{ $option['label'] }}
                </flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model="dateFormat" label="How are dates written in your file?">
            @foreach ($dateFormats as $option)
                <flux:select.option value="{{ $option->value }}">
                    {{ $option->label() }}
                </flux:select.option>
            @endforeach
        </flux:select>

        <div class="rounded-lg border border-zinc-200 p-4 text-sm dark:border-zinc-700">
            <p class="font-medium text-zinc-900 dark:text-white">Expected columns</p>
            <p class="mt-1 text-zinc-600 dark:text-zinc-400">
                Required: <span class="font-mono">{{ implode(', ', $importType->requiredColumns()) }}</span>
            </p>
            <p class="mt-1 text-zinc-600 dark:text-zinc-400">
                Optional: <span class="font-mono">{{ implode(', ', $importType->optionalColumns()) }}</span>
            </p>
            <p class="mt-2 text-xs text-zinc-500">
                Choose the date format above. A date that does not match it is rejected, never guessed.
                Include a <span class="font-mono">reference</span> column so repeated uploads can be detected.
                The same reference for the same product, warehouse and day counts as one line.
                A negative quantity is recorded as a customer return.
            </p>
        </div>

        <flux:input type="file" wire:model="file" label="CSV file" accept=".csv,text/csv" />

        <div wire:loading wire:target="file">
            <flux:text size="sm">Reading file…</flux:text>
        </div>

        @if ($detectedHeaders !== null)
            <div class="rounded-lg border border-zinc-200 p-4 text-sm dark:border-zinc-700">
                <p class="font-medium text-zinc-900 dark:text-white">Columns found</p>
                <p class="mt-1 font-mono text-xs text-zinc-600 dark:text-zinc-400">
                    {{ implode(', ', $detectedHeaders) }}
                </p>

                @if ($missingColumns !== [])
                    <flux:callout variant="danger" class="mt-3" heading="Missing required columns">
                        {{ implode(', ', $missingColumns) }}
                    </flux:callout>
                @else
                    <flux:callout variant="success" class="mt-3" heading="All required columns present" />
                @endif
            </div>
        @endif

        <div class="flex items-center gap-3">
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
                Start import
            </flux:button>

            <flux:button variant="ghost" :href="route('imports.index')" wire:navigate>Cancel</flux:button>
        </div>
    </form>
</div>