@php($show = \App\Support\Dashboard\Show::class)
@include('filament.dashboard.cards')
<p class="wpd-muted">Orders placed in these dates. Delivered and returned are shares of the parcels that have finished, so parcels still on their way do not count against you.</p>
<div class="wpd-two">
    <section class="wpd-panel">
        <span class="wpd-title">By courier</span>
        @if ($couriers === [])
            <p class="wpd-muted">Nothing sent by courier in these dates.</p>
        @else
            <div class="wpd-table"><table>
                <thead><tr><th>Courier</th><th>Parcels</th><th>Delivered</th><th>Returned</th><th>Open</th><th>Avg. days</th></tr></thead>
                <tbody>
                    @foreach ($couriers as $courier)
                        <tr>
                            <td>{{ $courier['name'] }}</td>
                            <td data-label="Parcels">{{ number_format($courier['total']) }}</td>
                            <td data-label="Delivered" class="is-good">{{ $show::percent($courier['delivered_rate']) }}</td>
                            <td data-label="Returned" class="is-bad">{{ $show::percent($courier['returned_rate']) }}</td>
                            <td data-label="Open">{{ number_format($courier['open']) }}</td>
                            <td data-label="Avg. days">{{ $show::number($courier['days'], 1) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
        @endif
    </section>
    <div class="wpd-column">
        <section class="wpd-panel">
            <span class="wpd-title">Areas with the most returns</span>
            @forelse ($areas as $area)
                <div class="wpd-line"><span>{{ $area['area'] }}</span><span><b class="is-bad">{{ $show::percent($area['rate']) }}</b> <small>{{ $area['returned'] }} of {{ $area['finished'] }} parcels</small></span></div>
            @empty
                <p class="wpd-muted">No area with returns has {{ \App\Support\Dashboard\DeliveryFigures::AREA_NEEDS }} finished parcels yet.</p>
            @endforelse
            <p class="wpd-muted">{{ $areas_range->label() }}. Thanas with at least {{ \App\Support\Dashboard\DeliveryFigures::AREA_NEEDS }} finished parcels.</p>
        </section>
        <section class="wpd-panel">
            <span class="wpd-title">Blocked buyers</span>
            <div class="wpd-line"><span>On the list</span><span><b>{{ number_format($blocked['listed']) }}</b></span></div>
            <div class="wpd-line"><span>Added in these dates</span><span><b>{{ number_format($blocked['added']) }}</b></span></div>
            <div class="wpd-line"><span>Orders refused in these dates</span><span><b>{{ number_format($blocked['refused']) }}</b></span></div>
        </section>
    </div>
</div>
