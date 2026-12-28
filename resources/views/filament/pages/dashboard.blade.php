<x-filament-panels::page>
    @if (! $figures)
        <x-filament::section>
            <x-slot name="heading">Welcome{{ $name !== '' ? ', '.$name : '' }}</x-slot>
            <p class="text-sm text-gray-600 dark:text-gray-300">Choose where to work from the menu.</p>
        </x-filament::section>
    @else
        <div class="wpd">
            @include('filament.dashboard.styles')

            <header class="wpd-head">
                <div>
                    <span class="wpd-brand">Anaiza Nest</span>
                    <h1>Website performance</h1>
                    <span class="wpd-sub">{{ $current->label() }} · Dhaka time · updated {{ $updated }}</span>
                    @if ($live)@livewire(\App\Livewire\LiveVisitors::class, key('live-sign'))@endif
                </div>
                <div class="wpd-ranges wpd-scroll" role="group" aria-label="Dates">
                    @foreach (\App\Support\Dashboard\DashboardRange::OPTIONS as $key => $label)
                        <button type="button" wire:click="choose('{{ $key }}')" aria-pressed="{{ $range === $key ? 'true' : 'false' }}" @class(['wpd-pill', 'is-on' => $range === $key])>{{ $label }}</button>
                    @endforeach
                </div>
            </header>

            @if ($range === 'custom')
                <div class="wpd-dates">
                    <label>From <input type="date" wire:model.live.debounce.600ms="from" max="{{ \App\Support\Dhaka::day() }}"></label>
                    <label>To <input type="date" wire:model.live.debounce.600ms="to" max="{{ \App\Support\Dhaka::day() }}"></label>
                    <span class="wpd-muted">Up to {{ \App\Support\Dashboard\DashboardRange::MAX_DAYS }} days.</span>
                </div>
            @endif

            <section class="wpd-alerts" aria-label="Needs attention">
                <span class="wpd-title">Needs attention</span>
                @if ($alerts === null)
                    <span class="wpd-muted">Could not be read just now.</span>
                @else
                    @forelse ($alerts as $alert)
                        @if ($alert['url'])
                            <a href="{{ $alert['url'] }}" class="wpd-alert is-{{ $alert['tone'] }}">{{ $alert['text'] }}</a>
                        @else
                            <button type="button" wire:click="openTab('{{ $alert['tab'] }}')" class="wpd-alert is-{{ $alert['tone'] }}">{{ $alert['text'] }}</button>
                        @endif
                    @empty
                        <span class="wpd-muted">Nothing needs you right now.</span>
                    @endforelse
                @endif
            </section>

            <nav class="wpd-tabs wpd-scroll" aria-label="Dashboard sections">
                @foreach (\App\Filament\Pages\Dashboard::TABS as $key => $label)
                    <button type="button" wire:click="openTab('{{ $key }}')" @if ($active === $key) aria-current="page" @endif @class(['is-on' => $active === $key])>{{ $label }}</button>
                @endforeach
            </nav>

            <div class="wpd-body" wire:loading.class="is-loading" wire:key="wpd-{{ $active }}">
                @if ($data === null)
                    <div class="wpd-panel"><p class="wpd-muted">These figures could not be read just now. The reason is in the log; everything else in the admin works as usual.</p></div>
                @else
                    @include('filament.dashboard.'.$active, $data)
                @endif
            </div>
        </div>
    @endif
</x-filament-panels::page>
