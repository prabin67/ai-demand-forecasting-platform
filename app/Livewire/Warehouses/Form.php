<?php

namespace App\Livewire\Warehouses;

use App\Models\Warehouse;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Form extends Component
{
    use AuthorizesRequests;

    public ?Warehouse $warehouse = null;

    public string $code = '';

    public string $name = '';

    public string $city = '';

    public string $address = '';

    public bool $is_default = false;

    public bool $is_active = true;

    public function mount(?Warehouse $warehouse = null): void
    {
        $this->authorize('warehouses.manage');

        if ($warehouse?->exists) {
            $this->warehouse = $warehouse;

            $this->code = $warehouse->code;
            $this->name = $warehouse->name;
            $this->city = $warehouse->city ?? '';
            $this->address = $warehouse->address ?? '';
            $this->is_default = $warehouse->is_default;
            $this->is_active = $warehouse->is_active;
        }
    }

    protected function rules(): array
    {
        return [
            'code' => [
                'required', 'string', 'max:50',
                Rule::unique('warehouses', 'code')
                    ->where('organization_id', auth()->user()->organization_id)
                    ->ignore($this->warehouse?->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'is_default' => ['boolean'],
            'is_active' => ['boolean'],
        ];
    }

    protected function messages(): array
    {
        return ['code.unique' => 'Another warehouse in your organization already uses this code.'];
    }

    public function save(): void
    {
        $this->authorize('warehouses.manage');

        $data = $this->validate();

        $otherDefaultExists = Warehouse::query()
            ->when($this->warehouse, fn ($q) => $q->where('id', '!=', $this->warehouse->id))
            ->where('is_default', true)
            ->exists();

        $isDefault = $data['is_default'];

        if (! $isDefault && ! $otherDefaultExists) {
            // An organization always has a default. Only a warehouse that already is one
            // is refused, so the user is told instead of it being quietly kept.
            if ($this->warehouse?->is_default) {
                $this->addError('is_default', 'Make another warehouse the default instead of removing this one.');

                return;
            }

            $isDefault = true;
        }

        if ($isDefault && ! $data['is_active']) {
            $this->addError('is_active', 'The default warehouse cannot be deactivated. Make another warehouse the default first.');

            return;
        }

        DB::transaction(function () use ($data, $isDefault) {
            $warehouse = $this->warehouse ?? new Warehouse;

            $warehouse->fill([
                'code' => trim($data['code']),
                'name' => trim($data['name']),
                'city' => $data['city'] ?: null,
                'address' => $data['address'] ?: null,
                'is_default' => $isDefault,
                'is_active' => $data['is_active'],
            ]);

            $warehouse->save();

            if ($isDefault) {
                Warehouse::query()
                    ->where('id', '!=', $warehouse->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }
        });

        session()->flash('status', $this->warehouse ? 'Warehouse updated.' : 'Warehouse created.');

        $this->redirectRoute('warehouses.index', navigate: true);
    }

    public function render(): View
    {
        return view('livewire.warehouses.form');
    }
}
