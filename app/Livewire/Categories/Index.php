<?php

namespace App\Livewire\Categories;

use App\Models\Category;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
class Index extends Component
{
    use AuthorizesRequests;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function mount(): void
    {
        $this->authorize('categories.manage');
    }

        public function delete(int $categoryId): void
    {
        $this->authorize('categories.manage');

        $category = Category::findOrFail($categoryId);

        $productCount = $category->products()->count();

        $category->delete();

        session()->flash('status', $productCount > 0
            ? "Category deleted. {$productCount} ".str('product')->plural($productCount)." now have no category."
            : 'Category deleted.');
    }

    public function render(): View
    {
        $categories = Category::query()
            ->withCount('products')
            ->when($this->search !== '', function ($query) {
                $term = '%'.$this->search.'%';

                $query->where(function ($q) use ($term) {
                    $q->where('name', 'ilike', $term)
                        ->orWhere('slug', 'ilike', $term);
                });
            })
            ->orderBy('name')
            ->get();

        return view('livewire.categories.index', [
            'categories' => $categories,
        ]);
    }
}