<?php

namespace App\Livewire\Categories;

use App\Models\Category;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Form extends Component
{
    use AuthorizesRequests;

    public ?Category $category = null;

    public string $name = '';
    public string $slug = '';

    /**
     * Once the user edits the slug by hand, stop overwriting it.
     */
    public bool $slugLocked = false;

    public function mount(?Category $category = null): void
    {
        $this->authorize('categories.manage');

        if ($category?->exists) {
            $this->category = $category;
            $this->name = $category->name;
            $this->slug = $category->slug;
            $this->slugLocked = true;
        }
    }

    public function updatedName(string $value): void
    {
        if (! $this->slugLocked) {
            $this->slug = str($value)->slug()->toString();
        }
    }

    public function updatedSlug(): void
    {
        $this->slugLocked = true;
    }

    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('categories', 'slug')
                    ->where('organization_id', auth()->user()->organization_id)
                    ->ignore($this->category?->id),
            ],
        ];
    }

    protected function messages(): array
    {
        return [
            'slug.unique' => 'Another category in your organization already uses this slug.',
            'slug.regex' => 'Use lowercase letters, numbers and hyphens only.',
        ];
    }

    public function save(): void
    {
        $this->authorize('categories.manage');

        $validated = $this->validate();

        $category = $this->category ?? new Category();

        $category->fill($validated);
        $category->save();

        session()->flash('status', $this->category ? 'Category updated.' : 'Category created.');

        $this->redirectRoute('categories.index', navigate: true);
    }

    public function render(): View
    {
        return view('livewire.categories.form');
    }
}