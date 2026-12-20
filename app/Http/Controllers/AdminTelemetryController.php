<?php

namespace App\Http\Controllers;

use App\Services\Telemetry;
use Illuminate\Support\Facades\Cache;

/** GET /admin/telemetry — the Telemetry page's figures (App\Services\Telemetry), cached 10 minutes. */
class AdminTelemetryController extends Controller
{
    public function index()
    {
        $data = Cache::remember('admin-telemetry', 600, function () {
            $months = Telemetry::months(12);
            return [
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
        });

        return response()->json(['success' => true, 'data' => $data]);
    }
}
