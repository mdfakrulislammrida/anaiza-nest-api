@php($show = \App\Support\Dashboard\Show::class)
<section class="wpd-panel">
    <span class="wpd-title">Orders by campaign (UTM)</span>
    @if ($campaigns === [])
        <p class="wpd-muted">No orders in these dates.</p>
    @else
        <div class="wpd-table"><table>
            <thead><tr><th>Campaign</th><th>Source</th><th>Orders</th><th>Revenue</th><th>Avg. order</th></tr></thead>
            <tbody>
                @foreach ($campaigns as $campaign)
                    <tr>
                        <td class="is-name">{{ $campaign['campaign'] }}</td>
                        <td data-label="Source">{{ $campaign['source'] }}</td>
                        <td data-label="Orders">{{ number_format($campaign['orders']) }}</td>
                        <td data-label="Revenue"><b>৳{{ number_format($campaign['revenue']) }}</b></td>
                        <td data-label="Avg. order">{{ $show::taka($campaign['average']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
    @endif
</section>
<div class="wpd-two">
    <section class="wpd-panel">
        <span class="wpd-title">Coupons</span>
        @forelse ($coupons as $coupon)
            <div class="wpd-line"><code>{{ $coupon['code'] }}</code><span>{{ $show::plural($coupon['orders'], 'order') }} <small>৳{{ number_format($coupon['discount']) }} off · ৳{{ number_format($coupon['revenue']) }} sales</small></span></div>
        @empty
            <p class="wpd-muted">No coupon used in these dates.</p>
        @endforelse
    </section>
    <section class="wpd-panel">
        <span class="wpd-title">Cart recovery</span>
        <div class="wpd-boxes">
            <div><span class="wpd-label">Abandoned</span><b>{{ number_format($recovery['left']) }}</b></div>
            <div><span class="wpd-label">Recovered</span><b class="is-good">{{ number_format($recovery['recovered']) }}{{ $recovery['rate'] === null ? '' : ' · '.$show::percent($recovery['rate']) }}</b></div>
            <div><span class="wpd-label">Recovered revenue</span><b>৳{{ number_format($recovery['revenue']) }}</b></div>
        </div>
        <p class="wpd-muted">Carts started in these dates by people who left an email or phone number. Recovered: ordered after a reminder. Another {{ number_format($recovery['no_contact']) }} cart and checkout visits had no contact details.</p>
    </section>
</div>
@include('filament.dashboard.later', ['title' => 'Meta ads', 'text' => 'Spend, return on ad spend and cost per order for each campaign come in phase W3.'])
