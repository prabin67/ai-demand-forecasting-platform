<?php

namespace App\Livewire\Suppliers;

use App\Models\Supplier;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Form extends Component
{
    use AuthorizesRequests;

    public ?Supplier $supplier = null;

    public string $code = '';

    public string $name = '';

    public string $contact_name = '';

    public string $email = '';

    public string $phone = '';

    public string $address = '';

    public bool $is_active = true;

    public function mount(?Supplier $supplier = null): void
    {
        $this->authorize('suppliers.manage');

        if ($supplier?->exists) {
            $this->supplier = $supplier;

            $this->code = $supplier->code;
            $this->name = $supplier->name;
            $this->contact_name = $supplier->contact_name ?? '';
            $this->email = $supplier->email ?? '';
            $this->phone = $supplier->phone ?? '';
            $this->address = $supplier->address ?? '';
            $this->is_active = $supplier->is_active;
        }
    }

    protected function rules(): array
    {
        return [
            'code' => [
                'required', 'string', 'max:50',
                // Same meaning as the unique index: organization + code, soft-deleted rows included.
                Rule::unique('suppliers', 'code')
                    ->where('organization_id', auth()->user()->organization_id)
                    ->ignore($this->supplier?->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['boolean'],
        ];
    }

    protected function messages(): array
    {
        return ['code.unique' => 'Another supplier in your organization already uses this code.'];
    }

    public function save(): void
    {
        $this->authorize('suppliers.manage');

        $data = $this->validate();

        $supplier = $this->supplier ?? new Supplier;

        $supplier->fill([
            'code' => trim($data['code']),
            'name' => trim($data['name']),
            'contact_name' => $data['contact_name'] ?: null,
            'email' => $data['email'] ?: null,
            'phone' => $data['phone'] ?: null,
            'address' => $data['address'] ?: null,
            'is_active' => $data['is_active'],
        ]);

        $supplier->save();

        session()->flash('status', $this->supplier ? 'Supplier updated.' : 'Supplier created.');

        $this->redirectRoute('suppliers.index', navigate: true);
    }

    public function render(): View
    {
        return view('livewire.suppliers.form');
    }
}
