{{-- What to say when there are no visits to show. $visits comes from VisitFigures::in(). --}}
@if ($visits === null)
    <div class="wpd-panel"><p class="wpd-muted">The visits could not be read just now. The reason is in the log; the figures of the shop itself are not affected.</p></div>
@elseif (! $visits['connected'])
    @include('filament.dashboard.later', ['title' => 'Visits', 'text' => 'Visitors, sessions, the funnel and landing pages come from Google Analytics once its key file and property ID are in .env (docs/dashboard.md).'])
@elseif ($visits['loading'])
    @livewire(\App\Livewire\LoadVisits::class, ['range' => $current->key, 'from' => $current->from, 'to' => $current->to], key('load-'.$current->key.$current->from.$current->to))
@elseif ($visits['figures'] === null)
    <div class="wpd-panel"><p class="wpd-notice">{{ $visits['source']->problem ?? 'Google Analytics has not answered yet' }}. It is tried again by itself; “php artisan dashboard:check” on the server says more.</p></div>
@endif
