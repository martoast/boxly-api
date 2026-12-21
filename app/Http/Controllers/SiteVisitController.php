<?php

namespace App\Http\Controllers;

use App\Models\SiteVisit;
use Illuminate\Http\Request;

/**
 * POST /track/visit — one page view on boxly.mx, sent by the site's own server route (server/api/track.post.ts), which adds the
 * visitor's country and passes the browser's user agent. Bots are dropped; only device / OS / browser are kept from the agent.
 * Always 204: a page view never fails a page.
 */
class SiteVisitController extends Controller
{
    public const BOT = '/bot|crawl|spider|slurp|headless|lighthouse|preview|facebookexternalhit|whatsapp\/|curl|wget|python|axios|node-fetch|monitor|pingdom/i';

    public function store(Request $request)
    {
        $v = $request->validate([
            'visitor_id' => 'required|string|max:40',
            'session_id' => 'required|string|max:40',
            'is_landing' => 'nullable|boolean',
            'path' => 'required|string|max:1000',
            'referrer' => 'nullable|string|max:1000',
            'utm_source' => 'nullable|string|max:200',
            'utm_medium' => 'nullable|string|max:200',
            'utm_campaign' => 'nullable|string|max:200',
            'utm_content' => 'nullable|string|max:200',
            'utm_term' => 'nullable|string|max:200',
            'sc' => 'nullable|string|max:40',
            'click' => 'nullable|string|in:fbclid,gclid,ttclid',
            'ua' => 'nullable|string|max:600',
            'country' => 'nullable|string|max:2',
            'region' => 'nullable|string|max:60',
            'user_id' => 'nullable|integer',
        ]);
        $ua = (string) ($v['ua'] ?? '');
        if ($ua === '' || preg_match(self::BOT, $ua)) return response()->noContent();

        $refHost = self::host($v['referrer'] ?? null);
        if ($refHost && preg_match('/(^|\.)boxly\.mx$/', $refHost)) $refHost = null; // moving inside the site
        SiteVisit::create([
            'visitor_id' => $v['visitor_id'],
            'session_id' => $v['session_id'],
            'is_landing' => (bool) ($v['is_landing'] ?? false),
            'path' => mb_substr(strtok($v['path'], '?') ?: '/', 0, 255),
            'referrer_host' => $refHost ? mb_substr($refHost, 0, 120) : null,
            'utm_source' => self::cut($v['utm_source'] ?? null, 80),
            'utm_medium' => self::cut($v['utm_medium'] ?? null, 80),
            'utm_campaign' => self::cut($v['utm_campaign'] ?? null, 120),
            'utm_content' => self::cut($v['utm_content'] ?? null, 80),
            'utm_term' => self::cut($v['utm_term'] ?? null, 120),
            'suite_contact' => isset($v['sc']) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $v['sc']) ? $v['sc'] : null,
            // a link Suite's lead bot sent (utm_medium=bot): "whatsapp_bot" / "messenger_bot", not the channel itself
            'source' => self::source($v['utm_source'] ?? null, $refHost, $v['click'] ?? null) . (self::cut($v['utm_medium'] ?? null, 20) === 'bot' ? '_bot' : ''),
            'device' => self::device($ua),
            'os' => self::os($ua),
            'browser' => self::browser($ua),
            'country' => isset($v['country']) ? strtoupper($v['country']) : null,
            'region' => $v['region'] ?? null,
            'user_id' => $v['user_id'] ?? null,
            'created_at' => now(),
        ]);
        if (! empty($v['user_id'])) self::firstTouch((int) $v['user_id'], $v['visitor_id']);

        return response()->noContent();
    }

    private static function cut(?string $s, int $n): ?string
    {
        $s = trim((string) $s);
        return $s === '' ? null : mb_substr(mb_strtolower($s), 0, $n);
    }

    private static function host(?string $url): ?string
    {
        $h = $url ? parse_url($url, PHP_URL_HOST) : null;
        return $h ? preg_replace('/^www\./', '', mb_strtolower($h)) : null;
    }

    /** Where the visit came from, grouped for the admin: the utm tag first, then the ad click id, then the referring site. */
    public static function source(?string $utm, ?string $refHost, ?string $click): string
    {
        $map = [
            'facebook' => '/^(fb|facebook|meta)|facebook\.com$|fb\.me$/',
            'instagram' => '/^(ig|instagram)|instagram\.com$/',
            'tiktok' => '/tiktok/',
            'google' => '/^google|(^|\.)google\.[a-z.]+$|googleadservices/',
            'whatsapp' => '/whatsapp|^wa\.me$|^wa$/',
            'messenger' => '/^messenger|(^|\.)m\.me$|messenger\.com$/',
            'email' => '/^(email|e-mail|newsletter|mail|mailgun|campaign)|mail\.|outlook\.|gmail/',
            'youtube' => '/youtube|youtu\.be/',
            'chatgpt' => '/chatgpt|openai/',
            'bing' => '/bing\.com$|^bing/',
        ];
        foreach ([mb_strtolower(trim((string) $utm)), $click === 'fbclid' ? 'facebook' : ($click === 'gclid' ? 'google' : ($click === 'ttclid' ? 'tiktok' : '')), (string) $refHost] as $s) {
            if ($s === '') continue;
            foreach ($map as $name => $re) if (preg_match($re, $s)) return $name;
        }
        if ($utm) return mb_substr(mb_strtolower(trim($utm)), 0, 40);
        return $refHost ? mb_substr($refHost, 0, 40) : 'direct';
    }

    public static function device(string $ua): string
    {
        if (preg_match('/iPad|Tablet|PlayBook|Silk|(Android(?!.*Mobile))/i', $ua)) return 'tablet';
        return preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $ua) ? 'mobile' : 'desktop';
    }

    private static function os(string $ua): ?string
    {
        foreach (['iOS' => '/iPhone|iPad|iPod/', 'Android' => '/Android/', 'Windows' => '/Windows/', 'macOS' => '/Mac OS X|Macintosh/', 'Linux' => '/Linux/'] as $n => $re) {
            if (preg_match($re, $ua)) return $n;
        }
        return null;
    }

    private static function browser(string $ua): ?string
    {
        foreach (['Instagram' => '/Instagram/', 'Facebook' => '/FBAN|FBAV/', 'TikTok' => '/TikTok|musical_ly/', 'Edge' => '/Edg\//', 'Samsung' => '/SamsungBrowser/',
            'Chrome' => '/Chrome|CriOS/', 'Firefox' => '/Firefox|FxiOS/', 'Safari' => '/Safari/'] as $n => $re) {
            if (preg_match($re, $ua)) return $n;
        }
        return null;
    }

    /**
     * WHERE A CUSTOMER FIRST CAME FROM: the first time a new account (created in the last 2 days) is seen on a browser, that
     * browser's first page view is written on the account (first_source, first_campaign, first_landing, first_seen_at) — whatever
     * way they signed up (form, Google). Once only: never overwritten.
     */
    public static function firstTouch(int $userId, string $visitorId): void
    {
        $first = SiteVisit::where('visitor_id', $visitorId)->orderBy('id')->first(['source', 'utm_campaign', 'path', 'created_at']);
        if (! $first) return;
        \App\Models\User::whereKey($userId)->whereNull('first_source')->where('role', \App\Models\User::ROLE_CUSTOMER)
            ->where('created_at', '>=', now()->subDays(2))
            ->update(['first_source' => $first->source, 'first_campaign' => $first->utm_campaign, 'first_landing' => $first->path, 'first_seen_at' => $first->created_at]);
    }
}
