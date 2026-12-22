<?php

namespace App\Http\Controllers;

use App\Models\SiteEvent;
use Illuminate\Http\Request;

/**
 * POST /track/event — one named moment on boxly.mx, sent by the site's server route like a page view. Only the names below are
 * kept (a fixed list: telemetry answers questions the database cannot, it does not collect everything). Always 204.
 */
class SiteEventController extends Controller
{
    public const NAMES = [
        'signup_started',   // the sign-up form's first step done
        'signup_submitted', // the form sent
        'signup_failed',    // the API refused it (props.fields: which fields) or the network failed
        'signup_google',    // "Continuar con Google" pressed
        'pay_clicked',      // a payment link opened (Stripe invoice / checkout)
        'whatsapp_clicked', // a WhatsApp link opened
        'estimate_made',    // the box estimator answered: props.text (what they wrote), items, box, boxes, pct, kg, source — or props.error
        'js_error',         // an error in the page (props.message, props.source)
        'page_perf',        // how long the first page took to load (props.load_ms, props.ttfb_ms)
        'tutorial_opened',  // a tutorial video opened (props.loom)
        'tutorial_closed',  // …and closed: props.seconds it stayed open
        'home_click',       // a door on the signed-in home (props.door: create | ai_search | personal_shopping | orders | address_copy | casillero | pricing)
    ];

    public function store(Request $request)
    {
        $v = $request->validate([
            'name' => 'required|string|max:40',
            'visitor_id' => 'required|string|max:40',
            'session_id' => 'nullable|string|max:40',
            'path' => 'nullable|string|max:1000',
            'props' => 'nullable|array|max:8',
            'ua' => 'nullable|string|max:600',
            'user_id' => 'nullable|integer',
        ]);
        $ua = (string) ($v['ua'] ?? '');
        if (! in_array($v['name'], self::NAMES, true) || $ua === '' || preg_match(SiteVisitController::BOT, $ua)) return response()->noContent();
        // small values only: a number, a short text, a short list of short texts
        $props = [];
        foreach (($v['props'] ?? []) as $k => $val) {
            if (! is_string($k) || ! preg_match('/^[a-z_]{1,30}$/', $k)) continue;
            if (is_int($val) || is_float($val)) $props[$k] = round($val, 2);
            elseif (is_string($val)) $props[$k] = mb_substr($val, 0, 300);
            elseif (is_array($val)) $props[$k] = array_slice(array_map(fn ($x) => mb_substr((string) $x, 0, 40), array_filter($val, 'is_scalar')), 0, 10);
        }
        SiteEvent::create([
            'name' => $v['name'],
            'visitor_id' => $v['visitor_id'],
            'session_id' => $v['session_id'] ?? null,
            'user_id' => $v['user_id'] ?? null,
            'path' => isset($v['path']) ? mb_substr(strtok($v['path'], '?') ?: '/', 0, 255) : null,
            'device' => SiteVisitController::device($ua),
            'props' => $props ?: null,
            'created_at' => now(),
        ]);

        return response()->noContent();
    }
}
