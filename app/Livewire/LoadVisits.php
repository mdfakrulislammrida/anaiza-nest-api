<?php

namespace App\Livewire;

use App\Filament\Pages\Dashboard;
use App\Support\Dashboard\DashboardRange;
use App\Support\Dashboard\VisitFigures;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Fetches the visits of dates that are not saved yet, once the page is open, and then tells the dashboard. A component of its own, so the rest of the page can be used
 * while Google is thinking.
 */
class LoadVisits extends Component
{
    #[Locked]
    public string $range = DashboardRange::DEFAULT;

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    public function load(): void
    {
        if (! Dashboard::showsFigures()) {
            return;
        }

        $range = DashboardRange::make($this->range, $this->from, $this->to);
        rescue(fn () => VisitFigures::wanted($range) && VisitFigures::refresh($range));

        // Someone else may be asking for the same dates at this moment: look again in a few seconds.
        if (! rescue(fn (): bool => VisitFigures::waiting($range), false)) {
            $this->dispatch('visits-loaded');
        }
    }

    public function render(): View
    {
        return view('filament.dashboard.loading');
    }
}
