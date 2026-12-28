@include('filament.dashboard.cards')
<div class="wpd-two">
    <section class="wpd-panel">
        <span class="wpd-title">When orders come in</span>
        <div class="wpd-heat" role="table" aria-label="Orders by day and time">
            <div role="row"><span role="columnheader"><span class="wpd-hide">Day</span></span>@foreach ($heat['hours'] as $hour)<span role="columnheader">{{ $hour }}</span>@endforeach</div>
            @foreach ($heat['rows'] as $row)
                <div role="row">
                    <span role="rowheader">{{ $row['day'] }}</span>
                    @foreach ($row['cells'] as $cell)
                        <span role="cell" class="wpd-cell" title="{{ $cell['title'] }}" aria-label="{{ $cell['title'] }}" style="background:rgba(245,165,36,{{ $cell['count'] === 0 ? '.06' : round(.18 + $cell['strength'] * .82, 2) }})"></span>
                    @endforeach
                </div>
            @endforeach
        </div>
        <p class="wpd-muted">
            @if ($heat['busiest'])Busiest: <b>{{ $heat['busiest'] }}</b>.@else The busiest time shows once there are {{ \App\Support\Dashboard\SalesFigures::BUSIEST_NEEDS }} orders in these dates.@endif
            Dhaka time; each box is two hours from the time above it.
        </p>
    </section>
    <section class="wpd-panel">
        <span class="wpd-title">Orders by district</span>
        @forelse ($districts as $district)
            <div class="wpd-bar">
                <span>{{ $district['name'] }}</span>
                <div><div style="width:{{ round($district['width'], 1) }}%"></div></div>
                <span><b>{{ number_format($district['orders']) }}</b> <small>৳{{ number_format($district['revenue']) }}</small></span>
            </div>
        @empty
            <p class="wpd-muted">No orders in these dates.</p>
        @endforelse
        @if ($payments !== [])
            @php($colours = ['cod' => '#F5A524', 'bkash' => '#F472B6', 'nagad' => '#FB7185', 'rocket' => '#C084FC', 'card' => '#60A5FA'])
            <span class="wpd-title">How they pay</span>
            <div class="wpd-stack" aria-hidden="true">@foreach ($payments as $payment)<div style="width:{{ round($payment['share'], 2) }}%;background:{{ $colours[$payment['method']] ?? '#4ADE80' }}"></div>@endforeach</div>
            <div class="wpd-legend">@foreach ($payments as $payment)<span><i style="background:{{ $colours[$payment['method']] ?? '#4ADE80' }}"></i>{{ $payment['label'] }} <b>{{ round($payment['share']) }}%</b> <small>{{ number_format($payment['orders']) }}</small></span>@endforeach</div>
        @endif
    </section>
</div>
