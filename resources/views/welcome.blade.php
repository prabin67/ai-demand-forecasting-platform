<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white text-zinc-900 antialiased dark:bg-zinc-900 dark:text-zinc-100">
        <header class="mx-auto flex max-w-6xl items-center justify-between px-6 py-5">
            <div class="flex items-center gap-2">
                <span class="flex size-8 items-center justify-center rounded-md bg-zinc-900 dark:bg-white">
                    <x-app-logo-icon class="size-5 fill-current text-white dark:text-zinc-900" />
                </span>
                <span class="text-lg font-semibold">{{ config('app.name') }}</span>
            </div>

            @auth
                <flux:button variant="primary" :href="route('dashboard')">Open dashboard</flux:button>
            @else
                <flux:button variant="primary" :href="route('login')">Log in</flux:button>
            @endauth
        </header>

        <main class="mx-auto max-w-6xl px-6">
            <section class="py-16 sm:py-24">
                <h1 class="max-w-3xl text-4xl font-semibold tracking-tight sm:text-5xl">
                    Know what to order, how much, and when.
                </h1>
                <p class="mt-5 max-w-2xl text-lg text-zinc-600 dark:text-zinc-400">
                    {{ config('app.name') }} turns your sales history into demand forecasts, and the forecasts into
                    reorder decisions that account for supplier lead times and the risk of running out.
                </p>

                <div class="mt-8 flex flex-wrap gap-3">
                    @auth
                        <flux:button variant="primary" :href="route('dashboard')">Open dashboard</flux:button>
                    @else
                        <flux:button variant="primary" :href="route('login')">Log in</flux:button>
                    @endauth
                </div>
            </section>

            <section class="grid gap-4 pb-16 sm:grid-cols-3">
                <div class="rounded-lg border border-zinc-200 p-5 dark:border-zinc-700">
                    <h2 class="font-semibold">Forecasts you can check</h2>
                    <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                        Several methods compete for each product. The winner is judged on recent weeks it never saw,
                        so the accuracy shown is honest.
                    </p>
                </div>

                <div class="rounded-lg border border-zinc-200 p-5 dark:border-zinc-700">
                    <h2 class="font-semibold">Reorder decisions with the working shown</h2>
                    <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                        Safety stock, reorder points and stockout risk come from fixed formulas, not from an AI model.
                        Change an assumption and see the plan respond.
                    </p>
                </div>

                <div class="rounded-lg border border-zinc-200 p-5 dark:border-zinc-700">
                    <h2 class="font-semibold">From approval to stock on the shelf</h2>
                    <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                        Approved recommendations become purchase orders, receiving updates stock, and every
                        decision is recorded in an audit log.
                    </p>
                </div>
            </section>
        </main>

        <footer class="mx-auto max-w-6xl border-t border-zinc-200 px-6 py-6 text-sm text-zinc-500 dark:border-zinc-700">
            AI-powered demand forecasting, inventory optimisation and supply chain decision support.
        </footer>

        @fluxScripts
    </body>
</html>