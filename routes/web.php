<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');
    Route::get('products', App\Livewire\Products\Index::class)->name('products.index');
});

require __DIR__ . '/settings.php';
