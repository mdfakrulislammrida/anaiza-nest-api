{{-- One root element, always: Livewire needs it. --}}
@php
    $show = \App\Support\Dashboard\Show::class;
    $now = $live['figures'] ?? null;
    $source = $live['source'] ?? null;
@endphp
<div class="wpd-two" wire:init="refresh" wire:poll.30s="refresh">
    <section class="wpd-panel">
        <div class="wpd-top"><span class="wpd-title">Live now</span>@if ($source)@include('filament.dashboard.source')@endif</div>
        @if ($now === null)
            <p class="wpd-muted">{{ ($source->problem ?? null) === null ? 'Asking Google Analytics…' : $source->problem.'. It is tried again by itself.' }}</p>
        @else
            <div class="wpd-big"><b>{{ number_format($now['people']) }}</b><span>{{ $now['people'] === 1 ? 'person' : 'people' }} on the site in the last 30 minutes · {{ $show::plural($now['views'], 'page view') }}</span></div>
            @if ($now['minutes'] !== null)
                <div class="wpd-minutes" aria-hidden="true">@foreach ($now['minutes'] as $height)<i style="height:{{ max(3, round($height)) }}%"></i>@endforeach</div>
                <div class="wpd-ends" aria-hidden="true"><span>30 min ago</span><span>now</span></div>
            @endif
            <p class="wpd-muted">{{ collect($now['devices'])->map(fn ($percent, $device) => $device.' '.$show::percent($percent))->merge(collect($now['cities'])->map(fn ($people, $city) => $city.' '.number_format($people)))->implode(' · ') }}</p>
            @if ($source->problem)<p class="wpd-notice">{{ $source->problem }}. These are the last figures it gave.</p>@endif
        @endif
    </section>
    <section class="wpd-panel">
        <span class="wpd-title">Pages being viewed now</span>
        @forelse ($now['pages'] ?? [] as $page)
            <div class="wpd-page">
                <div><span>{{ $page['title'] }}</span><b>{{ number_format($page['people']) }}</b></div>
                <div class="wpd-meter"><div style="width:{{ round($page['width'], 1) }}%"></div></div>
            </div>
        @empty
            <p class="wpd-muted">{{ $now === null || $now['pages'] === null ? $show::NONE : 'Nobody in the last 30 minutes.' }}</p>
        @endforelse
    </section>
</div>
