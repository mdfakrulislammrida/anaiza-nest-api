<section class="wpd-cards">
    @foreach ($cards as $card)
        <div class="wpd-card">
            <span class="wpd-label">{{ $card['label'] }}</span>
            <span class="wpd-value {{ $card['tone'] ? 'is-'.$card['tone'] : '' }}">{{ $card['value'] }}</span>
            <span class="wpd-note is-{{ $card['note_tone'] }}">{{ $card['note'] ?? "\u{00A0}" }}</span>
        </div>
    @endforeach
</section>
