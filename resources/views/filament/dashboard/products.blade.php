@php($show = \App\Support\Dashboard\Show::class)
@if ($counted === null)
    <p class="wpd-notice">Views and adds to cart are not counted in these dates. Counting starts when the storefront update is live.</p>
@elseif ($counted->from !== $current->from)
    <p class="wpd-notice">Views and adds to cart are counted from {{ \Illuminate\Support\Carbon::parse($counted->from)->format('j M Y') }}. The funnel and the “View → buy” rate use only the days since then.</p>
@endif

@if ($funnel !== null)
    <section class="wpd-panel">
        <span class="wpd-title">From looking to buying</span>
        @foreach ($funnel as $step)
            <div class="wpd-bar is-gold">
                <span>{{ $step['step'] }}</span>
                <div><div style="width:{{ round($step['width'], 1) }}%"></div></div>
                <span><b>{{ number_format($step['count']) }}</b> <small>{{ $step['of_previous'] === null || $step['of_previous'] > 100 ? '' : $show::percent($step['of_previous']) }}</small></span>
            </div>
        @endforeach
        <p class="wpd-muted">A product counts once per visit, so one visitor who looks at three products is three views.</p>
    </section>
@endif

<section class="wpd-panel">
    <span class="wpd-title">Product performance</span>
    @if ($products === [])
        <p class="wpd-muted">Nothing looked at or bought in these dates.</p>
    @else
        <div class="wpd-table"><table>
            <thead><tr><th>Product</th><th>Views</th><th>Add to cart</th><th>Orders</th><th>View → buy</th><th>Stock</th></tr></thead>
            <tbody>
                @foreach ($products as $product)
                    <tr>
                        <td class="is-name">{{ $product['name'] }}</td>
                        <td data-label="Views">{{ $show::number($product['views']) }}</td>
                        <td data-label="Add to cart">{{ $show::number($product['carts']) }}</td>
                        <td data-label="Orders">{{ number_format($product['bought']) }}</td>
                        <td data-label="View → buy" class="is-{{ $product['rate_tone'] }}"><b>{{ $show::percent($product['rate'], 1) }}</b></td>
                        <td data-label="Stock" class="is-{{ $product['stock_tone'] }}">{{ $product['stock_text'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
        <p class="wpd-muted">Red rate: many views, few orders. Check the price, photos or description. A rate needs {{ \App\Support\Dashboard\ProductFigures::RATE_NEEDS }} views.</p>
    @endif
</section>

<div class="wpd-two">
    <section class="wpd-panel">
        <span class="wpd-title">What people search on the site</span>
        @forelse ($searches['found'] as $search)
            <div class="wpd-line"><span>{{ $search['term'] }}</span><span class="{{ $search['nothing'] ? 'is-bad' : 'wpd-muted' }}">{{ $show::plural($search['searches'], 'search', 'searches') }}{{ $search['nothing'] ? ' · no results' : '' }}</span></div>
        @empty
            <p class="wpd-muted">{{ $searches['since'] === null ? 'No search counted yet. Counting starts when the storefront update is live.' : 'No searches in these dates.' }}</p>
        @endforelse
    </section>
    <section class="wpd-panel">
        <span class="wpd-title">Wanted but out of stock</span>
        @forelse ($wanted as $product)
            <div class="wpd-line"><span>{{ $product['name'] }}</span><span class="is-warn">{{ $show::plural($product['views'], 'view') }}</span></div>
        @empty
            <p class="wpd-muted">Nothing popular is out of stock.</p>
        @endforelse
        @if ($wanted !== [])<p class="wpd-muted">Views in the last 7 days.</p>@endif
    </section>
</div>

<section class="wpd-panel">
    <span class="wpd-title">Top 5 best sellers, all time</span>
    @forelse ($best as $product)
        <div class="wpd-line">
            <span class="wpd-product">@if ($product['picture'])<img src="{{ $product['picture'] }}" alt="" loading="lazy">@endif<span>{{ $product['name'] }}<small>{{ $product['sku'] }}</small></span></span>
            <span><b>{{ number_format($product['sold']) }} sold</b> <small>৳{{ number_format($product['price']) }}</small></span>
        </div>
    @empty
        <p class="wpd-muted">No sales yet.</p>
    @endforelse
</section>
