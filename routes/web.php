<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');
    Route::get('products', App\Livewire\Products\Index::class)->name('products.index');
    Route::get('products/create', App\Livewire\Products\Form::class)->name('products.create');
    Route::get('products/{product}/edit', App\Livewire\Products\Form::class)->name('products.edit');
});

require __DIR__ . '/settings.php';
