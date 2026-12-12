@props(['label', 'hint' => null, 'tone' => null])

<div {{ $attributes->class('rounded-lg border border-zinc-200 p-4 dark:border-zinc-700') }}>
    <p class="text-xs text-zinc-500">{{ $label }}</p>
    <p @class(['mt-1 text-2xl font-semibold tabular-nums', 'text-red-600 dark:text-red-400' => $tone === 'danger'])>{{ $slot }}</p>
    @if ($hint)
        <p class="text-xs text-zinc-500">{{ $hint }}</p>
    @endif
</div>