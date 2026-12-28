<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Dashboard\ShopCounts;
use App\Support\Landing\LandingStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ShopEventController extends Controller
{
    /**
     * The storefront says a product was looked at, put in a cart, or that something was searched for. It adds one to a daily total and keeps nothing about
     * the visitor. Best effort, like the checkout-session report: when the database is busy it is dropped rather than holding a PHP worker.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', ShopCounts::EVENTS)],
            'product_id' => ['required_unless:type,'.ShopCounts::SEARCH, 'integer', 'min:1'],
            'term' => ['required_if:type,'.ShopCounts::SEARCH, 'string', 'max:200'],
            'results' => ['nullable', 'integer', 'min:0'],
        ]);

        if (LandingStats::looksLikeBot($request->userAgent())) {
            return response()->json(null, 204);
        }

        try {
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::statement('PRAGMA busy_timeout = '.CheckoutSessionController::BUSY_TIMEOUT_MS);
            }

            $data['type'] === ShopCounts::SEARCH
                ? ShopCounts::search($data['term'], ($data['results'] ?? null) === 0)
                : ShopCounts::product((int) $data['product_id'], $data['type']);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(null, 204);
    }
}
