<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\LabelScan;
use App\Models\Order;
use App\Models\SiteEvent;
use App\Models\SiteVisit;
use App\Models\OrderStatusEvent;
use App\Models\User;
use Carbon\Carbon;

/**
 * THE TELEMETRY PAGE (Alex 2026-12-19: "a dashboard for tracking how people use the platform"). Read-only figures from data Boxly
 * already keeps — no new tracking:
 *  - aiSearch():   people who use the AI search, by the month they first searched, and how many of them ever paid a box
 *                  (2026-12-17: half of the sign-ups since July search, few pay a box)
 *  - orderFlow():  how long orders sit in each step (order_status_events), and the unpaid invoices by age
 *  - repeat():     customers who come back: a 2nd box within 90 days of the first, and how many boxes each customer paid
 *  - warehouse():  packages scanned per week and office, and how many matched a customer by themselves
 *  - visitors():   people on boxly.mx (Alex 2026-12-19: "like Google Analytics"): per day, by source, device, country, landing page,
 *                  and how many of each source signed up (site_visits, our own page views)
 *  - acquisition() / signupFunnel() / engagement() / checkout() / features() / inactivity() / errors(): Alex's telemetry priorities
 *    (2026-12-19) — from page views, the named events (site_events) and users.first_*, joined to what the database already knows
 * A month is 'Y-m'; a figure whose window is still open says so (complete: false).
 */
class Telemetry
{
    /** @return string[] the last $n months, oldest first */
    public static function months(int $n = 12): array
    {
        $out = [];
        for ($i = $n - 1; $i >= 0; $i--) $out[] = now()->startOfMonth()->subMonths($i)->format('Y-m');
        return $out;
    }

    /** customer id → paid box times (shipping orders), oldest first; lab/staff accounts left out */
    private static ?array $paidBoxesMemo = null;

    /** Start a new build: the paid orders are read again (a long-lived worker or a test must never reuse an old read). */
    public static function fresh(): void
    {
        self::$paidBoxesMemo = null;
    }

    private static function paidBoxes(): array
    {
        // every section asks for it: read the paid orders ONCE per request
        if (self::$paidBoxesMemo !== null) return self::$paidBoxesMemo;
        $out = [];
        Order::whereNotNull('paid_at')->where(fn ($w) => $w->where('order_type', 'shipping')->orWhereNull('order_type'))
            ->whereHas('user', fn ($u) => $u->where('role', User::ROLE_CUSTOMER))
            ->orderBy('paid_at')->get(['user_id', 'paid_at'])
            ->each(function ($o) use (&$out) { $out[$o->user_id][] = Carbon::parse($o->paid_at); });
        return self::$paidBoxesMemo = $out;
    }

    private static function median(array $v): ?float
    {
        if (! $v) return null;
        sort($v);
        $n = count($v);
        return round($n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2, 1);
    }

    public static function aiSearch(array $months): array
    {
        // first search per customer (deleted chats count: they searched)
        $first = Conversation::withTrashed()->whereHas('user', fn ($u) => $u->where('role', User::ROLE_CUSTOMER)->where('email', 'not like', '%boxlylab%'))
            ->selectRaw('user_id, MIN(created_at) as first_at')->groupBy('user_id')->pluck('first_at', 'user_id');
        $boxes = self::paidBoxes();
        $rows = [];
        foreach ($months as $m) $rows[$m] = ['month' => $m, 'searchers' => 0, 'paid_box' => 0, 'paid_box_after' => 0];
        foreach ($first as $userId => $at) {
            $m = Carbon::parse($at)->format('Y-m');
            if (! isset($rows[$m])) continue;
            $rows[$m]['searchers']++;
            if (! empty($boxes[$userId])) $rows[$m]['paid_box']++;
            // a box paid AFTER their first search (they may have been customers before)
            if (collect($boxes[$userId] ?? [])->contains(fn ($t) => $t->gte(Carbon::parse($at)))) $rows[$m]['paid_box_after']++;
        }
        // sign-ups of the same months that never searched, for comparison
        $signups = User::where('role', User::ROLE_CUSTOMER)->where('created_at', '>=', Carbon::parse($months[0] . '-01'))->get(['id', 'created_at']);
        foreach ($rows as &$r) { $r['signups_no_search'] = 0; $r['signups_no_search_paid'] = 0; }
        unset($r);
        foreach ($signups as $u) {
            $m = $u->created_at->format('Y-m');
            if (! isset($rows[$m]) || isset($first[$u->id])) continue;
            $rows[$m]['signups_no_search']++;
            if (! empty($boxes[$u->id])) $rows[$m]['signups_no_search_paid']++;
        }

        return array_values($rows);
    }

    public static function orderFlow(array $months): array
    {
        // how long an order stayed in a step: the time between entering it and leaving it to the next one
        $steps = [
            'packages' => [Order::STATUS_AWAITING_PACKAGES, Order::STATUS_PACKAGES_COMPLETE], // waiting for packages
            'to_invoice' => [Order::STATUS_PACKAGES_COMPLETE, Order::STATUS_AWAITING_PAYMENT], // all in → billed
            'to_pay' => [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_PAID],                 // billed → paid
        ];
        $since = Carbon::parse($months[0] . '-01')->subMonths(3);
        $events = OrderStatusEvent::where('created_at', '>=', $since)->orderBy('id')->get(['order_id', 'from_status', 'to_status', 'created_at'])->groupBy('order_id');
        $days = [];
        foreach ($events as $list) {
            $entered = [];
            foreach ($list as $e) {
                foreach ($steps as $key => [$from, $to]) {
                    if ($e->from_status === $from && $e->to_status === $to && isset($entered[$from])) {
                        $days[$key][$e->created_at->format('Y-m')][] = $entered[$from]->diffInHours($e->created_at) / 24;
                    }
                }
                $entered[$e->to_status] = $e->created_at;
            }
        }
        $rows = [];
        foreach ($months as $m) {
            $row = ['month' => $m];
            foreach (array_keys($steps) as $key) $row[$key . '_days'] = self::median($days[$key][$m] ?? []);
            $rows[] = $row;
        }
        // unpaid invoices now, by how long they have waited
        $aging = ['0_3' => ['count' => 0, 'amount' => 0.0], '3_7' => ['count' => 0, 'amount' => 0.0], '7_plus' => ['count' => 0, 'amount' => 0.0]];
        $since = OrderStatusEvent::where('to_status', Order::STATUS_AWAITING_PAYMENT)->selectRaw('order_id, MAX(created_at) as at')->groupBy('order_id')->pluck('at', 'order_id');
        Order::where('status', Order::STATUS_AWAITING_PAYMENT)->whereNull('paid_at')->get(['id', 'box_price', 'updated_at'])
            ->each(function ($o) use (&$aging, $since) {
                $d = Carbon::parse($since[$o->id] ?? $o->updated_at)->diffInHours(now()) / 24;
                $b = $d < 3 ? '0_3' : ($d < 7 ? '3_7' : '7_plus');
                $aging[$b]['count']++;
                $aging[$b]['amount'] += (float) $o->box_price;
            });

        return ['months' => $rows, 'unpaid' => $aging];
    }

    public static function repeat(array $months): array
    {
        $boxes = self::paidBoxes();
        $rows = [];
        foreach ($months as $m) $rows[$m] = ['month' => $m, 'first_boxes' => 0, 'second_in_90d' => 0, 'complete' => Carbon::parse($m . '-01')->endOfMonth()->addDays(90)->lte(now())];
        $gaps = [];
        $dist = ['1' => 0, '2' => 0, '3_plus' => 0];
        foreach ($boxes as $times) {
            $dist[count($times) >= 3 ? '3_plus' : (string) count($times)]++;
            for ($i = 1; $i < count($times); $i++) $gaps[] = $times[$i - 1]->diffInHours($times[$i]) / 24;
            $m = $times[0]->format('Y-m');
            if (! isset($rows[$m])) continue;
            $rows[$m]['first_boxes']++;
            if (isset($times[1]) && $times[0]->diffInDays($times[1]) <= 90) $rows[$m]['second_in_90d']++;
        }

        return ['months' => array_values($rows), 'customers_by_boxes' => $dist, 'median_days_between_boxes' => self::median($gaps)];
    }

    public static function warehouse(int $weeks = 12): array
    {
        $start = now()->startOfWeek()->subWeeks($weeks - 1);
        $rows = [];
        for ($i = 0; $i < $weeks; $i++) {
            $w = $start->copy()->addWeeks($i)->format('Y-m-d');
            $rows[$w] = ['week' => $w, 'tijuana' => 0, 'san_diego' => 0, 'auto' => 0, 'total' => 0];
        }
        LabelScan::where('created_at', '>=', $start)->get(['location', 'match_status', 'created_at'])->each(function ($s) use (&$rows) {
            $w = $s->created_at->copy()->startOfWeek()->format('Y-m-d');
            if (! isset($rows[$w]) || in_array($s->match_status, LabelScan::DISMISSED, true)) return;
            $rows[$w][$s->location === 'tijuana' ? 'tijuana' : 'san_diego']++;
            $rows[$w]['total']++;
            if ($s->match_status === 'matched') $rows[$w]['auto']++; // matched by itself; manual / staff / none / ambiguous needed a person
        });

        return array_values($rows);
    }

    public static function visitors(int $days = 30): array
    {
        $since = now()->startOfDay()->subDays($days - 1);
        // staff browsing the site is not a visitor: every visitor id that ever carried a non-customer account is left out
        $staff = SiteVisit::whereNotNull('user_id')->whereIn('user_id', User::where('role', '!=', User::ROLE_CUSTOMER)->select('id'))->distinct()->pluck('visitor_id')->flip();
        $rows = SiteVisit::where('created_at', '>=', $since)->orderBy('id')
            ->get(['visitor_id', 'session_id', 'is_landing', 'path', 'source', 'device', 'os', 'browser', 'country', 'user_id', 'created_at'])
            ->reject(fn ($r) => isset($staff[$r->visitor_id]));

        $daily = [];
        for ($i = 0; $i < $days; $i++) $daily[$since->copy()->addDays($i)->format('Y-m-d')] = ['day' => $since->copy()->addDays($i)->format('Y-m-d'), 'visitors' => [], 'views' => 0];
        $first = []; // visitor → their first row in the window (source, device, country)
        $landings = [];
        $userOf = [];
        foreach ($rows as $r) {
            $d = $r->created_at->format('Y-m-d');
            if (isset($daily[$d])) { $daily[$d]['visitors'][$r->visitor_id] = true; $daily[$d]['views']++; }
            $first[$r->visitor_id] ??= $r;
            if ($r->is_landing) $landings[$r->path] = ($landings[$r->path] ?? 0) + 1;
            if ($r->user_id) $userOf[$r->visitor_id] ??= $r->user_id;
        }
        // a visitor "signed up" when the account their visits later carried was created after their first visit
        $created = User::whereIn('id', array_values($userOf))->pluck('created_at', 'id');
        $count = fn (string $key) => collect($first)->countBy(fn ($r) => $r->{$key} ?: 'unknown')->sortDesc()->all();
        $sources = [];
        foreach ($first as $vid => $r) {
            $s = $r->source;
            $sources[$s] ??= ['source' => $s, 'visitors' => 0, 'signups' => 0];
            $sources[$s]['visitors']++;
            $uid = $userOf[$vid] ?? null;
            if ($uid && isset($created[$uid]) && Carbon::parse($created[$uid])->gte($r->created_at->copy()->subMinutes(5))) $sources[$s]['signups']++;
        }
        usort($sources, fn ($a, $b) => $b['visitors'] <=> $a['visitors']);
        arsort($landings);

        return [
            'days' => $days,
            'since' => SiteVisit::min('created_at'),
            'daily' => array_values(array_map(fn ($d) => ['day' => $d['day'], 'visitors' => count($d['visitors']), 'views' => $d['views']], $daily)),
            'visitors' => count($first),
            'views' => $rows->count(),
            'sessions' => $rows->pluck('session_id')->unique()->count(),
            'sources' => array_slice($sources, 0, 12),
            'devices' => $count('device'),
            'os' => $count('os'),
            'browsers' => $count('browser'),
            'countries' => array_slice($count('country'), 0, 10, true),
            'landings' => array_slice(array_map(fn ($p, $n) => ['path' => $p, 'sessions' => $n], array_keys($landings), $landings), 0, 10),
        ];
    }

    /** staff never count: every visitor id that ever carried a non-customer account */
    private static function staffVisitors(): \Illuminate\Support\Collection
    {
        return SiteVisit::whereNotNull('user_id')->whereIn('user_id', User::where('role', '!=', User::ROLE_CUSTOMER)->select('id'))->distinct()->pluck('visitor_id')->flip();
    }

    /** By where customers first came from (users.first_source, since tracking started): sign-ups, and how many paid a box. */
    public static function acquisition(int $days = 90): array
    {
        $boxes = self::paidBoxes();
        $out = [];
        User::where('role', User::ROLE_CUSTOMER)->whereNotNull('first_source')->where('created_at', '>=', now()->subDays($days))
            ->get(['id', 'first_source'])->each(function ($u) use (&$out, $boxes) {
                $s = $u->first_source;
                $out[$s] ??= ['source' => $s, 'signups' => 0, 'paid_box' => 0];
                $out[$s]['signups']++;
                if (! empty($boxes[$u->id])) $out[$s]['paid_box']++;
            });
        usort($out, fn ($a, $b) => $b['signups'] <=> $a['signups']);
        $untracked = User::where('role', User::ROLE_CUSTOMER)->whereNull('first_source')->where('created_at', '>=', now()->subDays($days))->count();

        return ['days' => $days, 'sources' => array_values($out), 'untracked_signups' => $untracked];
    }

    /** The sign-up path over the last $days: visitors → saw /register → started → sent → accounts → first box. */
    public static function signupFunnel(int $days = 30): array
    {
        $since = now()->subDays($days);
        $staff = self::staffVisitors();
        $visitors = SiteVisit::where('created_at', '>=', $since)->distinct()->pluck('visitor_id')->reject(fn ($v) => isset($staff[$v]))->count();
        $sawRegister = SiteVisit::where('created_at', '>=', $since)->where('path', 'like', '/register%')->distinct()->pluck('visitor_id')->count();
        $ev = fn (string $n) => SiteEvent::where('name', $n)->where('created_at', '>=', $since)->distinct()->pluck('visitor_id')->count();
        $failed = SiteEvent::where('name', 'signup_failed')->where('created_at', '>=', $since)->get(['props'])
            ->flatMap(fn ($e) => (array) ($e->props['fields'] ?? ['network']))->countBy()->sortDesc()->take(6)->all();
        $accounts = User::where('role', User::ROLE_CUSTOMER)->where('created_at', '>=', $since)->get(['id']);
        $boxes = self::paidBoxes();

        return [
            'days' => $days,
            'visitors' => $visitors,
            'saw_register' => $sawRegister,
            'started' => $ev('signup_started'),
            'submitted' => $ev('signup_submitted'),
            'google' => $ev('signup_google'),
            'failed' => $ev('signup_failed'),
            'failed_fields' => $failed,
            'accounts' => $accounts->count(),
            'paid_box' => $accounts->filter(fn ($u) => ! empty($boxes[$u->id]))->count(),
        ];
    }

    /** Logged-in customers using their account (/app pages): active in 7 and 30 days, sessions each, the sections they open. */
    public static function engagement(): array
    {
        $rows = SiteVisit::where('created_at', '>=', now()->subDays(30))->where('path', 'like', '/app%')->whereNotNull('user_id')
            ->whereIn('user_id', User::where('role', User::ROLE_CUSTOMER)->select('id'))->get(['user_id', 'session_id', 'path', 'created_at']);
        $week = $rows->where('created_at', '>=', now()->subDays(7));
        $sections = $rows->groupBy(fn ($r) => implode('/', array_slice(explode('/', trim($r->path, '/')), 0, 2)) ?: 'app')
            ->map(fn ($g) => $g->pluck('user_id')->unique()->count())->sortDesc()->take(8)->all();
        $perUser = $rows->groupBy('user_id')->map(fn ($g) => $g->pluck('session_id')->unique()->count())->values()->all();

        return ['active_7d' => $week->pluck('user_id')->unique()->count(), 'active_30d' => $rows->pluck('user_id')->unique()->count(),
            'median_sessions_30d' => self::median($perUser), 'sections' => $sections];
    }

    /** Paying, last $days: who opened a payment link (pay_clicked) against what was actually paid. */
    public static function checkout(int $days = 30): array
    {
        $since = now()->subDays($days);
        $clicks = SiteEvent::where('name', 'pay_clicked')->where('created_at', '>=', $since)->get(['visitor_id', 'user_id']);

        return [
            'days' => $days,
            'pay_clicks' => $clicks->count(),
            'pay_clickers' => $clicks->pluck('visitor_id')->unique()->count(),
            'boxes_paid' => Order::where('paid_at', '>=', $since)->where(fn ($w) => $w->where('order_type', 'shipping')->orWhereNull('order_type'))->count(),
            'purchases_paid' => \App\Models\PurchaseRequest::where('paid_at', '>=', $since)->count(),
            'invoices_open' => Order::where('status', Order::STATUS_AWAITING_PAYMENT)->whereNull('paid_at')->count(),
        ];
    }

    /** Features, last $days: people who used each (named events + what the database records). */
    public static function features(int $days = 30): array
    {
        $since = now()->subDays($days);
        $ev = fn (string $n) => ['uses' => SiteEvent::where('name', $n)->where('created_at', '>=', $since)->count(),
            'people' => SiteEvent::where('name', $n)->where('created_at', '>=', $since)->distinct()->pluck('visitor_id')->count()];
        $chats = Conversation::withTrashed()->where('created_at', '>=', $since)->whereHas('user', fn ($u) => $u->where('role', User::ROLE_CUSTOMER)->where('email', 'not like', '%boxlylab%'));

        // the signed-in home's doors (Alex 2026-12-22): clicks and people per door
        $home = SiteEvent::where('name', 'home_click')->where('created_at', '>=', $since)->get(['visitor_id', 'props'])
            ->groupBy(fn ($e) => (string) ($e->props['door'] ?? '?'))
            ->map(fn ($g) => ['uses' => $g->count(), 'people' => $g->pluck('visitor_id')->unique()->count()])->sortByDesc('uses')->all();

        // the tutorial videos: opened (people, opens, by page) and how long they stayed open (median seconds, closed ones)
        $opened = SiteEvent::where('name', 'tutorial_opened')->where('created_at', '>=', $since)->get(['visitor_id', 'path']);
        $secs = SiteEvent::where('name', 'tutorial_closed')->where('created_at', '>=', $since)->get(['props'])->map(fn ($e) => $e->props['seconds'] ?? null)->filter(fn ($v) => is_numeric($v))->values()->all();
        $tutorial = ['uses' => $opened->count(), 'people' => $opened->pluck('visitor_id')->unique()->count(),
            'median_seconds' => self::median($secs), 'watched_30s' => count(array_filter($secs, fn ($v) => $v >= 30)), 'closed' => count($secs),
            'pages' => $opened->countBy('path')->sortDesc()->all()];

        // WHERE PEOPLE GO FROM THE HOME (Alex 2026-12-22: "how people navigate from here … or if they get stuck"): for each home view
        // in a session, the next page of that session — or nothing (the session ended on the home)
        $next = []; $ended = 0; $homeViews = 0;
        SiteVisit::where('created_at', '>=', $since)->whereNotNull('user_id')->orderBy('id')->get(['session_id', 'path'])->groupBy('session_id')
            ->each(function ($views) use (&$next, &$ended, &$homeViews) {
                $paths = $views->pluck('path')->values();
                foreach ($paths as $i => $p) {
                    if (! in_array($p, ['/app', '/app/'], true)) continue;
                    $homeViews++;
                    $to = $paths[$i + 1] ?? null;
                    if ($to === null) { $ended++; continue; }
                    $key = preg_replace('#/\d+$#', '/{id}', $to);
                    $next[$key] = ($next[$key] ?? 0) + 1;
                }
            });
        arsort($next);

        return [
            'days' => $days,
            'home' => $home,
            'from_home' => ['home_views' => $homeViews, 'ended_on_home' => $ended, 'next' => array_slice($next, 0, 10, true)],
            'tutorial' => $tutorial,
            'estimator' => $ev('estimate_made'),
            'whatsapp' => $ev('whatsapp_clicked'),
            'ai_search' => ['uses' => (clone $chats)->count(), 'people' => (clone $chats)->distinct()->pluck('user_id')->count()],
            'quote_requests' => ['uses' => \App\Models\PurchaseRequest::where('created_at', '>=', $since)->count(),
                'people' => \App\Models\PurchaseRequest::where('created_at', '>=', $since)->distinct()->pluck('user_id')->count()],
        ];
    }

    /** Customers who have paid a box: buying (a box in 60 days), visiting without buying (seen in 30 days), or gone. */
    public static function inactivity(): array
    {
        $boxes = self::paidBoxes();
        $seen = SiteVisit::where('created_at', '>=', now()->subDays(30))->whereNotNull('user_id')->distinct()->pluck('user_id')->flip();
        $out = ['buying' => 0, 'visiting' => 0, 'gone' => 0, 'reactivated_30d' => 0];
        foreach ($boxes as $uid => $times) {
            $last = end($times);
            if ($last->gte(now()->subDays(60))) $out['buying']++;
            elseif (isset($seen[$uid])) $out['visiting']++;
            else $out['gone']++;
            // came back: a box in the last 30 days after 90+ days without one
            $n = count($times);
            if ($n >= 2 && $times[$n - 1]->gte(now()->subDays(30)) && $times[$n - 2]->diffInDays($times[$n - 1]) > 90) $out['reactivated_30d']++;
        }
        $out['tracking_since'] = SiteVisit::min('created_at');

        return $out;
    }

    /** Page errors (js_error) and load times (page_perf) over the last $days. */
    public static function errors(int $days = 14): array
    {
        $since = now()->subDays($days);
        $errs = SiteEvent::where('name', 'js_error')->where('created_at', '>=', $since)->get(['visitor_id', 'path', 'props', 'created_at']);
        $top = $errs->groupBy(fn ($e) => mb_substr((string) ($e->props['message'] ?? '?'), 0, 120))
            ->map(fn ($g, $m) => ['message' => $m, 'count' => $g->count(), 'people' => $g->pluck('visitor_id')->unique()->count(), 'path' => $g->last()->path, 'last' => $g->last()->created_at->toIso8601String()])
            ->sortByDesc('count')->take(8)->values()->all();
        $perf = SiteEvent::where('name', 'page_perf')->where('created_at', '>=', $since)->get(['device', 'props'])->groupBy('device')
            ->map(fn ($g) => ['median_load_ms' => self::median($g->map(fn ($e) => $e->props['load_ms'] ?? null)->filter()->values()->all()),
                'median_ttfb_ms' => self::median($g->map(fn ($e) => $e->props['ttfb_ms'] ?? null)->filter()->values()->all()), 'pages' => $g->count()])->all();

        return ['days' => $days, 'errors' => $errs->count(), 'people_with_errors' => $errs->pluck('visitor_id')->unique()->count(), 'top' => $top, 'perf' => $perf];
    }

    /**
     * META ADS (click-to-message): per ad over the last $days — spend, impressions, clicks, conversations (Suite's insights), the
     * people who wrote from it that are Boxly accounts (by phone or email), how many of them signed up after writing, and how many
     * paid a box after writing.
     */
    public static function metaAds(int $days = 90): array
    {
        $since = now()->subDays($days)->toDateString();
        $ads = [];
        foreach (\Illuminate\Support\Facades\DB::table('meta_ad_insights')->where('date', '>=', $since)->orderBy('date')->get() as $r) {
            $a = &$ads[$r->ad_id];
            $a ??= ['ad_id' => $r->ad_id, 'spend' => 0.0, 'impressions' => 0, 'clicks' => 0, 'conversations' => 0, 'leads' => 0, 'accounts' => 0, 'signups' => 0, 'paid_box' => 0];
            $a['ad_name'] = $r->ad_name; $a['campaign_name'] = $r->campaign_name;
            $a['spend'] += (float) $r->spend_mxn; $a['impressions'] += $r->impressions; $a['clicks'] += $r->clicks; $a['conversations'] += $r->conversations_started;
            unset($a);
        }
        $refs = \Illuminate\Support\Facades\DB::table('meta_ad_referrals')->where('first_message_at', '>=', $since)->get();
        $byPhone = User::where('role', User::ROLE_CUSTOMER)->whereIn('phone', $refs->pluck('phone_e164')->filter()->unique())->get(['id', 'phone', 'created_at'])->keyBy('phone');
        $byEmail = User::where('role', User::ROLE_CUSTOMER)->whereIn('email', $refs->pluck('email')->filter()->unique())->get(['id', 'email', 'created_at'])->keyBy(fn ($u) => mb_strtolower($u->email));
        $boxes = self::paidBoxes();
        // the account that a bot link's visits carried (sc = Suite contact id): ties a lead to its account when the phone differs
        $bySc = SiteVisit::whereIn('suite_contact', $refs->pluck('suite_contact_id')->filter()->unique())->whereNotNull('user_id')->pluck('user_id', 'suite_contact');
        $scUsers = User::where('role', User::ROLE_CUSTOMER)->whereIn('id', $bySc->values())->get(['id', 'created_at'])->keyBy('id');
        foreach ($refs as $r) {
            $a = &$ads[$r->ad_id];
            $a ??= ['ad_id' => $r->ad_id, 'ad_name' => $r->ad_name, 'campaign_name' => $r->campaign_name, 'spend' => 0.0, 'impressions' => 0, 'clicks' => 0, 'conversations' => 0, 'leads' => 0, 'accounts' => 0, 'signups' => 0, 'paid_box' => 0];
            $a['leads']++;
            $u = ($r->phone_e164 ? $byPhone[$r->phone_e164] ?? null : null) ?? ($r->email ? $byEmail[$r->email] ?? null : null)
                ?? (! empty($r->suite_contact_id) && isset($bySc[$r->suite_contact_id]) ? $scUsers[$bySc[$r->suite_contact_id]] ?? null : null);
            // Messenger: the profile name, only when exactly one customer is a sure match (the label scanner's rule)
            if (! $u && ! $r->phone_e164 && ! $r->email && ! empty($r->contact_name)) {
                $m = \App\Services\CustomerNameMatch::labelMatch($r->contact_name);
                if ($m['status'] === 'matched' && $m['user_id']) $u = User::where('role', User::ROLE_CUSTOMER)->find($m['user_id'], ['id', 'created_at']);
            }
            if ($u) {
                $at = Carbon::parse($r->first_message_at);
                $a['accounts']++;
                if ($u->created_at->gte($at->copy()->subHour())) $a['signups']++;
                if (collect($boxes[$u->id] ?? [])->contains(fn ($t) => $t->gte($at))) $a['paid_box']++;
            }
            unset($a);
        }
        $ads = array_values($ads);
        usort($ads, fn ($x, $y) => $y['spend'] <=> $x['spend']);

        return ['days' => $days, 'ads' => $ads, 'referrals_since' => \Illuminate\Support\Facades\DB::table('meta_ad_referrals')->min('first_message_at')];
    }

    /**
     * THE BOX ESTIMATOR (Alex 2026-12-19: "see what they use it for and what it responds, to see if it is doing its job right"):
     * each estimate_made event carries what the person wrote, the items the estimator understood, the box it recommended and
     * whether it failed. Here: uses, failures, the boxes recommended, whether estimator users signed up / paid a box afterwards,
     * and the last answers to read one by one.
     */
    public static function estimator(int $days = 30): array
    {
        $since = now()->subDays($days);
        $staff = self::staffVisitors();
        $ev = SiteEvent::where('name', 'estimate_made')->where('created_at', '>=', $since)->orderByDesc('id')->get()
            ->reject(fn ($e) => isset($staff[$e->visitor_id]));
        $ok = $ev->filter(fn ($e) => empty($e->props['error']));
        // did they sign up / pay after their first estimate? the account their visits carried
        $first = $ev->groupBy('visitor_id')->map(fn ($g) => $g->min('created_at'));
        $userOf = SiteVisit::whereIn('visitor_id', $first->keys())->whereNotNull('user_id')->pluck('user_id', 'visitor_id');
        $users = User::whereIn('id', $userOf->values())->where('role', User::ROLE_CUSTOMER)->get(['id', 'created_at'])->keyBy('id');
        $boxes = self::paidBoxes();
        $signedUp = 0; $paid = 0;
        foreach ($first as $vid => $at) {
            $u = $users[$userOf[$vid] ?? 0] ?? null;
            if (! $u) continue;
            if ($u->created_at->gte($at)) $signedUp++;
            if (collect($boxes[$u->id] ?? [])->contains(fn ($t) => $t->gte($at))) $paid++;
        }

        return [
            'days' => $days,
            'uses' => $ev->count(),
            'people' => $first->count(),
            'failed' => $ev->count() - $ok->count(),
            'boxes' => $ok->countBy(fn ($e) => ($e->props['boxes'] ?? 1) > 1 ? ($e->props['boxes'] . '× ' . ($e->props['box'] ?? '?')) : ($e->props['box'] ?? '?'))->sortDesc()->all(),
            'signed_up_after' => $signedUp,
            'paid_box_after' => $paid,
            'recent' => $ev->take(40)->map(fn ($e) => [
                'at' => $e->created_at->toIso8601String(), 'path' => $e->path, 'device' => $e->device,
                'text' => $e->props['text'] ?? null, 'items' => $e->props['items'] ?? [], 'box' => $e->props['box'] ?? null,
                'boxes' => $e->props['boxes'] ?? null, 'pct' => $e->props['pct'] ?? null, 'kg' => $e->props['kg'] ?? null,
                'source' => $e->props['source'] ?? null, 'error' => $e->props['error'] ?? null,
            ])->values()->all(),
        ];
    }
}
