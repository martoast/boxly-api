<?php

namespace App\Http\Controllers;

use App\Services\Telemetry;
use Illuminate\Support\Facades\Cache;

/**
 * GET /admin/telemetry — the Telemetry page's figures (App\Services\Telemetry), always from the cache: the scheduler rebuilds them
 * every 10 minutes (routes/console.php, boxly:telemetry-cache), so the page never waits for the build (~8 s). Alex 2026-12-22: "takes
 * forever to load". (Cache::flexible's after-the-response rebuild did not help: `artisan serve` sends the response only after it.)
 */
class AdminTelemetryController extends Controller
{
    public const KEY = 'admin-telemetry-v2';

    public function index()
    {
        // only the very first time (an empty cache) does a request build them itself
        $data = Cache::get(self::KEY) ?? self::refresh();

        return response()->json(['success' => true, 'data' => $data]);
    }

    /** Build the figures and keep them (a day at most: the scheduler replaces them every 10 minutes). */
    public static function refresh(): array
    {
        Telemetry::fresh();
        $months = Telemetry::months(12);
        $data = [
            'ai_search' => Telemetry::aiSearch($months),
            'order_flow' => Telemetry::orderFlow($months),
            'repeat' => Telemetry::repeat($months),
            'warehouse' => Telemetry::warehouse(12),
            'visitors' => Telemetry::visitors(30),
            'acquisition' => Telemetry::acquisition(90),
            'signup_funnel' => Telemetry::signupFunnel(30),
            'engagement' => Telemetry::engagement(),
            'checkout' => Telemetry::checkout(30),
            'features' => Telemetry::features(30),
            'inactivity' => Telemetry::inactivity(),
            'errors' => Telemetry::errors(14),
            'meta_ads' => Telemetry::metaAds(90),
            'estimator' => Telemetry::estimator(30),
            'generated_at' => now()->toIso8601String(),
        ];
        Cache::put(self::KEY, $data, 86400);

        return $data;
    }
}
