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
                        <td data-label="Avg. order">{{ \App\Support\Dashboard\Show::taka($channel['average']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
    @endif
</section>
@include('filament.dashboard.later', ['title' => 'Visits and behaviour', 'text' => 'Sessions, the shopping funnel and landing pages (Google Analytics), and scroll depth and rage clicks (Microsoft Clarity) come in the next phase (W2).'])
