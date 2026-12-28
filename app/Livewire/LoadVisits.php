<?php

namespace App\Livewire;

use App\Filament\Pages\Dashboard;
use App\Support\Dashboard\AdFigures;
use App\Support\Dashboard\DashboardRange;
use App\Support\Dashboard\SavedRanges;
use App\Support\Dashboard\SearchFigures;
use App\Support\Dashboard\VisitFigures;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Fetches what an outside service says about dates that are not saved yet, once the page is open, and then tells the dashboard. A component of its own, so the rest of
 * the page can be used while the service is thinking.
 */
class LoadVisits extends Component
{
    public const WHAT = ['visits' => 'the visits of these dates from Google Analytics', 'search' => 'these dates from Search Console', 'ads' => 'the ads of these dates from Meta'];

    /** Which figures: a key of WHAT. */
    #[Locked]
    public string $what = 'visits';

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
        $saved = $this->saved();
        rescue(fn () => $saved->wanted($range) && $saved->refresh($range));

        // Someone else may be asking for the same dates at this moment: look again in a few seconds.
        if (! rescue(fn (): bool => $saved->waiting($range), false)) {
            $this->dispatch('visits-loaded');
        }
    }

    private function saved(): SavedRanges
    {
        return match ($this->what) {
            'search' => SearchFigures::ranges(),
            'ads' => AdFigures::ranges(),
            default => VisitFigures::ranges(),
        };
    }

    public function render(): View
    {
        return view('filament.dashboard.loading', ['getting' => self::WHAT[$this->what] ?? self::WHAT['visits']]);
    }
}
