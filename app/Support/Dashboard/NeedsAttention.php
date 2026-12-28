<?php

namespace App\Support\Dashboard;

use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Support\WalletPayments;

/**
 * The strip at the top: what is worth doing something about now, whatever dates are chosen below. Each line says where to look.
 */
final class NeedsAttention
{
    /** A thana is pointed out from this return rate up. */
    public const RETURN_RATE = 10.0;

    /** @return list<array{text: string, tone: string, tab: ?string, url: ?string}> */
    public static function all(): array
    {
        $alerts = [];

        $waiting = Order::query()->notLegacy()->where('payment_status', WalletPayments::AWAITING)->whereNotIn('status', ['cancelled', 'returned'])->count();

        if ($waiting > 0) {
            $alerts[] = self::line(Show::plural($waiting, 'payment').' waiting to be verified', 'bad', url: OrderResource::getUrl('index', ['tableFilters' => ['payment_status' => ['value' => WalletPayments::AWAITING]]]));
        }

        foreach (array_slice(array_filter(DeliveryFigures::returnAreas(DashboardRange::last(DeliveryFigures::AREA_DAYS)), fn (array $area): bool => $area['rate'] >= self::RETURN_RATE), 0, 2) as $area) {
            $alerts[] = self::line('Return rate '.Show::percent($area['rate']).' in '.$area['area'], 'warn', tab: 'delivery');
        }

        $wanted = count(ProductFigures::wanted(100));

        if ($wanted > 0) {
            $alerts[] = self::line(Show::plural($wanted, 'popular product').' out of stock', 'warn', tab: 'products');
        }

        foreach (ProductFigures::missing(DashboardRange::last(7), 2) as $search) {
            $alerts[] = self::line('“'.$search['term'].'” searched '.$search['searches'].' times this week, nothing found', 'warn', tab: 'products');
        }

        // Saved figures of outside services: without them the shop's own lines above still show.
        foreach ([VisitFigures::alerts(...), BehaviourFigures::alerts(...), SearchFigures::alerts(...), AdFigures::alerts(...)] as $outside) {
            foreach (rescue($outside, []) as $alert) {
                $alerts[] = self::line($alert['text'], 'bad', tab: $alert['tab']);
            }
        }

        return $alerts;
    }

    /** @return array{text: string, tone: string, tab: ?string, url: ?string} */
    private static function line(string $text, string $tone, ?string $tab = null, ?string $url = null): array
    {
        return ['text' => $text, 'tone' => $tone, 'tab' => $tab, 'url' => $url];
    }
}
