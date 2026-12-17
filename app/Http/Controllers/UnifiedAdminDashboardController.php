<?php

namespace App\Http\Controllers;

use App\Models\BusinessExpense;
use App\Models\MonthlyManualMetric;
use App\Models\Order;
use App\Models\OrderBox;
use App\Models\OrderItem;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class UnifiedAdminDashboardController extends Controller
{
    /**
     * Get comprehensive admin dashboard data
     * Supports different time periods: current, month, year, all
     * 
     * Query params:
     * - period: current (default) | month | year | all
     * - year: 2025 (defaults to current year)
     * - month: 1-12 (required if period=month)
     */
    public function index(Request $request)
    {
        $request->validate([
            'period' => 'nullable|in:current,month,year,all',
            'year' => 'nullable|integer|min:2020|max:2100',
            'month' => 'nullable|integer|min:1|max:12',
        ]);

        $period = $request->get('period', 'current');
        $year = $request->get('year', now()->year);
        $month = $request->get('month', now()->month);

        // Validate month is required for period=month
        if ($period === 'month' && !$request->has('month')) {
            return response()->json([
                'success' => false,
                'message' => 'Month is required when period is "month"'
            ], 400);
        }

        // Build date ranges based on period
        $dateRanges = $this->buildDateRanges($period, $year, $month);

        $data = [
            'period' => [
                'type' => $period,
                'year' => $year,
                'month' => $period === 'month' ? $month : null,
                'month_name' => $period === 'month' ? Carbon::create($year, $month, 1)->format('F') : null,
                'start_date' => $dateRanges['start'],
                'end_date' => $dateRanges['end'],
            ],
            'overview' => $this->getOverview($dateRanges, $period),
            'orders' => $this->getOrdersData($dateRanges),
            'packages' => $this->getPackagesData($dateRanges),
            'financial' => $this->getFinancialData($dateRanges, $year, $month),
            'box_distribution' => $this->getBoxDistribution($dateRanges, $year, $month, $period),
            'activity' => [
                'today' => $this->getTodayActivity(),
                'this_week' => $this->getWeekActivity(),
            ],
            'urgent_attention' => $this->getUrgentItems(),
            'performance' => $this->getPerformanceMetrics(),
        ];

        return response()->json([
            'success' => true,
            'data' => $data,
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * All-time monthly trajectory for the dashboard charts.
     *
     * Returns one bucket per month from the first month of real activity to
     * now, each holding revenue / expenses / profit / founders_draw (personal
     * expenses) / retained (profit − founders_draw: what the business kept) /
     * new + cumulative customers / sales count / orders count. Mirrors the same computation as
     * getFinancialData() and respects per-month MonthlyManualMetric overrides
     * (financial + orders) so the charts never contradict the headline cards.
     *
     * GET /admin/dashboard/time-series
     */
    public function timeSeries(Request $request)
    {
        $fx = 18.0; // fixed USD->MXN, same as getFinancialData()

        // --- Grouped aggregations (one query per metric, keyed by 'Y-m') ---
        // Revenue from fully-paid orders, by paid_at month.
        $paidOrders = Order::whereNotNull('paid_at')
            ->selectRaw("DATE_FORMAT(paid_at, '%Y-%m') as ym, SUM(COALESCE(amount_paid, deposit_amount, 0)) as total, COUNT(*) as cnt")
            ->groupBy('ym')->get()->keyBy('ym');

        // Deposit revenue on orders not yet fully paid, by deposit_paid_at month.
        $depositRev = Order::whereNotNull('deposit_paid_at')->whereNull('paid_at')
            ->selectRaw("DATE_FORMAT(deposit_paid_at, '%Y-%m') as ym, SUM(deposit_amount) as total")
            ->groupBy('ym')->get()->keyBy('ym');

        // PR service fees by PAYMENT month, split by currency.
        $prFees = PurchaseRequest::whereIn('status', ['paid', 'purchased'])
            ->selectRaw("DATE_FORMAT(".self::PR_FEE_DATE.", '%Y-%m') as ym, currency, SUM(processing_fee) as total")
            ->groupBy('ym', 'currency')->get();
        $prFeesByMonth = [];
        foreach ($prFees as $row) {
            $prFeesByMonth[$row->ym] = ($prFeesByMonth[$row->ym] ?? 0)
                + ($row->currency === 'usd' ? $row->total * $fx : $row->total);
        }

        // Sales = count of paid/purchased PRs by created_at month.
        $salesCount = PurchaseRequest::whereIn('status', ['paid', 'purchased'])
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as ym, COUNT(*) as cnt")
            ->groupBy('ym')->get()->keyBy('ym');

        // Expenses by expense_date month (business only — profit excludes personal).
        $expenses = BusinessExpense::business()->selectRaw("DATE_FORMAT(expense_date, '%Y-%m') as ym, SUM(amount) as total")
            ->groupBy('ym')->get()->keyBy('ym');

        // Founders' draw = personal expenses by month (never in profit; subtracted for retained capital).
        $personal = BusinessExpense::personal()->selectRaw("DATE_FORMAT(expense_date, '%Y-%m') as ym, SUM(amount) as total")
            ->groupBy('ym')->get()->keyBy('ym');

        // Ad spend (business 'ads' expenses) by month — against new customers on the ad-spend chart.
        $adSpend = BusinessExpense::business()->where('category', 'ads')->selectRaw("DATE_FORMAT(expense_date, '%Y-%m') as ym, SUM(amount) as total")
            ->groupBy('ym')->get()->keyBy('ym');

        // New customers by created_at month.
        $newCustomers = User::where('role', 'customer')
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as ym, COUNT(*) as cnt")
            ->groupBy('ym')->get()->keyBy('ym');

        // SIGN-UP → FIRST PAID BOX (Alex 2026-12-17: "this is key"): per sign-up month, how many paid their first box (a shipping
        // order with paid_at) within 60 days of signing up, and the days it took. A month's 60 days close 60 days after its end.
        $activation = [];
        $firstBoxes = DB::table('users as u')
            ->leftJoin('orders as o', fn ($j) => $j->on('o.user_id', '=', 'u.id')->whereNotNull('o.paid_at')
                ->where(fn ($w) => $w->where('o.order_type', 'shipping')->orWhereNull('o.order_type')))
            ->where('u.role', 'customer')
            ->groupBy('u.id', 'u.created_at')
            ->select('u.created_at', DB::raw('MIN(o.paid_at) as first_paid'))
            ->get();
        foreach ($firstBoxes as $row) {
            if (! $row->first_paid) continue;
            $days = max(0, Carbon::parse($row->created_at)->diffInDays(Carbon::parse($row->first_paid), false));
            if ($days <= 60) $activation[Carbon::parse($row->created_at)->format('Y-m')][] = (int) $days;
        }

        // Per-month manual overrides.
        $manual = MonthlyManualMetric::all()
            ->keyBy(fn ($m) => sprintf('%04d-%02d', $m->year, $m->month));

        // --- Find the first month with any activity ---
        $firstDates = array_filter([
            Order::whereNotNull('paid_at')->min('paid_at'),
            BusinessExpense::min('expense_date'),
            User::where('role', 'customer')->min('created_at'),
            PurchaseRequest::min('created_at'),
        ]);

        if (empty($firstDates)) {
            return response()->json(['success' => true, 'data' => ['months' => []], 'generated_at' => now()->toIso8601String()]);
        }

        $cursor = Carbon::parse(min($firstDates))->startOfMonth();
        $last = now()->startOfMonth();

        $months = [];
        $cumulativeCustomers = 0;

        while ($cursor->lte($last)) {
            $key = $cursor->format('Y-m');

            $shipping = (float) ($paidOrders[$key]->total ?? 0) + (float) ($depositRev[$key]->total ?? 0);
            $fees = (float) ($prFeesByMonth[$key] ?? 0);
            $calcRevenue = $shipping + $fees;
            $calcExpenses = (float) ($expenses[$key]->total ?? 0);
            $calcOrders = (int) ($paidOrders[$key]->cnt ?? 0);

            // Apply manual overrides (same flags as getFinancialData()).
            $m = $manual[$key] ?? null;
            $isFinancialManual = $m && ($m->is_financial_manual || $m->is_manual_mode);
            $isOrdersManual = $m && ($m->is_orders_manual || $m->is_manual_mode);

            $revenue = $isFinancialManual ? (float) $m->total_revenue : $calcRevenue;
            $monthExpenses = $isFinancialManual ? (float) $m->total_expenses : $calcExpenses;
            $orders = $isOrdersManual ? (int) $m->total_orders : $calcOrders;

            $draw = (float) ($personal[$key]->total ?? 0);
            $newCust = (int) ($newCustomers[$key]->cnt ?? 0);
            $cumulativeCustomers += $newCust;

            $months[] = [
                'month' => $key,
                'label' => $cursor->format('M Y'),
                'revenue' => round($revenue, 2),
                'expenses' => round($monthExpenses, 2),
                'profit' => round($revenue - $monthExpenses, 2),
                'founders_draw' => round($draw, 2),
                'retained' => round($revenue - $monthExpenses - $draw, 2),
                'new_customers' => $newCust,
                'ad_spend' => round((float) ($adSpend[$key]->total ?? 0), 2),
                'activated_60d' => count($activation[$key] ?? []),
                'activation_days' => $activation[$key] ?? [],
                'activation_complete' => $cursor->copy()->endOfMonth()->addDays(60)->lte(now()),
                'cumulative_customers' => $cumulativeCustomers,
                'sales_count' => (int) ($salesCount[$key]->cnt ?? 0),
                'orders_count' => $orders,
            ];

            $cursor->addMonth();
        }

        return response()->json([
            'success' => true,
            'data' => ['months' => $months],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    // ============================================================
    // DASHBOARD V3 — Executive Command Center
    // ============================================================

    private const FX = 18.0; // fixed USD->MXN, consistent with the rest of the dashboard

    /**
     * Resolve the global V3 timeframe into a single date window used by EVERY
     * V3 section, so the whole dashboard is one source of truth. Daily buckets
     * (through yesterday) for 30d/90d; monthly (through the current month) for
     * 1y/all. Also returns the previous comparable window for growth deltas.
     */
    private function v3Window(Request $request): array
    {
        $request->validate(['range' => 'nullable|in:30d,90d,1y,all']);
        $range = $request->get('range', '90d');
        $daily = in_array($range, ['30d', '90d'], true);

        if ($range === '30d') {
            $start = now()->subDays(30)->startOfDay();
            $end = now()->subDay()->endOfDay();
        } elseif ($range === '90d') {
            $start = now()->subDays(90)->startOfDay();
            $end = now()->subDay()->endOfDay();
        } elseif ($range === '1y') {
            $start = now()->subMonths(11)->startOfMonth();
            $end = now();
        } else { // all
            $first = array_filter([
                Order::whereNotNull('paid_at')->min('paid_at'),
                BusinessExpense::min('expense_date'),
                User::where('role', 'customer')->min('created_at'),
                PurchaseRequest::min('created_at'),
            ]);
            $start = empty($first) ? now()->startOfMonth() : Carbon::parse(min($first))->startOfMonth();
            $end = now();
        }

        $len = (int) $start->diffInSeconds($end);
        $prevEnd = $start->copy()->subSecond();
        $prevStart = $prevEnd->copy()->subSeconds($len);

        return compact('range', 'daily', 'start', 'end', 'prevStart', 'prevEnd');
    }

    /**
     * Y-m keys of the months whose revenue is taken from MonthlyManualMetric.
     * Those months were hand-tracked before the system recorded orders.
     */
    private function manualRevenueMonths(): array
    {
        static $cache = null;
        if ($cache === null) {
            $cache = MonthlyManualMetric::where('is_manual_mode', true)->get()
                ->map(fn ($m) => sprintf('%04d-%02d', $m->year, $m->month))
                ->all();
        }

        return $cache;
    }

    /**
     * Drop rows falling inside a manual month. Wherever the manual figure is
     * ADDED to calculated revenue, any order recorded in those months would
     * otherwise be counted twice — the hand-entered total already includes it.
     * (9 orders / $21,670 in Sep–Oct 2025.)
     */
    private function excludeManualMonths($query, string $column)
    {
        $months = $this->manualRevenueMonths();
        if (empty($months)) {
            return $query;
        }
        $placeholders = implode(',', array_fill(0, count($months), '?'));

        return $query->whereRaw("DATE_FORMAT($column, '%Y-%m') NOT IN ($placeholders)", $months);
    }

    /**
     * Purchase-request service fees are earned when the customer PAYS, not when
     * the request is opened. A handful of paid requests carry no paid_at, so
     * fall back to created_at rather than dropping their fees entirely.
     */
    private const PR_FEE_DATE = 'COALESCE(paid_at, created_at)';

    /** Total revenue (MXN) within a window: paid orders + deposits + PR fees. */
    private function revenueInWindow($start, $end): float
    {
        return array_sum($this->revenueParts($start, $end));
    }

    /** Calculated revenue in the window, by source: shipping (boxes paid), deposits, purchase-request fees. */
    private function revenueParts($start, $end): array
    {
        $shipping = (float) ($this->excludeManualMonths(
            Order::whereNotNull('paid_at')->whereBetween('paid_at', [$start, $end]), 'paid_at')
            ->selectRaw('SUM(COALESCE(amount_paid, deposit_amount, 0)) as t')->value('t') ?? 0);
        $deposits = (float) $this->excludeManualMonths(
            Order::whereNotNull('deposit_paid_at')->whereNull('paid_at')
                ->whereBetween('deposit_paid_at', [$start, $end]), 'deposit_paid_at')->sum('deposit_amount');
        $feeDate = self::PR_FEE_DATE;
        $usd = (float) PurchaseRequest::whereIn('status', ['paid', 'purchased'])->where('currency', 'usd')
            ->whereRaw("$feeDate BETWEEN ? AND ?", [$start, $end])->sum('processing_fee');
        $mxn = (float) PurchaseRequest::whereIn('status', ['paid', 'purchased'])->where('currency', 'mxn')
            ->whereRaw("$feeDate BETWEEN ? AND ?", [$start, $end])->sum('processing_fee');
        return ['shipping' => $shipping, 'deposits' => $deposits, 'purchase_request_fees' => ($usd * self::FX) + $mxn];
    }

    /**
     * Manually-entered revenue (MonthlyManualMetric, is_manual_mode) that falls
     * in the window. Added on top of calculated revenue to match the legacy
     * dashboard (early months were logged by hand, not as orders). Each monthly
     * lump is spread evenly across its days so ANY window — 30d/90d as well as
     * 1y/all — picks up the correct prorated share.
     */
    private function manualRevenueInWindow($start, $end): float
    {
        $total = 0.0;
        foreach (MonthlyManualMetric::where('is_manual_mode', true)->get() as $m) {
            $mStart = Carbon::create($m->year, $m->month, 1)->startOfDay();
            $mEnd = $mStart->copy()->endOfMonth()->endOfDay();
            $oStart = $mStart->greaterThan($start) ? $mStart->copy() : $start->copy();
            $oEnd = $mEnd->lessThan($end) ? $mEnd->copy() : $end->copy();
            if ($oStart->lte($oEnd)) {
                $days = (int) $oStart->copy()->startOfDay()->diffInDays($oEnd->copy()->startOfDay()) + 1;
                $total += ((float) $m->total_revenue / $mStart->daysInMonth) * $days;
            }
        }
        return $total;
    }

    /**
     * Hero + network-scale KPIs for Dashboard V3, scoped to the global window.
     * GET /admin/dashboard/v3/overview?range=30d|90d|1y|all
     */
    public function v3Overview(Request $request)
    {
        $w = $this->v3Window($request);
        $s = $w['start'];
        $e = $w['end'];

        $revenue = $this->revenueInWindow($s, $e) + $this->manualRevenueInWindow($s, $e);
        $expenses = (float) BusinessExpense::business()->whereBetween('expense_date', [$s, $e])->sum('amount');
        $profit = $revenue - $expenses;
        $margin = $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0;

        $customers = User::where('role', 'customer')->whereBetween('created_at', [$s, $e])->count();
        $orders = Order::whereNotIn('status', ['cancelled'])->whereBetween('created_at', [$s, $e])->count();

        // Average order value (paid orders in window) — order value only, no PR fees.
        $paidQ = Order::whereNotNull('paid_at')->whereBetween('paid_at', [$s, $e]);
        $paidCount = (clone $paidQ)->count();
        $paidSum = (float) ((clone $paidQ)->selectRaw('SUM(COALESCE(amount_paid, deposit_amount, 0)) as t')->value('t') ?? 0);
        $aov = $paidCount > 0 ? round($paidSum / $paidCount, 2) : 0;

        return response()->json([
            'success' => true,
            'data' => [
                'range' => $w['range'],
                'revenue' => round($revenue, 2),
                'expenses' => round($expenses, 2),
                'profit' => round($profit, 2),
                'margin' => $margin,
                'customers' => $customers,
                'orders' => $orders,
                'aov' => $aov,
            ],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /** Boxly's business clock for reporting (Tijuana — the same clock as the San Diego warehouse). */
    private const BUSINESS_TZ = 'America/Tijuana';

    /**
     * Profit & loss for ONE calendar week — the question "how did we do last week?" that the 30d / 90d /
     * 1y ranges can't answer. A week is an ISO week: Monday 00:00 through Sunday 23:59:59 in Boxly's
     * business timezone (America/Tijuana); timestamps are compared in UTC from those local boundaries,
     * expenses by their date (Monday–Sunday). Same math as the dashboard overview: revenue = boxes paid +
     * deposits + purchase-request fees (USD at the dashboard's fixed rate) + manually entered revenue
     * prorated by day; expenses = business expenses (not personal); profit = revenue − expenses; margin
     * = profit / revenue %. Query: week (ISO, e.g. 2026-W41) or date (any day of the week, YYYY-MM-DD);
     * default the current week (week to date). Returns data.week {iso, start, end, timezone, definition,
     * complete}, revenue, revenue_breakdown, expenses, expenses_by_category, profit, margin, orders,
     * paid_orders, new_customers, aov, per_day [{date, revenue, expenses, profit}], previous_week {…}.
     * GET /admin/dashboard/v3/week
     */
    public function v3Week(Request $request)
    {
        $request->validate([
            'week' => ['nullable', 'regex:/^\d{4}-W(0[1-9]|[1-4]\d|5[0-3])$/'],
            'date' => 'nullable|date_format:Y-m-d',
        ]);
        $tz = self::BUSINESS_TZ;
        if ($request->filled('week')) {
            [$y, $w] = explode('-W', $request->get('week'));
            $monday = Carbon::now($tz)->setISODate((int) $y, (int) $w)->startOfDay();
        } else {
            $anchor = $request->filled('date') ? Carbon::parse($request->get('date'), $tz) : Carbon::now($tz);
            $monday = $anchor->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        }

        $current = $this->weekPnl($monday, true);
        $previous = $this->weekPnl($monday->copy()->subWeek(), false);

        return response()->json([
            'success' => true,
            'data' => $current + ['previous_week' => $previous],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /** P&L for the week starting at local Monday 00:00 ($monday, in BUSINESS_TZ). */
    private function weekPnl(Carbon $monday, bool $detail): array
    {
        $tz = self::BUSINESS_TZ;
        $sunday = $monday->copy()->addDays(6);
        $s = $monday->copy()->utc();
        $e = $monday->copy()->addWeek()->utc()->subSecond(); // Sunday 23:59:59 local

        $parts = $this->revenueParts($s, $e);
        $manual = $this->manualRevenueInWindow($s, $e);
        $revenue = array_sum($parts) + $manual;
        $expQ = BusinessExpense::business()->whereBetween('expense_date', [$monday->toDateString(), $sunday->toDateString()]);
        $expenses = (float) (clone $expQ)->sum('amount');
        $profit = $revenue - $expenses;

        $out = [
            'week' => [
                'iso' => $monday->format('o-\WW'),
                'start' => $monday->toDateString(),
                'end' => $sunday->toDateString(),
                'timezone' => $tz,
                'definition' => 'ISO week: Monday 00:00 to Sunday 23:59:59, America/Tijuana',
                'complete' => now()->greaterThan($e),
            ],
            'revenue' => round($revenue, 2),
            'expenses' => round($expenses, 2),
            'profit' => round($profit, 2),
            'margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 1) : 0,
        ];
        if (! $detail) {
            return $out;
        }

        $paidQ = Order::whereNotNull('paid_at')->whereBetween('paid_at', [$s, $e]);
        $paidCount = (clone $paidQ)->count();
        $paidSum = (float) ((clone $paidQ)->selectRaw('SUM(COALESCE(amount_paid, deposit_amount, 0)) as t')->value('t') ?? 0);

        $perDay = [];
        for ($d = $monday->copy(); $d->lte($sunday); $d = $d->addDay()) { // safe for mutable and immutable dates
            $ds = $d->copy()->utc();
            $de = $d->copy()->addDay()->utc()->subSecond();
            $rev = $this->revenueInWindow($ds, $de) + $this->manualRevenueInWindow($ds, $de);
            $exp = (float) BusinessExpense::business()->whereDate('expense_date', $d->toDateString())->sum('amount');
            $perDay[] = ['date' => $d->toDateString(), 'revenue' => round($rev, 2), 'expenses' => round($exp, 2), 'profit' => round($rev - $exp, 2)];
        }

        return $out + [
            'revenue_breakdown' => [
                'shipping' => round($parts['shipping'], 2),
                'deposits' => round($parts['deposits'], 2),
                'purchase_request_fees' => round($parts['purchase_request_fees'], 2),
                'manual' => round($manual, 2),
            ],
            'expenses_by_category' => (clone $expQ)->selectRaw('category, SUM(amount) as total')->groupBy('category')
                ->orderByDesc('total')->get()->map(fn ($r) => ['category' => $r->category, 'total' => round((float) $r->total, 2)])->all(),
            'orders' => Order::whereNotIn('status', ['cancelled'])->whereBetween('created_at', [$s, $e])->count(),
            'paid_orders' => $paidCount,
            'new_customers' => User::where('role', 'customer')->whereBetween('created_at', [$s, $e])->count(),
            'aov' => $paidCount > 0 ? round($paidSum / $paidCount, 2) : 0,
            'per_day' => $perDay,
        ];
    }

    /**
     * Time-series for the V3 hero graph AND the Business Performance chart,
     * scoped to the global window. Each bucket carries revenue / profit /
     * orders / customers so one endpoint feeds every trend. Daily buckets for
     * 30d/90d, monthly for 1y/all.
     * GET /admin/dashboard/v3/revenue-series?range=30d|90d|1y|all
     */
    public function v3RevenueSeries(Request $request)
    {
        $w = $this->v3Window($request);
        $s = $w['start'];
        $e = $w['end'];
        $daily = $w['daily'];
        $fmt = $daily ? '%Y-%m-%d' : '%Y-%m';

        // Revenue + paid-order count by paid_at bucket.
        $ord = $this->excludeManualMonths(
            Order::whereNotNull('paid_at')->whereBetween('paid_at', [$s, $e]), 'paid_at')
            ->selectRaw("DATE_FORMAT(paid_at, '$fmt') as bk, SUM(COALESCE(amount_paid, deposit_amount, 0)) as rev")
            ->groupBy('bk')->get()->keyBy('bk');
        $deposits = $this->excludeManualMonths(
            Order::whereNotNull('deposit_paid_at')->whereNull('paid_at')->whereBetween('deposit_paid_at', [$s, $e]), 'deposit_paid_at')
            ->selectRaw("DATE_FORMAT(deposit_paid_at, '$fmt') as bk, SUM(deposit_amount) as rev")
            ->groupBy('bk')->get()->keyBy('bk');
        $feeDate = self::PR_FEE_DATE;
        $prRows = PurchaseRequest::whereIn('status', ['paid', 'purchased'])
            ->whereRaw("$feeDate BETWEEN ? AND ?", [$s, $e])
            ->selectRaw("DATE_FORMAT($feeDate, '$fmt') as bk, currency, SUM(processing_fee) as total")
            ->groupBy('bk', 'currency')->get();
        $fees = [];
        foreach ($prRows as $r) {
            $fees[$r->bk] = ($fees[$r->bk] ?? 0) + ($r->currency === 'usd' ? $r->total * self::FX : $r->total);
        }
        $exp = BusinessExpense::business()->whereBetween('expense_date', [$s, $e])
            ->selectRaw("DATE_FORMAT(expense_date, '$fmt') as bk, SUM(amount) as total")
            ->groupBy('bk')->get()->keyBy('bk');
        // Orders placed (created_at) + new customers, per bucket.
        $ordCreated = Order::whereNotIn('status', ['cancelled'])->whereBetween('created_at', [$s, $e])
            ->selectRaw("DATE_FORMAT(created_at, '$fmt') as bk, COUNT(*) as cnt")
            ->groupBy('bk')->get()->keyBy('bk');
        $cust = User::where('role', 'customer')->whereBetween('created_at', [$s, $e])
            ->selectRaw("DATE_FORMAT(created_at, '$fmt') as bk, COUNT(*) as cnt")
            ->groupBy('bk')->get()->keyBy('bk');

        // Manual revenue spread per-day across its month, so every bucket (daily
        // or monthly) picks up its share and the chart total matches the headline.
        $perDayByMonth = [];
        foreach (MonthlyManualMetric::where('is_manual_mode', true)->get() as $m) {
            $mk = sprintf('%04d-%02d', $m->year, $m->month);
            $perDayByMonth[$mk] = ($perDayByMonth[$mk] ?? 0)
                + (float) $m->total_revenue / Carbon::create($m->year, $m->month, 1)->daysInMonth;
        }

        $points = [];
        $tot = ['revenue' => 0, 'profit' => 0, 'orders' => 0, 'customers' => 0];
        $cursor = $s->copy();
        while ($cursor->lte($e)) {
            $k = $cursor->format($daily ? 'Y-m-d' : 'Y-m');

            $manual = 0.0;
            if (! empty($perDayByMonth)) {
                if ($daily) {
                    $manual = $perDayByMonth[substr($k, 0, 7)] ?? 0;
                } else {
                    $monthEnd = $cursor->copy()->endOfMonth();
                    $clipEnd = $monthEnd->lte($e) ? $monthEnd : $e;
                    $days = (int) $cursor->copy()->startOfDay()->diffInDays($clipEnd->copy()->startOfDay()) + 1;
                    $manual = ($perDayByMonth[$k] ?? 0) * $days;
                }
            }

            $rev = (float) ($ord[$k]->rev ?? 0) + (float) ($deposits[$k]->rev ?? 0) + (float) ($fees[$k] ?? 0) + $manual;
            $profit = $rev - (float) ($exp[$k]->total ?? 0);
            $orders = (int) ($ordCreated[$k]->cnt ?? 0);
            $customers = (int) ($cust[$k]->cnt ?? 0);
            $points[] = [
                'label' => $daily ? $cursor->format('d M') : $cursor->format('M Y'),
                'revenue' => round($rev, 2),
                'profit' => round($profit, 2),
                'orders' => $orders,
                'customers' => $customers,
            ];
            $tot['revenue'] += $rev;
            $tot['profit'] += $profit;
            $tot['orders'] += $orders;
            $tot['customers'] += $customers;
            $cursor = $daily ? $cursor->addDay() : $cursor->addMonth();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'range' => $w['range'],
                'total' => round($tot['revenue'], 2),
                'totals' => [
                    'revenue' => round($tot['revenue'], 2),
                    'profit' => round($tot['profit'], 2),
                    'orders' => $tot['orders'],
                    'customers' => $tot['customers'],
                ],
                'points' => $points,
            ],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Geographic reach by Mexican state for Dashboard V3.
     * Aggregates customers, orders and revenue, keyed by the 3-letter state
     * codes used by the @svg-maps/mexico choropleth (agu, jal, cmx, ...).
     * GET /admin/dashboard/v3/geographic
     */
    public function v3Geographic(Request $request)
    {
        $w = $this->v3Window($request);
        $s = $w['start'];
        $e = $w['end'];
        $map = self::ESTADO_CODE_MAP;
        $names = self::STATE_NAMES;
        $norm = fn ($s) => \Illuminate\Support\Str::ascii(mb_strtolower(trim((string) $s)));

        // States choropleth (by estado code) and city map-points are built from the
        // SAME normalized locations, so every order counts no matter how its address
        // was captured: a Google Maps link (exact lat/lng), the order's structured
        // fields, or — as a fallback — the customer's saved profile.
        $byCode = [];
        $bumpState = function (&$arr, $code, $field, $val) {
            $arr[$code] ??= ['customers' => 0, 'orders' => 0, 'revenue' => 0];
            $arr[$code][$field] += $val;
        };

        $byCity = [];
        $cityBump = function (&$arr, $loc, $field, $val) use ($norm) {
            if (! $loc) {
                return;
            }
            $city = trim((string) ($loc['city'] ?? ''));
            $estado = trim((string) ($loc['estado'] ?? ''));
            $hasGps = ($loc['lat'] ?? null) !== null && ($loc['lng'] ?? null) !== null;
            // Prefer a city|estado key so structured + GPS orders in the same city
            // merge into one node; fall back to a coordinate key only when we could
            // not name the city (e.g. a Maps link with no place label).
            $key = $city !== ''
                ? ($norm($city) . '|' . $norm($estado))
                : ($hasGps ? 'gps:' . round($loc['lat'], 4) . ',' . round($loc['lng'], 4) : null);
            if (! $key) {
                return;
            }
            $arr[$key] ??= [
                'city' => $city !== '' ? $city : 'Ubicación GPS',
                'estado' => $estado,
                'customers' => 0, 'orders' => 0, 'revenue' => 0,
                'lat' => null, 'lng' => null,
            ];
            $arr[$key][$field] += $val;
            // First real coordinate becomes the node's exact plotting point.
            if ($hasGps && $arr[$key]['lat'] === null) {
                $arr[$key]['lat'] = round((float) $loc['lat'], 6);
                $arr[$key]['lng'] = round((float) $loc['lng'], 6);
            }
        };

        // Customers acquired in the window — located from their profile.
        $customers = User::where('role', 'customer')->whereBetween('created_at', [$s, $e])
            ->get(['id', 'municipio', 'estado', 'google_maps_link']);
        foreach ($customers as $u) {
            $loc = $this->resolveUserLocation($u);
            if (! $loc) {
                continue;
            }
            if ($code = $map[$norm($loc['estado'])] ?? null) {
                $bumpState($byCode, $code, 'customers', 1);
            }
            $cityBump($byCity, $loc, 'customers', 1);
        }

        // Orders placed in the window — located from the ORDER address first
        // (Maps link → structured fields), then the customer's profile.
        // We also roll every order up BY CLIENT (user_id) so the wall can draw
        // one dot per customer carrying their whole order history, instead of one
        // scattered dot per order (which stacked a repeat buyer into a fake crowd).
        $clientAgg = [];
        $orders = Order::with('user:id,name,municipio,estado,google_maps_link')
            ->whereNotIn('status', ['cancelled'])
            ->whereBetween('created_at', [$s, $e])
            ->get(['id', 'user_id', 'delivery_address', 'amount_paid', 'deposit_amount', 'paid_at']);
        foreach ($orders as $o) {
            $loc = $this->resolveOrderLocation($o);
            if (! $loc) {
                continue;
            }
            $rev = $o->paid_at ? (float) ($o->amount_paid ?? $o->deposit_amount ?? 0) : 0;
            if ($code = $map[$norm($loc['estado'])] ?? null) {
                $bumpState($byCode, $code, 'orders', 1);
                $bumpState($byCode, $code, 'revenue', $rev);
            }
            $cityBump($byCity, $loc, 'orders', 1);
            $cityBump($byCity, $loc, 'revenue', $rev);

            // Per-client rollup: count + spend, and remember the first order we
            // could place (fallback location if the client's own profile is blank).
            if ($uid = $o->user_id) {
                $clientAgg[$uid] ??= ['user' => $o->user, 'orders' => 0, 'revenue' => 0, 'orderLoc' => null];
                $clientAgg[$uid]['orders']++;
                $clientAgg[$uid]['revenue'] += $rev;
                $clientAgg[$uid]['orderLoc'] ??= $loc;
            }
        }

        // One point per client — anchored to their HOME (profile) when known, else
        // where they ship. Unplaceable clients drop off (counted as unlocated on
        // the map). Each carries their order count + total spent for the tooltip.
        $clients = [];
        foreach ($clientAgg as $uid => $a) {
            $loc = ($a['user'] ? $this->resolveUserLocation($a['user']) : null) ?: $a['orderLoc'];
            if (! $loc) {
                continue;
            }
            $clients[] = [
                'id' => $uid,
                'name' => trim((string) ($a['user']->name ?? '')) ?: 'Cliente',
                'city' => $loc['city'] ?? '',
                'estado' => $loc['estado'] ?? '',
                'lat' => $loc['lat'] ?? null,
                'lng' => $loc['lng'] ?? null,
                'orders' => $a['orders'],
                'revenue' => round($a['revenue'], 2),
            ];
        }

        $states = [];
        foreach ($byCode as $code => $v) {
            $states[] = [
                'code' => $code,
                'name' => $names[$code] ?? $code,
                'customers' => (int) $v['customers'],
                'orders' => (int) $v['orders'],
                'revenue' => round($v['revenue'], 2),
            ];
        }

        $cities = array_map(fn ($v) => [
            'city' => $v['city'],
            'estado' => $v['estado'],
            'customers' => (int) $v['customers'],
            'orders' => (int) $v['orders'],
            'revenue' => round($v['revenue'], 2),
            'lat' => $v['lat'],
            'lng' => $v['lng'],
        ], array_values($byCity));

        return response()->json([
            'success' => true,
            'data' => [
                'states' => $states,
                'cities' => $cities,
                'clients' => $clients,
                'totals' => [
                    'customers' => array_sum(array_column($states, 'customers')),
                    'orders' => array_sum(array_column($states, 'orders')),
                    'revenue' => round(array_sum(array_column($states, 'revenue')), 2),
                    'states_active' => count($states),
                    'clients_located' => count($clients),
                ],
            ],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * The customer map for the warehouse operator: where Boxly's customers are (states, cities, one dot
     * per customer) with customer and order counts — the same data as the admin live map, but with every
     * money figure removed (revenue is never sent). data.overview {customers, orders} are the exact
     * headline counts the admin map shows. Query: range (30d | 90d | 1y | all; default all).
     * Warehouse employee, shopping team and admin.
     */
    public function operatorGeographic(Request $request)
    {
        if (! $request->has('range')) {
            $request->merge(['range' => 'all']);
        }
        $data = self::withoutMoney($this->v3Geographic($request)->getData(true));

        // The headline counts come from the SAME source as the admin live map (the overview: every
        // customer and every order in the range) — the map data only counts the ones with a location,
        // so using its totals showed the operator smaller numbers (2026-10-08). Picked field by field:
        // nothing money-shaped can ride along.
        $overview = $this->v3Overview($request)->getData(true)['data'] ?? [];
        $data['data']['overview'] = [
            'customers' => (int) ($overview['customers'] ?? 0),
            'orders' => (int) ($overview['orders'] ?? 0),
        ];

        return response()->json($data);
    }

    /** The same structure with every revenue / amount key removed, at any depth. */
    public static function withoutMoney(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match('/revenue|amount|profit|margin|spent|price/i', $k)) {
                continue;
            }
            $out[$k] = is_array($v) ? self::withoutMoney($v) : $v;
        }

        return $out;
    }

    /** Common Mexican state abbreviations (as they appear in Google Maps place labels). */
    private const ESTADO_ABBREV = [
        'b.c.' => 'Baja California', 'bc' => 'Baja California', 'b c' => 'Baja California',
        'b.c.s.' => 'Baja California Sur', 'bcs' => 'Baja California Sur',
        'cdmx' => 'Ciudad de México', 'd.f.' => 'Ciudad de México', 'df' => 'Ciudad de México',
        'edomex' => 'Estado de México', 'edo. mex.' => 'Estado de México', 'mex.' => 'Estado de México',
        'n.l.' => 'Nuevo León', 'nl' => 'Nuevo León',
        'q. roo' => 'Quintana Roo', 'q.roo' => 'Quintana Roo', 'qroo' => 'Quintana Roo',
        'slp' => 'San Luis Potosí', 's.l.p.' => 'San Luis Potosí',
        'gto.' => 'Guanajuato', 'jal.' => 'Jalisco', 'ver.' => 'Veracruz', 'mich.' => 'Michoacán',
        'tamps.' => 'Tamaulipas', 'chih.' => 'Chihuahua', 'coah.' => 'Coahuila', 'son.' => 'Sonora',
        'sin.' => 'Sinaloa', 'pue.' => 'Puebla', 'oax.' => 'Oaxaca', 'gro.' => 'Guerrero',
    ];

    /** Expand a state abbreviation to its full name (leaves full names untouched). */
    private function expandEstado(?string $s): string
    {
        $s = trim((string) $s);
        if ($s === '') {
            return '';
        }
        return self::ESTADO_ABBREV[mb_strtolower($s)] ?? $s;
    }

    /**
     * Parse a Google Maps URL into [lat, lng, city, estado] (best-effort; any field
     * may be null). Coordinates come from the place marker (!3d/!4d) or the view
     * centre (@lat,lng); the city/estado come from the /place/<label>/ segment.
     */
    private function parseGoogleMapsLink(?string $url): array
    {
        $out = ['lat' => null, 'lng' => null, 'city' => null, 'estado' => null];
        if (! $url) {
            return $out;
        }
        if (preg_match('/!3d(-?\d+\.\d+)!4d(-?\d+\.\d+)/', $url, $m)) {
            $out['lat'] = (float) $m[1];
            $out['lng'] = (float) $m[2];
        } elseif (preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $url, $m)) {
            $out['lat'] = (float) $m[1];
            $out['lng'] = (float) $m[2];
        }
        if (preg_match('~/maps/place/([^/@]+)~', $url, $m)) {
            $place = rawurldecode(str_replace('+', ' ', $m[1]));
            $parts = array_values(array_filter(array_map('trim', explode(',', $place)), fn ($p) => $p !== ''));
            if (count($parts) >= 2) {
                $out['estado'] = $this->expandEstado(end($parts));
                // Second-to-last segment is usually "<postal> <City>" → strip the postal.
                $out['city'] = trim(preg_replace('/^\d{4,5}\s*/', '', $parts[count($parts) - 2])) ?: null;
            }
        }
        return $out;
    }

    /** Locate a user from their profile: Maps link (exact) → structured municipio/estado. */
    private function resolveUserLocation($u): ?array
    {
        if (! empty($u->google_maps_link)) {
            $g = $this->parseGoogleMapsLink($u->google_maps_link);
            if ($g['lat'] !== null) {
                return [
                    'city' => $g['city'] ?: ($u->municipio ?: 'Ubicación GPS'),
                    'estado' => $g['estado'] ?: ($u->estado ?: ''),
                    'lat' => $g['lat'], 'lng' => $g['lng'],
                ];
            }
        }
        if (! empty($u->municipio) && ! empty($u->estado)) {
            return ['city' => $u->municipio, 'estado' => $u->estado, 'lat' => null, 'lng' => null];
        }
        return null;
    }

    /**
     * Locate an order: its Maps link (exact) → its structured fields → the Maps link
     * or structured fields on the customer's profile. Returns null when nothing is
     * placeable (e.g. only a free-text full_address we can't geocode).
     */
    private function resolveOrderLocation($order): ?array
    {
        $addr = is_array($order->delivery_address) ? $order->delivery_address : [];
        $user = $order->user;

        if (! empty($addr['google_maps_link'])) {
            $g = $this->parseGoogleMapsLink($addr['google_maps_link']);
            if ($g['lat'] !== null) {
                return [
                    'city' => $g['city'] ?: ($addr['municipio'] ?? $user?->municipio ?: 'Ubicación GPS'),
                    'estado' => $g['estado'] ?: ($addr['estado'] ?? $user?->estado ?: ''),
                    'lat' => $g['lat'], 'lng' => $g['lng'],
                ];
            }
        }
        if (! empty($addr['municipio']) && ! empty($addr['estado'])) {
            return ['city' => $addr['municipio'], 'estado' => $addr['estado'], 'lat' => null, 'lng' => null];
        }
        return $this->resolveUserLocation($user);
    }

    /** Normalized (Str::ascii + lowercase) estado name => @svg-maps/mexico code. */
    private const ESTADO_CODE_MAP = [
        'aguascalientes' => 'agu',
        'baja california' => 'bcn',
        'baja california sur' => 'bcs',
        'campeche' => 'cam',
        'chiapas' => 'chp',
        'chihuahua' => 'chh',
        'coahuila' => 'coa', 'coahuila de zaragoza' => 'coa',
        'colima' => 'col',
        'durango' => 'dur',
        'guanajuato' => 'gua',
        'guerrero' => 'gro',
        'hidalgo' => 'hid',
        'jalisco' => 'jal',
        'ciudad de mexico' => 'cmx', 'cdmx' => 'cmx', 'distrito federal' => 'cmx', 'mexico city' => 'cmx',
        'mexico' => 'mex', 'estado de mexico' => 'mex', 'edomex' => 'mex', 'state of mexico' => 'mex',
        'michoacan' => 'mic', 'michoacan de ocampo' => 'mic',
        'morelos' => 'mor',
        'nayarit' => 'nay',
        'nuevo leon' => 'nle',
        'oaxaca' => 'oax',
        'puebla' => 'pue',
        'queretaro' => 'que', 'queretaro de arteaga' => 'que',
        'quintana roo' => 'roo',
        'san luis potosi' => 'slp',
        'sinaloa' => 'sin',
        'sonora' => 'son',
        'tabasco' => 'tab',
        'tamaulipas' => 'tam',
        'tlaxcala' => 'tla',
        'veracruz' => 'ver', 'veracruz de ignacio de la llave' => 'ver',
        'yucatan' => 'yuc',
        'zacatecas' => 'zac',
    ];

    /** Code => Spanish display name. */
    private const STATE_NAMES = [
        'agu' => 'Aguascalientes', 'bcn' => 'Baja California', 'bcs' => 'Baja California Sur',
        'cam' => 'Campeche', 'chp' => 'Chiapas', 'chh' => 'Chihuahua', 'coa' => 'Coahuila',
        'col' => 'Colima', 'dur' => 'Durango', 'gua' => 'Guanajuato', 'gro' => 'Guerrero',
        'hid' => 'Hidalgo', 'jal' => 'Jalisco', 'cmx' => 'Ciudad de México', 'mex' => 'Estado de México',
        'mic' => 'Michoacán', 'mor' => 'Morelos', 'nay' => 'Nayarit', 'nle' => 'Nuevo León',
        'oax' => 'Oaxaca', 'pue' => 'Puebla', 'que' => 'Querétaro', 'roo' => 'Quintana Roo',
        'slp' => 'San Luis Potosí', 'sin' => 'Sinaloa', 'son' => 'Sonora', 'tab' => 'Tabasco',
        'tam' => 'Tamaulipas', 'tla' => 'Tlaxcala', 'ver' => 'Veracruz', 'yuc' => 'Yucatán',
        'zac' => 'Zacatecas',
    ];

    /**
     * Update manual metrics for a specific month
     *
     * Supports granular control with individual flags:
     * - is_financial_manual: Control revenue/profit manually
     * - is_boxes_manual: Control box distribution manually
     * - is_orders_manual: Control orders count manually
     *
     * Legacy is_manual_mode is still supported for backward compatibility
     * and will set all granular flags when used.
     */
    public function updateManualMetrics(Request $request)
    {
        $validated = $request->validate([
            'year' => 'required|integer|min:2020|max:2100',
            'month' => 'required|integer|min:1|max:12',
            // Legacy flag (optional now)
            'is_manual_mode' => 'nullable|boolean',
            // Granular flags
            'is_financial_manual' => 'nullable|boolean',
            'is_boxes_manual' => 'nullable|boolean',
            'is_orders_manual' => 'nullable|boolean',
            // Financial values
            'total_revenue' => 'nullable|numeric|min:0',
            'total_expenses' => 'nullable|numeric|min:0',
            'total_profit' => 'nullable|numeric',
            // Orders
            'total_orders' => 'nullable|integer|min:0',
            // Boxes
            'boxes_extra_small' => 'nullable|integer|min:0',
            'boxes_small' => 'nullable|integer|min:0',
            'boxes_medium' => 'nullable|integer|min:0',
            'boxes_large' => 'nullable|integer|min:0',
            'boxes_extra_large' => 'nullable|integer|min:0',
            // Other
            'total_conversations' => 'nullable|integer|min:0',
            'notes' => 'nullable|string|max:2000',
        ]);

        // Set defaults for optional fields
        $validated['total_revenue'] = $validated['total_revenue'] ?? 0;
        $validated['total_expenses'] = $validated['total_expenses'] ?? 0;
        $validated['total_profit'] = $validated['total_profit'] ?? 0;
        $validated['total_orders'] = $validated['total_orders'] ?? 0;
        $validated['boxes_extra_small'] = $validated['boxes_extra_small'] ?? 0;
        $validated['boxes_small'] = $validated['boxes_small'] ?? 0;
        $validated['boxes_medium'] = $validated['boxes_medium'] ?? 0;
        $validated['boxes_large'] = $validated['boxes_large'] ?? 0;
        $validated['boxes_extra_large'] = $validated['boxes_extra_large'] ?? 0;
        $validated['total_conversations'] = $validated['total_conversations'] ?? 0;

        // Handle legacy is_manual_mode: if set to true, enable all granular flags
        if (isset($validated['is_manual_mode']) && $validated['is_manual_mode']) {
            $validated['is_financial_manual'] = $validated['is_financial_manual'] ?? true;
            $validated['is_boxes_manual'] = $validated['is_boxes_manual'] ?? true;
            $validated['is_orders_manual'] = $validated['is_orders_manual'] ?? true;
        }

        // Set defaults for granular flags if not provided
        $validated['is_manual_mode'] = $validated['is_manual_mode'] ?? false;
        $validated['is_financial_manual'] = $validated['is_financial_manual'] ?? false;
        $validated['is_boxes_manual'] = $validated['is_boxes_manual'] ?? false;
        $validated['is_orders_manual'] = $validated['is_orders_manual'] ?? false;

        $metric = MonthlyManualMetric::getOrCreateForMonth(
            $validated['year'],
            $validated['month'],
            $request->user()->id
        );

        $metric->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Manual metrics updated successfully',
            'data' => $metric
        ]);
    }

    /**
     * Get manual metrics for a specific month
     */
    public function getManualMetrics(Request $request)
    {
        $request->validate([
            'year' => 'required|integer|min:2020|max:2100',
            'month' => 'required|integer|min:1|max:12',
        ]);

        $metric = MonthlyManualMetric::where('year', $request->year)
            ->where('month', $request->month)
            ->with('creator')
            ->first();

        return response()->json([
            'success' => true,
            'data' => $metric
        ]);
    }

    /**
     * Delete manual metrics for a specific month
     * This will make the month revert to automatic calculation
     */
    public function deleteManualMetrics(Request $request)
    {
        $request->validate([
            'year' => 'required|integer|min:2020|max:2100',
            'month' => 'required|integer|min:1|max:12',
        ]);

        $deleted = MonthlyManualMetric::where('year', $request->year)
            ->where('month', $request->month)
            ->delete();

        if ($deleted) {
            return response()->json([
                'success' => true,
                'message' => 'Manual metrics deleted successfully. Month will now use automatic calculation.'
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'No manual metrics found for this month'
        ], 404);
    }

    /**
     * Build date ranges based on period type
     */
    private function buildDateRanges(string $period, int $year, int $month): array
    {
        switch ($period) {
            case 'month':
                $start = Carbon::create($year, $month, 1)->startOfDay();
                $end = Carbon::create($year, $month, 1)->endOfMonth()->endOfDay();
                break;

            case 'year':
                $start = Carbon::create($year, 1, 1)->startOfDay();
                $end = Carbon::create($year, 12, 31)->endOfDay();
                break;

            case 'all':
                // All time - no filtering
                $start = Carbon::create(2020, 1, 1)->startOfDay();
                $end = Carbon::create(2100, 12, 31)->endOfDay();
                break;

            case 'current':
            default:
                // Current means "all time" for overview purposes
                $start = Carbon::create(2020, 1, 1)->startOfDay();
                $end = now()->endOfDay();
                break;
        }

        return [
            'start' => $start->format('Y-m-d H:i:s'),
            'end' => $end->format('Y-m-d H:i:s'),
            'period' => $period,
        ];
    }

    /**
     * Get business overview metrics filtered by date range
     * For 'all' period, combines manual + calculated
     */
    private function getOverview(array $dateRanges, string $period): array
    {
        $start = $dateRanges['start'];
        $end = $dateRanges['end'];

        if ($period === 'all') {
            // Get manual metrics where is_manual_mode = true
            $manualMetrics = MonthlyManualMetric::where('is_manual_mode', true)->get();
            $calculatedCustomers = User::where('role', 'customer')->count();

            return [
                'total_customers' => $calculatedCustomers,
                'active_customers' => User::where('role', 'customer')
                    ->whereHas('orders', function ($q) {
                        $q->whereIn('status', [
                            Order::STATUS_COLLECTING,
                            Order::STATUS_AWAITING_PACKAGES,
                            Order::STATUS_PACKAGES_COMPLETE,
                            Order::STATUS_PROCESSING,
                            Order::STATUS_SHIPPED
                        ]);
                    })
                    ->count(),
                'new_customers_this_month' => User::where('role', 'customer')
                    ->whereMonth('created_at', now()->month)
                    ->whereYear('created_at', now()->year)
                    ->count(),
                'total_orders' => $manualMetrics->sum('total_orders') + Order::count(),
                'active_orders' => Order::whereIn('status', [
                    Order::STATUS_COLLECTING,
                    Order::STATUS_AWAITING_PACKAGES,
                    Order::STATUS_PACKAGES_COMPLETE,
                    Order::STATUS_PROCESSING,
                    Order::STATUS_SHIPPED
                ])->count(),
            ];
        }

        return [
            'total_customers' => User::where('role', 'customer')
                ->whereBetween('created_at', [$start, $end])
                ->count(),
            'active_customers' => User::where('role', 'customer')
                ->whereHas('orders', function ($q) use ($start, $end) {
                    $q->whereBetween('created_at', [$start, $end])
                        ->whereIn('status', [
                            Order::STATUS_COLLECTING,
                            Order::STATUS_AWAITING_PACKAGES,
                            Order::STATUS_PACKAGES_COMPLETE,
                            Order::STATUS_PROCESSING,
                            Order::STATUS_SHIPPED
                        ]);
                })
                ->count(),
            'new_customers_this_month' => User::where('role', 'customer')
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->count(),
            'total_orders' => Order::whereNotNull('paid_at')->whereBetween('paid_at', [$start, $end])->count(),
            'active_orders' => Order::whereBetween('created_at', [$start, $end])
                ->whereIn('status', [
                    Order::STATUS_COLLECTING,
                    Order::STATUS_AWAITING_PACKAGES,
                    Order::STATUS_PACKAGES_COMPLETE,
                    Order::STATUS_PROCESSING,
                    Order::STATUS_SHIPPED
                ])->count(),
        ];
    }

    /**
     * Get orders data breakdown filtered by date range
     */
    private function getOrdersData(array $dateRanges): array
    {
        $start = $dateRanges['start'];
        $end = $dateRanges['end'];

        return [
            'by_status' => [
                'collecting' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_COLLECTING)->count(),
                'awaiting_packages' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_AWAITING_PACKAGES)->count(),
                'packages_complete' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_PACKAGES_COMPLETE)->count(),
                'processing' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_PROCESSING)->count(),
                'shipped' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_SHIPPED)->count(),
                'delivered' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_DELIVERED)->count(),
                'awaiting_payment' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_AWAITING_PAYMENT)->count(),
                'paid' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_PAID)->count(),
                'cancelled' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_CANCELLED)->count(),
            ],
            'ready_for_action' => [
                'ready_to_process' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_PACKAGES_COMPLETE)->count(),
                'ready_for_invoice' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_DELIVERED)
                    ->whereNull('quote_sent_at')
                    ->count(),
                'awaiting_payment' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_AWAITING_PAYMENT)->count(),
                'expired_quotes' => Order::whereBetween('created_at', [$start, $end])
                    ->status(Order::STATUS_AWAITING_PAYMENT)
                    ->where('quote_expires_at', '<', now())
                    ->count(),
            ],
        ];
    }

    /**
     * Get packages/items data filtered by date range
     */
    private function getPackagesData(array $dateRanges): array
    {
        $start = $dateRanges['start'];
        $end = $dateRanges['end'];

        return [
            'total_items' => OrderItem::whereBetween('created_at', [$start, $end])->count(),
            'awaiting_arrival' => OrderItem::whereBetween('created_at', [$start, $end])
                ->where('arrived', false)
                ->whereHas('order', function ($q) {
                    $q->whereIn('status', [
                        Order::STATUS_AWAITING_PACKAGES,
                        Order::STATUS_PACKAGES_COMPLETE
                    ]);
                })
                ->count(),
            'arrived_today' => OrderItem::whereDate('arrived_at', today())->count(),
            'arrived_this_week' => OrderItem::whereBetween('arrived_at', [
                now()->startOfWeek(),
                now()->endOfWeek()
            ])->count(),
            'missing_weight' => OrderItem::whereBetween('created_at', [$start, $end])
                ->where('arrived', true)
                ->whereNull('weight')
                ->count(),
            'expected_today' => OrderItem::whereBetween('created_at', [$start, $end])
                ->where('arrived', false)
                ->whereDate('estimated_delivery_date', today())
                ->count(),
            'expected_this_week' => OrderItem::whereBetween('created_at', [$start, $end])
                ->where('arrived', false)
                ->whereDate('estimated_delivery_date', '>=', today())
                ->whereDate('estimated_delivery_date', '<=', now()->endOfWeek())
                ->count(),
            'overdue' => OrderItem::whereBetween('created_at', [$start, $end])
                ->overdue()->count(),
            'arriving_soon' => OrderItem::whereBetween('created_at', [$start, $end])
                ->arrivingSoon(3)->count(),
        ];
    }

    /**
     * Get comprehensive financial data with manual metrics support
     * Now includes Purchase Request metrics & fees
     */
    private function getFinancialData(array $dateRanges, int $year, int $month): array
    {
        $start = $dateRanges['start'];
        $end = $dateRanges['end'];
        $period = $dateRanges['period'];

        // --- PURCHASE REQUEST METRICS ---
        $purchaseRequestsCount = PurchaseRequest::whereBetween('created_at', [$start, $end])->count();

        // Count items from purchased requests created in this period
        $purchasedItemsCount = PurchaseRequestItem::whereHas('purchaseRequest', function ($q) use ($start, $end) {
            $q->where('status', 'purchased')
                ->whereBetween('created_at', [$start, $end]);
        })->sum('quantity');

        // Service Fee Revenue (processing_fee is our profit from assisted shopping)
        // Use created_at to stay in sync with purchase_requests_count and purchased_items_count
        // Respect currency field: USD fees get converted to MXN, MXN fees stay as-is
        $serviceFeeBaseQuery = PurchaseRequest::whereIn('status', ['paid', 'purchased'])
            ->whereRaw(self::PR_FEE_DATE.' BETWEEN ? AND ?', [$start, $end]);
        $serviceFeeUSD = (clone $serviceFeeBaseQuery)->where('currency', 'usd')->sum('processing_fee');
        $serviceFeeMXNDirect = (clone $serviceFeeBaseQuery)->where('currency', 'mxn')->sum('processing_fee');
        $serviceFeeMXN = round(($serviceFeeUSD * 18.00) + $serviceFeeMXNDirect, 2);

        // --- SHIPPING METRICS ---
        // Revenue from fully paid orders (includes crossing orders with 100% payment)
        // Use COALESCE to fall back to deposit_amount if amount_paid is null
        $paidOrdersRevenue = Order::whereNotNull('paid_at')
            ->whereBetween('paid_at', [$start, $end])
            ->selectRaw('SUM(COALESCE(amount_paid, deposit_amount, 0)) as total')
            ->value('total') ?? 0;
        // Revenue from deposits on orders not yet fully paid (shipping orders with 50% deposit)
        $pendingDepositRevenue = Order::whereNotNull('deposit_paid_at')
            ->whereNull('paid_at')
            ->whereBetween('deposit_paid_at', [$start, $end])
            ->sum('deposit_amount');
        $shippingRevenue = $paidOrdersRevenue + $pendingDepositRevenue;

        $calculatedTotalRevenue = $shippingRevenue + $serviceFeeMXN;

        // --- CUSTOMERS & EXPENSES (always calculate from DB for reference) ---
        $newCustomers = User::where('role', 'customer')
            ->whereBetween('created_at', [$start, $end])
            ->count();

        // Business expenses only — personal expenses never touch profit.
        $expensesQuery = BusinessExpense::business()->whereBetween('expense_date', [$start, $end]);
        $calculatedExpensesByCategory = [
            'shipping' => round($expensesQuery->clone()->where('category', 'shipping')->sum('amount'), 2),
            'ads' => round($expensesQuery->clone()->where('category', 'ads')->sum('amount'), 2),
            'software' => round($expensesQuery->clone()->where('category', 'software')->sum('amount'), 2),
            'office' => round($expensesQuery->clone()->where('category', 'office')->sum('amount'), 2),
            'po_box' => round($expensesQuery->clone()->where('category', 'po_box')->sum('amount'), 2),
            // Payment processing (Stripe). Real money taken off every card charge
            // before it ever reaches us — previously invisible to the P&L.
            'fees' => round($expensesQuery->clone()->where('category', 'fees')->sum('amount'), 2),
            // misc = every other category ('envios', 'gas' … typed in): left out, the profit card was $9,410 above the monthly chart
            // (Dec 2026), which counts every business expense
            'misc' => round($expensesQuery->clone()->whereNotIn('category', ['shipping', 'ads', 'software', 'office', 'po_box', 'fees'])->sum('amount'), 2),
        ];
        $calculatedTotalExpenses = array_sum($calculatedExpensesByCategory);
        $calculatedExpensesByCategory['total'] = round($calculatedTotalExpenses, 2);
        $calculatedAdSpend = $calculatedExpensesByCategory['ads'];

        // --- ACCOUNTS RECEIVABLE ---
        // Orders with boxes that haven't been fully paid yet (not cancelled).
        // Deliberately NOT scoped to the selected month: an unpaid order stays
        // outstanding until it's actually paid, so it must ROLL OVER across months.
        // If we filtered by created_at (as the other cards do), June's still-unpaid
        // orders would vanish when you look at July — understating what's truly owed.
        // AR is a running balance, not a per-month figure, so it's always cumulative
        // (same as the all-time branch below).
        $accountsReceivable = $this->calculateAccountsReceivable();

        // === ALL TIME MODE ===
        if ($period === 'all') {
            $manualMetrics = MonthlyManualMetric::where('is_manual_mode', true)->get();
            $manualRevenue = $manualMetrics->sum('total_revenue');

            // Revenue from all fully paid orders + pending deposits
            // Use COALESCE to fall back to deposit_amount if amount_paid is null
            // Manual months are EXCLUDED here: their revenue arrives via
            // $manualRevenue below, so counting the orders too double-counts.
            $allPaidOrdersRevenue = $this->excludeManualMonths(
                Order::whereNotNull('paid_at'), 'paid_at')
                ->selectRaw('SUM(COALESCE(amount_paid, deposit_amount, 0)) as total')
                ->value('total') ?? 0;
            $allPendingDepositRevenue = $this->excludeManualMonths(
                Order::whereNotNull('deposit_paid_at')->whereNull('paid_at'), 'deposit_paid_at')
                ->sum('deposit_amount');
            $allShippingRevenue = $allPaidOrdersRevenue + $allPendingDepositRevenue;
            $allServiceFeeUSD = PurchaseRequest::whereIn('status', ['paid', 'purchased'])->where('currency', 'usd')->sum('processing_fee');
            $allServiceFeeMXNDirect = PurchaseRequest::whereIn('status', ['paid', 'purchased'])->where('currency', 'mxn')->sum('processing_fee');
            $allServiceFeeMXN = ($allServiceFeeUSD * 18.00) + $allServiceFeeMXNDirect;
            $allCalculatedRevenue = $allShippingRevenue + $allServiceFeeMXN;

            $totalRevenue = $manualRevenue + $allCalculatedRevenue;

            $manualOrders = $manualMetrics->sum('total_orders');
            $calculatedOrders = Order::count();
            $totalOrders = $manualOrders + $calculatedOrders;

            $totalConversations = MonthlyManualMetric::sum('total_conversations');

            $allExpensesQuery = BusinessExpense::business();
            $allTotalExpenses = $allExpensesQuery->sum('amount');
            $allAdSpend = BusinessExpense::business()->where('category', 'ads')->sum('amount');

            $profit = $totalRevenue - $allTotalExpenses;
            $profitMargin = $totalRevenue > 0 ? ($profit / $totalRevenue) * 100 : 0;

            $allCustomers = User::where('role', 'customer')->count();
            $cac = $allCustomers > 0 ? round($allAdSpend / $allCustomers, 2) : 0;
            $roas = $allAdSpend > 0 ? round($totalRevenue / $allAdSpend, 2) : 0;
            $conversionRate = $totalConversations > 0 ? round(($totalOrders / $totalConversations) * 100, 2) : 0;

            $allPurchaseRequestsCount = PurchaseRequest::count();

            $allPurchasedItemsCount = PurchaseRequestItem::whereHas('purchaseRequest', function ($q) {
                $q->where('status', 'purchased');
            })->sum('quantity');

            // Calculate all-time accounts receivable
            $allTimeAR = $this->calculateAccountsReceivable();

            return [
                'source' => 'combined',
                'revenue' => [
                    'period_total' => round($totalRevenue, 2),
                    'manual_portion' => round($manualRevenue, 2),
                    'calculated_portion' => round($allCalculatedRevenue, 2),
                    'total_all_time' => round($totalRevenue, 2),
                    'shipping_revenue' => round($allShippingRevenue, 2),
                    'service_fee_revenue' => round($allServiceFeeMXN, 2),
                ],
                'expenses' => $calculatedExpensesByCategory,
                'personal_expenses' => $this->personalExpenseBreakdown(),
                'profit' => [
                    'amount' => round($profit, 2),
                    'margin' => round($profitMargin, 2),
                ],
                'accounts_receivable' => $allTimeAR,
                'metrics' => [
                    'total_orders' => $totalOrders,
                    'new_customers' => $allCustomers,
                    'total_conversations' => $totalConversations,
                    'cac' => $cac,
                    'roas' => $roas,
                    'conversion_rate' => $conversionRate,
                    'ad_spend' => $allAdSpend,
                    'purchase_requests_count' => $allPurchaseRequestsCount,
                    'purchased_items_count' => $allPurchasedItemsCount,
                ],
                'manual_metrics' => null,
            ];
        }

        // === SPECIFIC MONTH / PERIOD MODE ===
        $manualMetric = null;
        if ($period === 'month') {
            $manualMetric = MonthlyManualMetric::where('year', $year)
                ->where('month', $month)
                ->first();
        }

        // Check granular manual flags (fall back to is_manual_mode for backward compatibility)
        $isFinancialManual = $manualMetric && ($manualMetric->is_financial_manual || $manualMetric->is_manual_mode);
        $isOrdersManual = $manualMetric && ($manualMetric->is_orders_manual || $manualMetric->is_manual_mode);

        // Determine which revenue and expenses to use
        $revenueToUse = $isFinancialManual ? $manualMetric->total_revenue : $calculatedTotalRevenue;
        $expensesToUse = $isFinancialManual ? $manualMetric->total_expenses : $calculatedTotalExpenses;
        $ordersToUse = $isOrdersManual ? $manualMetric->total_orders : Order::whereNotNull('paid_at')->whereBetween('paid_at', [$start, $end])->count();

        // Conversations always come from manual metric if it exists
        $conversations = $manualMetric ? $manualMetric->total_conversations : 0;

        // Calculate profit and metrics using the appropriate revenue AND expenses
        $profit = $revenueToUse - $expensesToUse;
        $profitMargin = $revenueToUse > 0 ? ($profit / $revenueToUse) * 100 : 0;

        // For CAC/ROAS, we need ad spend - use calculated if financial is manual (since we don't track manual ad spend separately)
        // Or we could use the manual expenses as a proxy... but for now, let's keep ad spend from DB
        $adSpendToUse = $calculatedAdSpend;

        $cac = $newCustomers > 0 ? round($adSpendToUse / $newCustomers, 2) : 0;
        $roas = $adSpendToUse > 0 ? round($revenueToUse / $adSpendToUse, 2) : 0;
        $conversionRate = $conversations > 0 ? round(($ordersToUse / $conversations) * 100, 2) : 0;

        // Determine source based on what's manual
        $source = 'calculated';
        if ($isFinancialManual && $isOrdersManual) {
            $source = 'manual';
        } elseif ($isFinancialManual || $isOrdersManual) {
            $source = 'mixed';
        }

        // Period Breakdowns (always calculated from DB). Fees are dated by
        // PAYMENT (COALESCE(paid_at, created_at)) — expressed as an explicit
        // whereRaw range rather than whereDate/whereMonth on an Expression,
        // which is not reliably wrapped by the query builder.
        // Respects currency: USD fees converted to MXN, MXN fees stay as-is
        $getPurchaseRequestFees = function ($from, $to) {
            $feeDate = self::PR_FEE_DATE;
            $baseQuery = PurchaseRequest::whereIn('status', ['paid', 'purchased'])
                ->whereRaw("$feeDate BETWEEN ? AND ?", [$from, $to]);
            $usdFees = (clone $baseQuery)->where('currency', 'usd')->sum('processing_fee');
            $mxnFees = (clone $baseQuery)->where('currency', 'mxn')->sum('processing_fee');
            return ($usdFees * self::FX) + $mxnFees;
        };

        $todayShipping = Order::whereDate('paid_at', today())->sum('amount_paid');
        $todayFees = $getPurchaseRequestFees(today()->startOfDay(), today()->endOfDay());
        $todayRevenue = $todayShipping + $todayFees;

        $weekStart = now()->startOfWeek();
        $weekEnd = now()->endOfWeek();
        $weekShipping = Order::whereBetween('paid_at', [$weekStart, $weekEnd])->sum('amount_paid');
        $weekFees = $getPurchaseRequestFees($weekStart, $weekEnd);
        $weekRevenue = $weekShipping + $weekFees;

        $currentMonth = now()->month;
        $currentYear = now()->year;
        $monthShipping = Order::whereMonth('paid_at', $currentMonth)->whereYear('paid_at', $currentYear)->sum('amount_paid');
        $monthFees = $getPurchaseRequestFees(now()->startOfMonth(), now()->endOfMonth());
        $monthRevenue = $monthShipping + $monthFees;

        $allTimeUsdFees = PurchaseRequest::whereIn('status', ['paid', 'purchased'])->where('currency', 'usd')->sum('processing_fee');
        $allTimeMxnFees = PurchaseRequest::whereIn('status', ['paid', 'purchased'])->where('currency', 'mxn')->sum('processing_fee');
        $totalRevenueAllTime = Order::sum('amount_paid') + ($allTimeUsdFees * 18) + $allTimeMxnFees;

        // Build expenses response - show manual total if financial is manual, but always include calculated breakdown
        $expensesResponse = $calculatedExpensesByCategory;
        if ($isFinancialManual) {
            $expensesResponse['total'] = round($expensesToUse, 2);
            $expensesResponse['is_manual'] = true;
            $expensesResponse['calculated_total'] = round($calculatedTotalExpenses, 2);
        }

        return [
            'source' => $source,
            'revenue' => [
                'period_total' => round($revenueToUse, 2),
                'is_manual' => $isFinancialManual,
                'calculated_value' => round($calculatedTotalRevenue, 2),
                'today' => round($todayRevenue, 2),
                'this_week' => round($weekRevenue, 2),
                'this_month' => round($monthRevenue, 2),
                'total_all_time' => round($totalRevenueAllTime, 2),
                'breakdown' => [
                    'shipping' => round($shippingRevenue, 2),
                    'service_fees' => round($serviceFeeMXN, 2),
                ]
            ],
            'expenses' => $expensesResponse,
            'personal_expenses' => $this->personalExpenseBreakdown($start, $end),
            'profit' => [
                'amount' => round($profit, 2),
                'margin' => round($profitMargin, 2),
            ],
            'accounts_receivable' => $accountsReceivable,
            'metrics' => [
                'total_orders' => $ordersToUse,
                'total_orders_is_manual' => $isOrdersManual,
                'total_orders_calculated' => Order::whereNotNull('paid_at')->whereBetween('paid_at', [$start, $end])->count(),
                'new_customers' => $newCustomers,
                'total_conversations' => $conversations,
                'cac' => $cac,
                'roas' => $roas,
                'conversion_rate' => $conversionRate,
                'ad_spend' => $adSpendToUse,
                'purchase_requests_count' => $purchaseRequestsCount,
                'purchased_items_count' => $purchasedItemsCount,
            ],
            'manual_metrics' => $manualMetric ? [
                'id' => $manualMetric->id,
                'is_manual_mode' => $manualMetric->is_manual_mode,
                'is_financial_manual' => $manualMetric->is_financial_manual,
                'is_orders_manual' => $manualMetric->is_orders_manual,
                'is_boxes_manual' => $manualMetric->is_boxes_manual,
                'notes' => $manualMetric->notes,
                'last_updated' => $manualMetric->updated_at,
            ] : null,
        ];
    }

    /**
     * Personal expense breakdown (rent/food/misc + total). Tracked separately
     * from business expenses and never counted against business profit.
     * Pass a date window for period mode; omit for all-time.
     */
    private function personalExpenseBreakdown($start = null, $end = null): array
    {
        $q = BusinessExpense::personal();
        if ($start && $end) {
            $q->whereBetween('expense_date', [$start, $end]);
        }

        $rent = round((clone $q)->where('category', 'rent')->sum('amount'), 2);
        $food = round((clone $q)->where('category', 'food')->sum('amount'), 2);
        $misc = round((clone $q)->whereNotIn('category', ['rent', 'food'])->sum('amount'), 2); // every other category, as the chart counts it

        return [
            'rent' => $rent,
            'food' => $food,
            'misc' => $misc,
            'total' => round($rent + $food + $misc, 2),
        ];
    }

    /**
     * Get box size distribution with manual metrics support.
     * Now counts boxes from both the new order_boxes table AND legacy orders.box_size field.
     * Each box's quantity is properly counted (e.g., 2x Medium = 2 medium boxes).
     */
    private function getBoxDistribution(array $dateRanges, int $year, int $month, string $period): array
    {
        $start = $dateRanges['start'];
        $end = $dateRanges['end'];

        if ($period === 'all') {
            $manualMetrics = MonthlyManualMetric::where('is_manual_mode', true)->get();

            $manualBoxes = [
                'extra-small' => $manualMetrics->sum('boxes_extra_small'),
                'small' => $manualMetrics->sum('boxes_small'),
                'medium' => $manualMetrics->sum('boxes_medium'),
                'large' => $manualMetrics->sum('boxes_large'),
                'extra-large' => $manualMetrics->sum('boxes_extra_large'),
            ];

            // Count boxes from the new order_boxes table (sum of quantities by size)
            $newBoxCounts = $this->getBoxCountsFromOrderBoxes();

            // Count legacy boxes from orders that don't have entries in order_boxes
            $legacyBoxCounts = $this->getLegacyBoxCounts();

            $calculatedBoxes = [
                'extra-small' => $newBoxCounts['extra-small'] + $legacyBoxCounts['extra-small'],
                'small' => $newBoxCounts['small'] + $legacyBoxCounts['small'],
                'medium' => $newBoxCounts['medium'] + $legacyBoxCounts['medium'],
                'large' => $newBoxCounts['large'] + $legacyBoxCounts['large'],
                'extra-large' => $newBoxCounts['extra-large'] + $legacyBoxCounts['extra-large'],
            ];

            $totalBoxes = [
                'extra-small' => $manualBoxes['extra-small'] + $calculatedBoxes['extra-small'],
                'small' => $manualBoxes['small'] + $calculatedBoxes['small'],
                'medium' => $manualBoxes['medium'] + $calculatedBoxes['medium'],
                'large' => $manualBoxes['large'] + $calculatedBoxes['large'],
                'extra-large' => $manualBoxes['extra-large'] + $calculatedBoxes['extra-large'],
            ];

            // Count orders without any box selection
            $ordersWithNewBoxes = OrderBox::distinct('order_id')->pluck('order_id');
            $notSelected = Order::whereNull('box_size')
                ->whereNotIn('id', $ordersWithNewBoxes)
                ->count();

            return [
                'source' => 'combined',
                'extra-small' => $totalBoxes['extra-small'],
                'small' => $totalBoxes['small'],
                'medium' => $totalBoxes['medium'],
                'large' => $totalBoxes['large'],
                'extra-large' => $totalBoxes['extra-large'],
                'not_selected' => $notSelected,
                'total' => array_sum($totalBoxes),
            ];
        }

        $manualMetric = MonthlyManualMetric::where('year', $year)
            ->where('month', $month)
            ->first();

        // Check granular flag (fall back to is_manual_mode for backward compatibility)
        $isBoxesManual = $manualMetric && ($manualMetric->is_boxes_manual || $manualMetric->is_manual_mode);

        // Always calculate the DB values for reference
        $newBoxCounts = $this->getBoxCountsFromOrderBoxes($start, $end);
        $legacyBoxCounts = $this->getLegacyBoxCounts($start, $end);

        $calculatedBoxes = [
            'extra-small' => $newBoxCounts['extra-small'] + $legacyBoxCounts['extra-small'],
            'small' => $newBoxCounts['small'] + $legacyBoxCounts['small'],
            'medium' => $newBoxCounts['medium'] + $legacyBoxCounts['medium'],
            'large' => $newBoxCounts['large'] + $legacyBoxCounts['large'],
            'extra-large' => $newBoxCounts['extra-large'] + $legacyBoxCounts['extra-large'],
        ];

        $ordersWithNewBoxes = OrderBox::whereHas('order', function ($q) use ($start, $end) {
            $q->whereNotNull('paid_at')->whereBetween('paid_at', [$start, $end]);
        })->distinct('order_id')->pluck('order_id');

        $notSelected = Order::whereNotNull('paid_at')
            ->whereBetween('paid_at', [$start, $end])
            ->whereNull('box_size')
            ->whereNotIn('id', $ordersWithNewBoxes)
            ->count();

        if ($isBoxesManual) {
            return [
                'source' => 'manual',
                'is_manual' => true,
                'extra-small' => $manualMetric->boxes_extra_small,
                'small' => $manualMetric->boxes_small,
                'medium' => $manualMetric->boxes_medium,
                'large' => $manualMetric->boxes_large,
                'extra-large' => $manualMetric->boxes_extra_large,
                'not_selected' => 0,
                'total' => $manualMetric->total_boxes,
                'calculated' => [
                    'extra-small' => $calculatedBoxes['extra-small'],
                    'small' => $calculatedBoxes['small'],
                    'medium' => $calculatedBoxes['medium'],
                    'large' => $calculatedBoxes['large'],
                    'extra-large' => $calculatedBoxes['extra-large'],
                    'not_selected' => $notSelected,
                    'total' => array_sum($calculatedBoxes),
                ],
            ];
        }

        return [
            'source' => 'calculated',
            'is_manual' => false,
            'extra-small' => $calculatedBoxes['extra-small'],
            'small' => $calculatedBoxes['small'],
            'medium' => $calculatedBoxes['medium'],
            'large' => $calculatedBoxes['large'],
            'extra-large' => $calculatedBoxes['extra-large'],
            'not_selected' => $notSelected,
            'total' => array_sum($calculatedBoxes),
        ];
    }

    /**
     * Get box counts from the new order_boxes table.
     * Sums quantities by box_size.
     */
    private function getBoxCountsFromOrderBoxes(?string $start = null, ?string $end = null): array
    {
        $query = OrderBox::query();

        if ($start && $end) {
            $query->whereHas('order', function ($q) use ($start, $end) {
                $q->whereNotNull('paid_at')->whereBetween('paid_at', [$start, $end]);
            });
        }

        $counts = $query->select('box_size', DB::raw('SUM(quantity) as total'))
            ->groupBy('box_size')
            ->pluck('total', 'box_size')
            ->toArray();

        return [
            'extra-small' => (int) ($counts['extra-small'] ?? 0),
            'small' => (int) ($counts['small'] ?? 0),
            'medium' => (int) ($counts['medium'] ?? 0),
            'large' => (int) ($counts['large'] ?? 0),
            'extra-large' => (int) ($counts['extra-large'] ?? 0),
        ];
    }

    /**
     * Get box counts from legacy orders.box_size field.
     * Only counts orders that DON'T have entries in order_boxes table.
     */
    private function getLegacyBoxCounts(?string $start = null, ?string $end = null): array
    {
        // Get order IDs that have entries in the new order_boxes table
        $ordersWithNewBoxes = OrderBox::distinct('order_id')->pluck('order_id');

        $query = Order::whereNotNull('box_size')
            ->whereNotIn('id', $ordersWithNewBoxes);

        if ($start && $end) {
            $query->whereNotNull('paid_at')->whereBetween('paid_at', [$start, $end]);
        }

        $counts = $query->select('box_size', DB::raw('COUNT(*) as total'))
            ->groupBy('box_size')
            ->pluck('total', 'box_size')
            ->toArray();

        return [
            'extra-small' => (int) ($counts['extra-small'] ?? 0),
            'small' => (int) ($counts['small'] ?? 0),
            'medium' => (int) ($counts['medium'] ?? 0),
            'large' => (int) ($counts['large'] ?? 0),
            'extra-large' => (int) ($counts['extra-large'] ?? 0),
        ];
    }

    /**
     * Get today's activity
     */
    private function getTodayActivity(): array
    {
        return [
            'orders_created' => Order::whereDate('created_at', today())->count(),
            'orders_completed' => Order::whereDate('completed_at', today())->count(),
            'packages_arrived' => OrderItem::whereDate('arrived_at', today())->count(),
            'invoices_sent' => Order::whereDate('quote_sent_at', today())->count(),
            'payments_received' => Order::whereDate('paid_at', today())->count(),
            'orders_shipped' => Order::whereDate('shipped_at', today())->count(),
            'orders_delivered' => Order::whereDate('delivered_at', today())->count(),
            'revenue' => round(Order::whereDate('paid_at', today())->sum('amount_paid'), 2),
        ];
    }

    /**
     * Get this week's activity
     */
    private function getWeekActivity(): array
    {
        $start = now()->startOfWeek();
        $end = now()->endOfWeek();

        return [
            'orders_created' => Order::whereBetween('created_at', [$start, $end])->count(),
            'packages_arrived' => OrderItem::whereBetween('arrived_at', [$start, $end])->count(),
            'invoices_sent' => Order::whereBetween('quote_sent_at', [$start, $end])->count(),
            'payments_received' => Order::whereBetween('paid_at', [$start, $end])->count(),
            'orders_shipped' => Order::whereBetween('shipped_at', [$start, $end])->count(),
            'revenue' => round(Order::whereBetween('paid_at', [$start, $end])->sum('amount_paid'), 2),
        ];
    }

    /**
     * Get items requiring urgent attention
     */
    private function getUrgentItems(): array
    {
        return [
            'overdue_packages' => OrderItem::with(['order.user'])
                ->overdue()
                ->limit(10)
                ->get()
                ->map(fn($item) => [
                    'id' => $item->id,
                    'order_number' => $item->order->order_number,
                    'customer_name' => $item->order->user->name,
                    'product_name' => $item->product_name,
                    'estimated_delivery_date' => $item->estimated_delivery_date,
                    'days_overdue' => now()->diffInDays($item->estimated_delivery_date),
                ]),
            'expired_invoices' => Order::with('user')
                ->status(Order::STATUS_AWAITING_PAYMENT)
                ->where('quote_expires_at', '<', now())
                ->limit(10)
                ->get()
                ->map(fn($order) => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'customer_name' => $order->user->name,
                    'quoted_amount' => $order->quoted_amount,
                    'expired_at' => $order->quote_expires_at,
                    'days_expired' => now()->diffInDays($order->quote_expires_at),
                ]),
        ];
    }

    /**
     * Get performance metrics
     */
    private function getPerformanceMetrics(): array
    {
        return [
            'average_processing_time_days' => round(
                Order::whereNotNull('processing_started_at')
                    ->whereNotNull('shipped_at')
                    ->selectRaw('AVG(DATEDIFF(shipped_at, processing_started_at)) as avg_days')
                    ->value('avg_days') ?? 0,
                1
            ),
            'average_delivery_time_days' => round(
                Order::whereNotNull('shipped_at')
                    ->whereNotNull('delivered_at')
                    ->selectRaw('AVG(DATEDIFF(delivered_at, shipped_at)) as avg_days')
                    ->value('avg_days') ?? 0,
                1
            ),
            'average_items_per_order' => round(
                OrderItem::selectRaw('COUNT(*) / COUNT(DISTINCT order_id) as avg_items')
                    ->value('avg_items') ?? 0,
                1
            ),
            'average_weight_per_order_kg' => round(
                Order::whereNotNull('total_weight')->avg('total_weight') ?? 0,
                2
            ),
        ];
    }

    /**
     * Calculate accounts receivable - unpaid orders that have boxes.
     * These are orders where customers owe money (box selected but not fully paid).
     * Subtracts any deposits already paid to get the true outstanding amount.
     */
    private function calculateAccountsReceivable(?string $start = null, ?string $end = null): array
    {
        // Mirror the admin Orders page "Pending payment" filter EXACTLY, so the
        // dashboard's Cuentas por Cobrar reconciles with that list one-for-one.
        // Per order (see getOrderPendingBalance in pages/app/admin/orders/index.vue):
        //   - if paid_at is set        -> 0 (final payment was made)
        //   - box total = sum(box.box_price) or legacy box_price; if 0 -> not outstanding
        //   - pending = box total - amount_paid   (amount_paid already includes any deposit)
        //   - only orders with pending > 0 count, toward both the total and the count
        // Not scoped by month: an unpaid order stays outstanding until it's actually
        // paid, so this is a running balance — the same all-time view the orders list
        // shows by default. (Optional date window kept for any caller that passes one.)
        $query = Order::whereNull('paid_at')
            ->where(function ($q) {
                $q->whereHas('boxes')
                    ->orWhereNotNull('box_price');
            })
            ->with('boxes');

        if ($start && $end) {
            $query->whereBetween('created_at', [$start, $end]);
        }

        $totalAmount = 0;
        $count = 0;
        foreach ($query->get() as $order) {
            // Box total — sum of box_price (NOT × quantity), matching the orders page.
            $totalPrice = $order->boxes->isNotEmpty()
                ? (float) $order->boxes->sum(fn ($b) => (float) $b->box_price)
                : (float) ($order->box_price ?? 0);

            if ($totalPrice <= 0) {
                continue;
            }

            $pending = $totalPrice - (float) ($order->amount_paid ?? 0);
            if ($pending > 0) {
                $totalAmount += $pending;
                $count++;
            }
        }

        return [
            'total' => round($totalAmount, 2),
            'count' => $count,
        ];
    }
}
