@props(['message' => null, 'error' => false, 'property' => null, 'seconds' => null])

@if ($message)
    @php
        $wait = ($seconds ?? ($error ? 15 : 7)) * 1000;
    @endphp

    <div
        x-data="{ open: true }"
        x-init="setTimeout(() => { open = false; @if ($property) $wire.set('{{ $property }}', null) @endif }, {{ $wait }})"
        x-show="open"
        x-transition.opacity.duration.300ms
        role="status"
    >
        <flux:callout
            :variant="$error ? 'danger' : 'success'"
            :icon="$error ? 'x-circle' : 'check-circle'"
            heading="{{ $message }}"
        />
    </div>
@endif