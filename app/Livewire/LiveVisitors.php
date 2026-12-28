<?php

namespace App\Livewire;

use App\Filament\Pages\Dashboard;
use App\Support\Dashboard\LiveFigures;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Live" on the dashboard: the small sign in the heading, or the two panels of the Overview tab. It asks by itself, after the page is there and then every 30 seconds, so
 * the page never waits for Google; when the dashboard is closed nothing is asked.
 */
class LiveVisitors extends Component
{
    #[Locked]
    public bool $panel = false;

    public function refresh(): void
    {
        if (Dashboard::showsFigures()) {
            rescue(fn () => LiveFigures::refresh());
        }
    }

    public function render(): View
    {
        return view($this->panel ? 'filament.dashboard.live-panels' : 'filament.dashboard.live-sign', [
            'live' => Dashboard::showsFigures() ? rescue(fn (): array => LiveFigures::now(), null) : null,
        ]);
    }
}
