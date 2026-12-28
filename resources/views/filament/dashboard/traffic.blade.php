@php($show = \App\Support\Dashboard\Show::class)
@php($seen = $visits['figures'] ?? null)
@include('filament.dashboard.visits')

@if ($seen !== null)
    <section class="wpd-cards">
        @foreach ([
            ['Visitors', $show::number($seen['people']['value']), $seen['people']['change']],
            ['New visitors', $show::number($seen['new']['value']), $seen['new']['change']],
            ['Sessions', $show::number($seen['sessions']['value']), $seen['sessions']['change']],
            ['Page views', $show::number($seen['views']['value']), $seen['views']['change']],
            ['Engaged sessions', $show::percent($seen['engaged']['value']), $seen['engaged']['change']],
            ['Avg. session time', $show::time($seen['time']['value']), $seen['time']['change']],
        ] as [$label, $value, $change])
            <div class="wpd-card">
                <span class="wpd-label">{{ $label }}</span>
                <span class="wpd-value">{{ $value }}</span>
                <span class="wpd-note is-{{ $change['tone'] ?? 'muted' }}">{{ $change['text'] ?? "\u{00A0}" }}</span>
            </div>
        @endforeach
    </section>
    <p class="wpd-muted">
        @if ($current->key === 'today') Google is a few hours behind, so today is not complete and is not compared.
        @elseif ($current->endsToday()) Changes compare the full days up to yesterday with the same days before, because Google is a few hours behind.
        @else Changes are against {{ $current->comparedWith() }}.
        @endif
        @include('filament.dashboard.source', ['source' => $visits['source']])
        @if ($visits['source']->problem) <span class="wpd-notice">{{ $visits['source']->problem }}.</span>@endif
    </p>

    <section class="wpd-panel">
        <span class="wpd-title">Where visitors come from</span>
        @if ($seen['channels'] === [])
            <p class="wpd-muted">No visits in these dates.</p>
        @else
            <div class="wpd-table"><table>
                <thead><tr><th>Channel</th><th>Sessions</th><th>Share</th><th>Engaged</th><th>Change</th></tr></thead>
                <tbody>
                    @foreach ($seen['channels'] as $channel)
                        <tr>
                            <td><span class="wpd-dot"><i style="background:{{ $channel['colour'] }}"></i>{{ $channel['name'] }}</span></td>
                            <td data-label="Sessions"><b>{{ number_format($channel['sessions']) }}</b></td>
                            <td data-label="Share">{{ $show::percent($channel['share']) }}</td>
                            <td data-label="Engaged">{{ $show::percent($channel['engaged']) }}</td>
                            <td data-label="Change" class="is-{{ $channel['change']['tone'] ?? 'muted' }}">{{ $channel['change']['text'] ?? $show::NONE }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
            @if ($seen['devices'] !== [])<p class="wpd-muted">{{ collect($seen['devices'])->map(fn ($percent, $device) => $device.' '.$show::percent($percent))->implode(' · ') }}</p>@endif
        @endif
    </section>
@endif

<section class="wpd-panel">
    <span class="wpd-title">Where orders come from</span>
    @if ($channels === [])
        <p class="wpd-muted">No orders in these dates.</p>
    @else
        <div class="wpd-table"><table>
            <thead><tr><th>Channel</th><th>Orders</th><th>Revenue</th><th>Avg. order</th></tr></thead>
            <tbody>
                @foreach ($channels as $channel)
                    <tr>
                        <td><span class="wpd-dot"><i style="background:{{ $channel['colour'] }}"></i>{{ $channel['name'] }}</span></td>
                        <td data-label="Orders">{{ number_format($channel['orders']) }}</td>
                        <td data-label="Revenue"><b>৳{{ number_format($channel['revenue']) }}</b></td>
                        <td data-label="Avg. order">{{ $show::taka($channel['average']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
        @if ($seen !== null)<p class="wpd-muted">From the shop's own orders. Google sorts visits its own way, so the two tables do not match line by line: a buyer who came from Google search is in “Direct or unknown” here.</p>@endif
    @endif
</section>

<div class="wpd-two">
    @if ($seen !== null)
        <section class="wpd-panel">
            <div class="wpd-top"><span class="wpd-title">Shopping funnel</span><span class="wpd-source">Google Analytics · people</span></div>
            @foreach ($seen['funnel']['steps'] as $step)
                <div class="wpd-bar is-gold">
                    <span>{{ $step['step'] }}</span>
                    <div><div style="width:{{ round($step['width'], 1) }}%"></div></div>
                    <span><b>{{ number_format($step['count']) }}</b> <small>{{ $step['of_previous'] === null || $step['of_previous'] > 100 ? '' : $show::percent($step['of_previous']) }}</small></span>
                </div>
            @endforeach
            <div class="wpd-line"><span>Orders in these dates <small>the shop's own count</small></span><b>{{ number_format($orders) }}</b></div>
            @if ($seen['funnel']['worst'])<p class="wpd-muted">Biggest drop: <b>{{ $seen['funnel']['worst']['from'] }} → {{ $seen['funnel']['worst']['to'] }}</b> ({{ $show::percent($seen['funnel']['worst']['left']) }} leave).</p>@endif
        </section>
    @endif

    @if ($behaviour === null)
        <div class="wpd-panel"><p class="wpd-muted">How people behave could not be read just now. The reason is in the log.</p></div>
    @elseif (! $behaviour['connected'])
        @include('filament.dashboard.later', ['title' => 'How people behave', 'text' => 'Scroll depth and rage clicks come from Microsoft Clarity once its API token is in .env (docs/dashboard.md).'])
    @else
        @php($acts = $behaviour['figures'])
        <section class="wpd-panel">
            <div class="wpd-top"><span class="wpd-title">How people behave</span>@include('filament.dashboard.source', ['source' => $behaviour['source'], 'days' => $acts['days'] ?? null])</div>
            @if ($acts === null)
                <p class="wpd-muted">{{ $behaviour['source']->problem ? $behaviour['source']->problem.'. It is tried again by itself.' : 'No day saved in these dates. Clarity is read once a day, just after midnight, and only from the day it was connected.' }}</p>
            @else
                <div class="wpd-boxes">
                    <div><span class="wpd-label">Recorded visits</span><b>{{ number_format($acts['sessions']) }}</b></div>
                    <div><span class="wpd-label">Active time</span><b>{{ $show::time($acts['active']) }}</b></div>
                    <div><span class="wpd-label">Scroll depth</span><b>{{ $show::percent($acts['scroll']) }}</b></div>
                    <div><span class="wpd-label">Rage clicks</span><b class="{{ $acts['rage'] > 0 ? 'is-bad' : '' }}">{{ $show::percent($acts['rage'], 1) }}</b></div>
                    <div><span class="wpd-label">Dead clicks</span><b class="{{ $acts['dead'] > 0 ? 'is-warn' : '' }}">{{ $show::percent($acts['dead'], 1) }}</b></div>
                    <div><span class="wpd-label">Quick backs</span><b class="{{ $acts['back'] > 0 ? 'is-warn' : '' }}">{{ $show::percent($acts['back'], 1) }}</b></div>
                </div>
                @foreach ($acts['rage_pages'] as $page)
                    <div class="wpd-line"><span>{{ $page['path'] }}</span><span class="is-bad">rage clicks in {{ $show::plural($page['visits'], 'visit') }}</span></div>
                @endforeach
                <p class="wpd-muted">Percentages are of visits. Rage: clicking the same place again and again. Dead: a click that does nothing. Quick back: leaving a page at once.</p>
                @if ($behaviour['source']->problem)<p class="wpd-notice">{{ $behaviour['source']->problem }}. These are the last figures it gave.</p>@endif
            @endif
        </section>
    @endif
</div>

@if ($seen !== null && $seen['landing'] !== [])
    <section class="wpd-panel">
        <span class="wpd-title">Top landing pages</span>
        <div class="wpd-table"><table>
            <thead><tr><th>First page of the visit</th><th>Sessions</th><th>Engaged</th><th>Avg. time</th><th>Scroll depth</th></tr></thead>
            <tbody>
                @foreach ($seen['landing'] as $page)
                    <tr>
                        <td class="is-name">{{ \App\Support\Dashboard\Sources\PagePath::label($page['path']) }}</td>
                        <td data-label="Sessions"><b>{{ number_format($page['sessions']) }}</b></td>
                        <td data-label="Engaged">{{ $show::percent($show::share($page['engaged'], $page['sessions'])) }}</td>
                        <td data-label="Avg. time">{{ $show::time($page['time']) }}</td>
                        <td data-label="Scroll depth">{{ $show::percent($behaviour['scroll'][$page['path']] ?? null) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
        <p class="wpd-muted">Time and engagement from Google Analytics, scroll depth from Clarity (every visit to that page).</p>
    </section>
@endif
