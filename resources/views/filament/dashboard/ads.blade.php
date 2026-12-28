{{-- What the Meta ads cost and brought. $ads comes from AdFigures::in(). --}}
@php($ad = $ads['figures'] ?? null)
@if ($ads === null)
    <div class="wpd-panel"><p class="wpd-muted">The ad figures could not be read just now. The reason is in the log.</p></div>
@elseif (! $ads['connected'])
    @include('filament.dashboard.later', ['title' => 'Meta ads', 'text' => 'Spend, return on ad spend and cost per order for each campaign come once the ad account and its token are in .env (docs/dashboard.md).'])
@elseif ($ads['loading'])
    @livewire(\App\Livewire\LoadVisits::class, ['what' => 'ads', 'range' => $current->key, 'from' => $current->from, 'to' => $current->to], key('ads-'.$current->key.$current->from.$current->to))
@elseif ($ad === null)
    <div class="wpd-panel"><p class="wpd-notice">{{ $ads['source']->problem ?? 'Meta Ads has not answered yet' }}. It is tried again by itself; “php artisan dashboard:check” on the server says more.</p></div>
@else
    @php($total = $ad['total'])
    <div class="wpd-cards">
        <div class="wpd-card"><span class="wpd-label">Ad spend</span><span class="wpd-value">{{ $total['taka'] === null ? $show::money($total['spend'], $ad['currency']) : $show::taka($total['taka']) }}</span>@if ($total['taka'] !== null && $ad['currency'] !== 'BDT')<span class="wpd-note">{{ $show::money($total['spend'], $ad['currency']) }}</span>@endif</div>
        <div class="wpd-card"><span class="wpd-label">Return on ad spend</span><span class="wpd-value is-{{ \App\Support\Dashboard\AdFigures::tone($total['return']) }}">{{ $show::times($total['return']) }}</span><span class="wpd-note">Meta says {{ $show::times($total['meta_return']) }}</span></div>
        <div class="wpd-card"><span class="wpd-label">Cost per order</span><span class="wpd-value">{{ $show::taka($total['cost']) }}</span><span class="wpd-note">{{ $show::plural($total['orders'], 'order') }}, Meta says {{ number_format($total['meta_orders']) }}</span></div>
        <div class="wpd-card"><span class="wpd-label">New customers from ads</span><span class="wpd-value">{{ $show::number($ad['new']['new'] ?? null) }}</span>@if ($ad['new'] !== null)<span class="wpd-note">{{ number_format($ad['new']['returning']) }} returning</span>@endif</div>
    </div>
    @if ($ad['rate'] === null)
        <div class="wpd-panel"><p class="wpd-notice">Set META_ADS_BDT_RATE in .env (taka for one {{ $ad['currency'] }}) to see the return and the cost per order.</p></div>
    @endif
    <section class="wpd-panel">
        <div class="wpd-top"><span class="wpd-title">Meta ad campaigns</span>@include('filament.dashboard.source', ['source' => $ads['source']])</div>
        @if ($ad['campaigns'] === [])
            <p class="wpd-muted">No Meta ad ran in these dates.</p>
        @else
            <div class="wpd-table"><table>
                <thead><tr><th>Campaign</th><th>Spend</th><th>Orders</th><th>Revenue</th><th>Return</th><th>Cost / order</th><th>Meta's orders</th><th>Meta's return</th></tr></thead>
                <tbody>
                    @foreach ($ad['campaigns'] as $campaign)
                        <tr>
                            <td class="is-name">{{ $campaign['name'] }}</td>
                            <td data-label="Spend">{{ $campaign['taka'] === null ? $show::money($campaign['spend'], $ad['currency']) : $show::taka($campaign['taka']) }}</td>
                            <td data-label="Orders">{{ number_format($campaign['orders']) }}</td>
                            <td data-label="Revenue"><b>৳{{ number_format($campaign['revenue']) }}</b></td>
                            <td data-label="Return"><span class="is-{{ \App\Support\Dashboard\AdFigures::tone($campaign['return']) }}">{{ $show::times($campaign['return']) }}</span></td>
                            <td data-label="Cost / order">{{ $show::taka($campaign['cost']) }}</td>
                            <td data-label="Meta's orders">{{ number_format($campaign['meta_orders']) }}</td>
                            <td data-label="Meta's return">{{ $show::times($campaign['meta_return']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
        @endif
        <p class="wpd-muted">Orders, revenue and return are the shop's own: an order belongs to a campaign when its utm_campaign is the campaign's name or number, and cancelled orders are left out. Meta also counts people who saw an ad and bought later, so its figures differ.</p>
        @if ($ad['other']['orders'] > 0)
            <p class="wpd-notice">{{ $show::plural($ad['other']['orders'], 'order') }} (৳{{ number_format($ad['other']['revenue']) }}) came from Meta with no campaign name that matches. Put utm_campaign=@{{campaign.name}} in the ads' URL parameters.</p>
        @endif
    </section>
@endif
