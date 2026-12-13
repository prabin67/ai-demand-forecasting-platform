<?php

use App\Livewire\Dashboard;
use App\Livewire\Forecasts\ProductForecast;
use App\Livewire\Imports\Create;
use App\Livewire\Imports\Show;
use App\Livewire\Products\Form;
use App\Livewire\Products\Index;
use App\Livewire\Recommendations\WhatIf;
use App\Livewire\Suppliers\Products;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', Dashboard::class)->name('dashboard');
    Route::get('products', Index::class)->name('products.index');
    Route::get('products/create', Form::class)->name('products.create');
    Route::get('products/{product}/edit', Form::class)->name('products.edit');

    Route::get('categories', App\Livewire\Categories\Index::class)->name('categories.index');
    Route::get('categories/create', App\Livewire\Categories\Form::class)->name('categories.create');
    Route::get('categories/{category}/edit', App\Livewire\Categories\Form::class)->name('categories.edit');

    Route::get('imports', App\Livewire\Imports\Index::class)->name('imports.index');
    Route::get('imports/create', Create::class)->name('imports.create');
    Route::get('imports/{importRun}', Show::class)->name('imports.show');

    Route::get('recommendations', App\Livewire\Recommendations\Index::class)->name('recommendations.index');
    Route::get('recommendations/{recommendation}/what-if', WhatIf::class)->name('recommendations.what-if');

    Route::get('forecasts', App\Livewire\Forecasts\Index::class)->name('forecasts.index');
    Route::get('forecasts/products/{product}', ProductForecast::class)->name('forecasts.product');

    Route::get('purchase-orders', App\Livewire\Purchasing\Index::class)->name('purchase-orders.index');
    Route::get('purchase-orders/{purchaseOrder}', App\Livewire\Purchasing\Show::class)->name('purchase-orders.show');

    Route::get('suppliers', App\Livewire\Suppliers\Index::class)->name('suppliers.index');
    Route::get('suppliers/create', App\Livewire\Suppliers\Form::class)->name('suppliers.create');
    Route::get('suppliers/{supplier}/edit', App\Livewire\Suppliers\Form::class)->name('suppliers.edit');
    Route::get('suppliers/{supplier}/products', Products::class)->name('suppliers.products');

    Route::get('warehouses', App\Livewire\Warehouses\Index::class)->name('warehouses.index');
    Route::get('warehouses/create', App\Livewire\Warehouses\Form::class)->name('warehouses.create');
    Route::get('warehouses/{warehouse}/edit', App\Livewire\Warehouses\Form::class)->name('warehouses.edit');

    Route::get('audit', App\Livewire\Audit\Index::class)->name('audit.index');
    Route::get('stock', App\Livewire\Stock\Index::class)->name('stock.index');
    Route::get('users', App\Livewire\Users\Index::class)->name('users.index');
    Route::get('roles', App\Livewire\Roles\Index::class)->name('roles.index');

});

require __DIR__.'/settings.php';
