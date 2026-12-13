<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

                    <flux:sidebar.nav>
                <flux:sidebar.group :heading="__('Overview')" class="grid">
                    <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        {{ __('Dashboard') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                @canany(['forecasts.view', 'reorder.view', 'purchasing.view'])
                    <flux:sidebar.group :heading="__('Planning')" class="grid">
                        @can('forecasts.view')
                            <flux:sidebar.item icon="chart-bar" :href="route('forecasts.index')" :current="request()->routeIs('forecasts.*')" wire:navigate>
                                {{ __('Forecasts') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('reorder.view')
                            <flux:sidebar.item icon="shopping-cart" :href="route('recommendations.index')" :current="request()->routeIs('recommendations.*')" wire:navigate>
                                {{ __('Reorder') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('purchasing.view')
                            <flux:sidebar.item icon="truck" :href="route('purchase-orders.index')" :current="request()->routeIs('purchase-orders.*')" wire:navigate>
                                {{ __('Purchase orders') }}
                            </flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endcanany

               @canany(['products.view', 'inventory.view', 'categories.manage', 'suppliers.view', 'warehouses.manage'])
                    <flux:sidebar.group :heading="__('Catalogue')" class="grid">
                        @can('products.view')
                            <flux:sidebar.item icon="cube" :href="route('products.index')" :current="request()->routeIs('products.*')" wire:navigate>
                                {{ __('Products') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('inventory.view')
                            <flux:sidebar.item icon="archive-box" :href="route('stock.index')" :current="request()->routeIs('stock.*')" wire:navigate>
                                {{ __('Stock levels') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('categories.manage')
                            <flux:sidebar.item icon="tag" :href="route('categories.index')" :current="request()->routeIs('categories.*')" wire:navigate>
                                {{ __('Categories') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('suppliers.view')
                            <flux:sidebar.item icon="building-storefront" :href="route('suppliers.index')" :current="request()->routeIs('suppliers.*')" wire:navigate>
                                {{ __('Suppliers') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('warehouses.manage')
                            <flux:sidebar.item icon="building-office" :href="route('warehouses.index')" :current="request()->routeIs('warehouses.*')" wire:navigate>
                                {{ __('Warehouses') }}
                            </flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endcanany

                               @canany(['data.import', 'users.manage', 'roles.manage', 'audit.view'])
                    <flux:sidebar.group :heading="__('Data and admin')" class="grid">
                        @can('data.import')
                            <flux:sidebar.item icon="arrow-up-tray" :href="route('imports.index')" :current="request()->routeIs('imports.*')" wire:navigate>
                                {{ __('Imports') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('users.manage')
                            <flux:sidebar.item icon="users" :href="route('users.index')" :current="request()->routeIs('users.*')" wire:navigate>
                                {{ __('Users') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('roles.manage')
                            <flux:sidebar.item icon="shield-check" :href="route('roles.index')" :current="request()->routeIs('roles.*')" wire:navigate>
                                {{ __('Roles') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('audit.view')
                            <flux:sidebar.item icon="clipboard-document-list" :href="route('audit.index')" :current="request()->routeIs('audit.*')" wire:navigate>
                                {{ __('Audit log') }}
                            </flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endcanany
            </flux:sidebar.nav>

            <flux:spacer />

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
