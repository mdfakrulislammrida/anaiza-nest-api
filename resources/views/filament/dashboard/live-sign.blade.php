{{-- One root element, always: Livewire needs it. --}}
@php
    $now = $live['figures'] ?? null;
    $source = $live['source'] ?? null;
@endphp
<span class="wpd-live" wire:init="refresh" wire:poll.30s="refresh" title="People on the site in the last 30 minutes (Google Analytics)">
    @if ($now === null)
        <i @class(['is-off' => ($source->problem ?? null) !== null])></i>{{ ($source->problem ?? null) !== null ? 'Live count not available' : 'Live · …' }}
    @else
        <i @class(['is-off' => $source->stale])></i>Live · {{ number_format($now['people']) }} in 30 min
    @endif
</span>
