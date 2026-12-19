<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\LabelScan;
use App\Models\Order;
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
    private static function paidBoxes(): array
    {
        $out = [];
        Order::whereNotNull('paid_at')->where(fn ($w) => $w->where('order_type', 'shipping')->orWhereNull('order_type'))
            ->whereHas('user', fn ($u) => $u->where('role', User::ROLE_CUSTOMER))
            ->orderBy('paid_at')->get(['user_id', 'paid_at'])
            ->each(function ($o) use (&$out) { $out[$o->user_id][] = Carbon::parse($o->paid_at); });
        return $out;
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
}
