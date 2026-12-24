<div class="mx-auto max-w-2xl space-y-6">
    <div>
        <flux:heading size="xl">{{ $product ? 'Edit product' : 'New product' }}</flux:heading>
        <flux:subheading>
            {{ $product ? 'Update the details of this product.' : 'Add a product to your catalogue.' }}
        </flux:subheading>
    </div>

    <form wire:submit="save" class="space-y-6">
        <flux:input
            wire:model="sku"
            label="SKU"
            placeholder="SKU-0001"
            description="Unique within your organization."
            required
        />

        <flux:input wire:model="name" label="Name" required />

        <flux:textarea wire:model="description" label="Description" rows="3" />

        <flux:select wire:model="category_id" label="Category" placeholder="No category">
            <flux:select.option value="">No category</flux:select.option>
            @foreach ($categories as $category)
                <flux:select.option value="{{ $category->id }}">{{ $category->name }}</flux:select.option>
            @endforeach
        </flux:select>

        <div class="grid gap-6 sm:grid-cols-2">
            <flux:select wire:model="unit_of_measure" label="Unit of measure" required>
                @foreach (['unit', 'kg', 'litre', 'box', 'metre', 'pack'] as $unit)
                    <flux:select.option value="{{ $unit }}">{{ $unit }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:input
                wire:model="unit_cost"
                label="Unit cost"
                type="number"
                step="0.01"
                min="0"
                placeholder="0.00"
            />
        </div>

        <div class="space-y-4 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
            <div>
                <flux:heading size="lg">Planning</flux:heading>
                <flux:text size="sm">
                    Leave blank to use your organization's defaults: {{ $defaultServiceLevel }}% service level,
                    {{ $defaultCoverWeeks }} weeks of cover and {{ $defaultHoldingRate }}% yearly holding cost.
                    Changes apply the next time a forecast is run.
                </flux:text>
            </div>

            <div class="grid gap-6 sm:grid-cols-2">
                <flux:input
                    wire:model="service_level"
                    label="Service level override (%)"
                    type="number"
                    step="0.1"
                    min="50"
                    max="99.9"
                    placeholder="{{ $defaultServiceLevel }}"
                    description="Chance of not running out while an order is on its way. Higher means more safety stock."
                />

                <flux:input
                    wire:model="cover_weeks"
                    label="Weeks of cover override"
                    type="number"
                    step="1"
                    min="0"
                    max="52"
                    placeholder="{{ $defaultCoverWeeks }}"
                    description="How many weeks of demand to buy beyond the reorder point. Used when no cost per order is set."
                />

                <flux:input
                    wire:model="holding_rate"
                    label="Holding cost override (% a year)"
                    type="number"
                    step="0.5"
                    min="0.1"
                    max="100"
                    placeholder="{{ $defaultHoldingRate }}"
                    description="What it costs to keep a unit in stock for a year, as a share of its unit cost. Used to size orders by cost."
                />
            </div>
        </div>

        <flux:switch wire:model="is_active" label="Active" description="Inactive products are excluded from forecasting." />

        <div class="flex items-center gap-3">
            <flux:button type="submit" variant="primary">
                {{ $product ? 'Save changes' : 'Create product' }}
            </flux:button>

            <flux:button variant="ghost" :href="route('products.index')" wire:navigate>Cancel</flux:button>
        </div>
    </form>
</div>