<?php

use App\Livewire\Forecasts\ProductForecast;
use App\Livewire\Purchasing\Show;
use App\Livewire\Recommendations\WhatIf;
use App\Livewire\Roles\Index as RolesIndex;
use App\Livewire\Stock\Index as StockIndex;
use App\Livewire\Suppliers\Products as SupplierProducts;
use App\Livewire\Users\Index as UsersIndex;
use Livewire\Attributes\Locked;

test('ids the server sets cannot be changed from the browser', function (string $class, string $property) {
    $attributes = (new ReflectionProperty($class, $property))->getAttributes(Locked::class);

    expect($attributes)->not->toBeEmpty();
})->with([
    'product forecast' => [ProductForecast::class, 'productId'],
    'purchase order' => [Show::class, 'purchaseOrderId'],
    'what if' => [WhatIf::class, 'recommendationId'],
    'supplier page supplier' => [SupplierProducts::class, 'supplierId'],
    'supplier page editing link' => [SupplierProducts::class, 'editingId'],
    'roles editing' => [RolesIndex::class, 'editingId'],
    'users editing' => [UsersIndex::class, 'editingId'],
    'stock movements' => [StockIndex::class, 'movementsFor'],
]);
