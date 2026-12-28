@if ($visits['connected'] ?? false)
    @livewire(\App\Livewire\LiveVisitors::class, ['panel' => true], key('live-panel'))
@endif

@include('filament.dashboard.cards')
<p class="wpd-muted">
    Changes are against {{ $current->comparedWith() }}.
    @if ($visits['figures'] ?? null)
        {{ $current->endsToday() && $current->length() > 1 ? 'Visitors and sessions compare the full days up to yesterday.' : '' }}
        @include('filament.dashboard.source', ['source' => $visits['source']])
    @endif
</p>
@if (($visits['figures'] ?? null) === null && ($visits['connected'] ?? true))
    @include('filament.dashboard.visits')
@endif

<section class="wpd-panel">
    <span class="wpd-title">Revenue by channel</span>
    @if (collect($channels)->sum('revenue') > 0)
        <div class="wpd-stack" role="img" aria-label="Share of revenue: {{ collect($channels)->where('revenue', '>', 0)->map(fn ($c) => $c['name'].' '.round($c['share']).'%')->implode(', ') }}">
            @foreach ($channels as $channel)
                @if ($channel['revenue'] > 0)<div style="width:{{ round($channel['share'], 2) }}%;background:{{ $channel['colour'] }}"></div>@endif
            @endforeach
        </div>
        <div class="wpd-legend">
            @foreach ($channels as $channel)
                @if ($channel['revenue'] > 0)<span><i style="background:{{ $channel['colour'] }}"></i>{{ $channel['name'] }} <b>৳{{ number_format($channel['revenue']) }}</b></span>@endif
            @endforeach
        </div>
        <p class="wpd-muted">From the campaign tags on each order. A visit from Google search leaves no tag, so it is in “Direct or unknown”.</p>
    @else
        <p class="wpd-muted">No sales in these dates.</p>
    @endif
</section>

<section class="wpd-panel">
    <span class="wpd-title">All time</span>
    <p>
        <b>৳{{ number_format($all_time['revenue']) }}</b> in sales from <b>{{ number_format($all_time['orders']) }}</b> orders on this website.
        @if ($all_time['imported'] > 0)<span class="wpd-muted">{{ number_format($all_time['imported']) }} orders from the old site are not included.</span>@endif
    </p>
</section>

@if (! ($visits['connected'] ?? true))
    @include('filament.dashboard.later', ['title' => 'Live visitors', 'text' => 'People on the site now, visitors and sessions come from Google Analytics once its key file and property ID are in .env (docs/dashboard.md).'])
@endif
