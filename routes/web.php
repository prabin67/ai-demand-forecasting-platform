<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');
    Route::get('products', App\Livewire\Products\Index::class)->name('products.index');
    Route::get('products/create', App\Livewire\Products\Form::class)->name('products.create');
    Route::get('products/{product}/edit', App\Livewire\Products\Form::class)->name('products.edit');

    Route::get('categories', App\Livewire\Categories\Index::class)->name('categories.index');
Route::get('categories/create', App\Livewire\Categories\Form::class)->name('categories.create');
Route::get('categories/{category}/edit', App\Livewire\Categories\Form::class)->name('categories.edit');
});

require __DIR__ . '/settings.php';
