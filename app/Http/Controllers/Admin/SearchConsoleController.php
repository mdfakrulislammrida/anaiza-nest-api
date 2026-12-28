<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\Dashboard;
use App\Http\Controllers\Controller;
use App\Support\Dashboard\Sources\SearchAccount;
use App\Support\Dashboard\Sources\SourceFailed;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** The way back from Google after "Connect Search Console" on the dashboard. Full admins only, and only for a sign-in the same admin began a moment ago. */
class SearchConsoleController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        if (Auth::user() === null) {
            return redirect()->guest(route('filament.admin.auth.login'));
        }

        abort_unless(Dashboard::showsFigures(), 403);

        $text = fn (string $name): string => is_string($request->query($name)) ? $request->query($name) : '';
        $verifier = SearchAccount::resume($text('state'));

        if ($verifier === null) {
            return $this->back('Search Console was not connected', 'This sign-in was not started here, or it took too long. Press “Connect Search Console” again.');
        }

        if ($text('code') === '') {
            return $this->back('Search Console was not connected', $text('error') === 'access_denied' ? 'Google was not given permission.' : 'Google did not finish the sign-in. Try again.');
        }

        try {
            SearchAccount::finish($text('code'), $verifier);
        } catch (SourceFailed $why) {
            return $this->back('Search Console was not connected', $why->getMessage().'.'.($why->detail === '' ? '' : ' '.$why->detail));
        }

        return $this->back('Search Console is connected', 'The figures appear in a moment. Which pages are in Google fills in over the next hours.', true);
    }

    private function back(string $title, string $body, bool $worked = false): RedirectResponse
    {
        Notification::make()->title($title)->body(e($body))->status($worked ? 'success' : 'danger')->duration($worked ? 6000 : 20000)->send();

        return redirect()->to(Dashboard::getUrl(['tab' => 'seo']));
    }
}
