@php($show = \App\Support\Dashboard\Show::class)
@php($figures = $search['figures'] ?? null)
@if ($search === null)
    <div class="wpd-panel"><p class="wpd-muted">Search Console could not be read just now. The reason is in the log.</p></div>
@elseif (! $search['setup'])
    <div class="wpd-panel is-later">
        <span class="wpd-title">Google search</span>
        <p class="wpd-muted"><b>Not connected yet.</b> Search terms, positions and indexed pages come from Search Console once its OAuth client is in .env (docs/dashboard.md). The redirect address for Google Cloud is <code>{{ $callback }}</code></p>
    </div>
@elseif (! $search['connected'] || $search['ended'])
    <section class="wpd-panel">
        <span class="wpd-title">Google search</span>
        @if ($search['ended'])
            <p class="wpd-notice">Google has ended the connection to Search Console. Connect again to go on{{ $figures === null ? '' : '; the figures below are the last ones' }}.</p>
        @else
            <p class="wpd-muted">Sign in at Google with the account that owns the property in Search Console. The shop may only read, and you can disconnect at any time.</p>
        @endif
        <button type="button" class="wpd-button" wire:click="connectSearchConsole" wire:loading.attr="disabled">Connect Search Console</button>
    </section>
@endif

@if ($search['connected'] ?? false)
    @if ($search['expires'] !== null && ! $search['ended'])
        <div class="wpd-panel"><p class="wpd-notice">Google will end this connection on {{ $search['expires'] }}, because the app in Google Cloud is still in “Testing”. Publish it there (Google Auth Platform, Audience, Publish app), then disconnect and connect again below.</p></div>
    @endif

    @if ($search['loading'])
        @livewire(\App\Livewire\LoadVisits::class, ['what' => 'search', 'range' => $current->key === 'today' ? '7d' : $current->key, 'from' => $current->from, 'to' => $current->to], key('search-'.$current->key.$current->from.$current->to))
    @elseif ($figures === null)
        @unless ($search['ended'])
            <div class="wpd-panel"><p class="wpd-notice">{{ $search['source']->problem ?? 'Search Console has not answered yet' }}. It is tried again by itself; “php artisan dashboard:check” on the server says more.</p></div>
        @endunless
    @elseif ($figures['days'] === null)
        <div class="wpd-panel"><p class="wpd-muted">Google has not finished these days yet: its search figures are two to three days behind. Choose earlier dates.</p></div>
    @endif

    @if (($figures['days'] ?? null) !== null)
        <div class="wpd-cards">
            @foreach ([
                ['Google clicks', $show::number($figures['clicks']['value']), $figures['clicks']['change'], null],
                ['Times shown', $show::number($figures['shown']['value']), $figures['shown']['change'], null],
                ['Click rate', $show::percent($figures['rate']['value'], 1), $figures['rate']['change'], null],
                ['Avg. position', $show::number($figures['position']['value'], 1), $figures['position']['change'], '1 is the top'],
            ] as [$label, $value, $change, $note])
                <div class="wpd-card">
                    <span class="wpd-label">{{ $label }}</span>
                    <span class="wpd-value">{{ $value }}</span>
                    @if ($change['text'] ?? $note)<span class="wpd-note is-{{ $change['tone'] ?? 'muted' }}">{{ $change['text'] ?? $note }}</span>@endif
                </div>
            @endforeach
        </div>
        <p class="wpd-muted">
            @if ($current->key === 'today')Google has nothing of today yet, so these are its newest seven days. @endif
            Google finishes a day two to three days later. Changes are against the same number of days before.
            @include('filament.dashboard.source', ['source' => $search['source'], 'days' => $figures['days']])
        </p>

        <section class="wpd-panel">
            <span class="wpd-title">What people search on Google</span>
            @if ($figures['terms'] === [])
                <p class="wpd-muted">Google names no search terms for these dates.</p>
            @else
                <div class="wpd-table"><table>
                    <thead><tr><th>Search term</th><th>Clicks</th><th>Shown</th><th>Click rate</th><th>Position</th></tr></thead>
                    <tbody>
                        @foreach ($figures['terms'] as $term)
                            <tr>
                                <td class="is-name">{{ $term['term'] }}</td>
                                <td data-label="Clicks"><b>{{ number_format($term['clicks']) }}</b></td>
                                <td data-label="Shown">{{ number_format($term['shown']) }}</td>
                                <td data-label="Click rate">{{ $show::percent($term['rate'], 1) }}</td>
                                <td data-label="Position"><span class="is-{{ \App\Support\Dashboard\SearchFigures::tone($term['position']) }}">{{ $show::number($term['position'], 1) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
                <p class="wpd-muted">Google leaves out rare searches, so these add up to less than the totals above.</p>
            @endif
        </section>

        <div class="wpd-two">
            <section class="wpd-panel">
                <span class="wpd-title">Almost on page 1 · position 8–20</span>
                @forelse ($figures['almost'] as $term)
                    <div class="wpd-line"><span>{{ $term['term'] }}</span><span><b class="is-warn">#{{ $show::number($term['position'], 1) }}</b> <small>shown {{ number_format($term['shown']) }} times</small></span></div>
                @empty
                    <p class="wpd-muted">No search term is between position 8 and 20 often enough in these dates.</p>
                @endforelse
                @if ($figures['almost'] !== [])<p class="wpd-muted">A blog post or better product text could move these to page 1.</p>@endif
            </section>
            <section class="wpd-panel">
                <span class="wpd-title">Top pages from Google</span>
                @forelse ($figures['pages'] as $page)
                    <div class="wpd-line"><span>{{ \App\Support\Dashboard\Sources\PagePath::label($page['path']) }}</span><span><b>{{ $show::plural((int) $page['clicks'], 'click') }}</b> <small>shown {{ number_format($page['shown']) }} · #{{ $show::number($page['position'], 1) }}</small></span></div>
                @empty
                    <p class="wpd-muted">No page was shown in these dates.</p>
                @endforelse
            </section>
        </div>
    @endif
@endif

<div class="wpd-two">
    <section class="wpd-panel {{ ($speed['connected'] ?? true) ? '' : 'is-later' }}">
        <span class="wpd-title">Site speed · PageSpeed (mobile)</span>
        @if ($speed === null)
            <p class="wpd-muted">The speed figures could not be read just now.</p>
        @elseif (! $speed['connected'])
            <p class="wpd-muted"><b>Not connected yet.</b> Google's speed test starts once PAGESPEED_API_KEY is in .env (docs/dashboard.md).</p>
        @else
            @forelse ($speed['pages'] as $page)
                <div class="wpd-top"><b>{{ $page['page'] }}</b>@include('filament.dashboard.source', ['source' => $page['source'], 'days' => $page['from']])</div>
                <div class="wpd-boxes is-four">
                    @foreach ($page['figures'] as $figure)
                        <div><span class="wpd-label">{{ $figure['label'] }}</span><b class="is-{{ $figure['tone'] }}">{{ $figure['value'] }}</b></div>
                    @endforeach
                </div>
            @empty
                <p class="wpd-muted">The first test runs within the hour, then one page an hour, each once a day.</p>
            @endforelse
            @if ($speed['problem'] !== null)<p class="wpd-notice">{{ $speed['problem'] }}. It is tried again by itself.</p>@endif
            @if ($speed['pages'] !== [])<p class="wpd-muted">Good: score 90, load up to 2.5 s, shift up to 0.1, response up to 200 ms. The score is always Google's own test on a slow phone; response can only be measured with real visitors.</p>@endif
        @endif
    </section>

    @if ($search['index'] ?? null)
        @php($index = $search['index'])
        <section class="wpd-panel">
            <span class="wpd-title">Pages in Google</span>
            @if ($index['known'] === 0)
                <p class="wpd-muted">{{ $index['source']->problem === null ? 'The pages of the shop\'s sitemap are looked up a few at a time; the first show within the hour.' : '' }}</p>
            @else
                <div class="wpd-boxes">
                    <div><span class="wpd-label">In Google</span><b class="is-good">{{ number_format($index['indexed']) }}</b></div>
                    <div><span class="wpd-label">Not in Google</span><b class="is-{{ $index['known'] > $index['indexed'] ? 'warn' : 'muted' }}">{{ number_format($index['known'] - $index['indexed']) }}</b></div>
                    <div><span class="wpd-label">Looked up</span><b>{{ number_format($index['known']) }} of {{ number_format($index['total']) }}</b></div>
                </div>
                @foreach ($index['missing'] as $reason)
                    <details><summary>{{ $reason['state'] }} · {{ $show::plural($reason['count'], 'page') }}</summary>
                        <p class="wpd-muted">{{ implode(', ', $reason['pages']) }}{{ $reason['count'] > count($reason['pages']) ? ' and '.($reason['count'] - count($reason['pages'])).' more' : '' }}</p>
                    </details>
                @endforeach
                <p class="wpd-muted">Every page of the shop's sitemap, each looked up again about every three days. @include('filament.dashboard.source', ['source' => $index['source']])</p>
            @endif
            @if ($index['source']->problem !== null)<p class="wpd-notice">{{ $index['source']->problem }}. It is tried again by itself.</p>@endif
        </section>
    @endif
</div>

@if ($search['connected'] ?? false)
    <div class="wpd-row">
        <span class="wpd-muted">Search Console connected {{ $search['by'] }}. It can only read.</span>
        <button type="button" class="wpd-button is-quiet" wire:click="disconnectSearchConsole" wire:confirm="Disconnect Search Console? Its saved figures are removed; you can connect again at any time.">Disconnect</button>
    </div>
@endif
