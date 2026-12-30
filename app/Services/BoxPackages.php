<?php

namespace App\Services;

use App\Models\LabelScan;
use App\Models\Order;
use App\Models\OrderBoxCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "Llegaron 9 paquetes para Sandra": how many packages were scanned for the customer of an order, in San Diego or Tijuana, since the order before
 * it shipped. A help while looking whether everything is in the photos, never a rule: when it is not certain there is no number at all.
 */
class BoxPackages
{
    /**
     * @param Collection<Order> $orders
     * @return array [order id => how many]; an order that is not there: none, or not certain
     */
    public function counts(Collection $orders): array
    {
        $people = $orders->pluck('user_id')->filter()->unique()->values();
        if ($people->isEmpty()) return [];
        $theirs = Order::whereIn('user_id', $people)->where('status', '!=', Order::STATUS_CANCELLED)->get(['id', 'user_id', 'status', 'planned_ship_date', 'created_at'])->groupBy('user_id');
        // "likely": the label may be this customer's and nobody has said so yet
        $scans = LabelScan::where(fn ($q) => $q->whereIn('user_id', $people)->orWhere(fn ($q) => $q->where('match_status', 'likely')->whereIn('suggested_user_id', $people)))
            ->orderBy('id')->get(['id', 'user_id', 'suggested_user_id', 'match_status', 'tracking_number', 'other_tracking', 'created_at']);
        $packed = OrderBoxCheck::whereIn('order_id', $theirs->flatten()->pluck('id'))->whereNull('undone_at')->groupBy('order_id')->selectRaw('order_id, MAX(confirmed_at) as at')->pluck('at', 'order_id');

        $out = [];
        foreach ($orders as $o) {
            $n = $this->count($o, $theirs[$o->user_id] ?? collect(), $scans->filter(fn ($s) => (int) ($s->user_id ?? $s->suggested_user_id) === (int) $o->user_id), $packed);
            if ($n) $out[$o->id] = $n;
        }

        return $out;
    }

    private function count(Order $order, Collection $orders, Collection $scans, Collection $packed): ?int
    {
        $ends = fn (Order $o) => Carbon::parse($o->planned_ship_date->toDateString() . ' 23:59:59', BoxPhotoView::TZ)->utc();
        $today = Carbon::now(BoxPhotoView::TZ)->toDateString();
        $day = $order->planned_ship_date?->toDateString() ?? $today;
        $others = $orders->where('id', '!=', $order->id);
        $before = $others->filter(fn ($o) => $o->planned_ship_date && $o->planned_ship_date->toDateString() < $day)->sortBy(fn ($o) => [$o->planned_ship_date->toDateString(), $o->id])->last();
        // since that one was packed; not known: since its shipping day was over
        $since = $before ? (isset($packed[$before->id]) ? Carbon::parse($packed[$before->id], 'UTC') : $ends($before)) : null;
        // another order that is open at the same time: a package can be of either
        $open = $others->reject(fn ($o) => in_array($o->status, [Order::STATUS_SHIPPED, Order::STATUS_DELIVERED], true))
            ->contains(fn ($o) => $o->planned_ship_date ? $o->planned_ship_date->toDateString() === $day : (! $since || $o->created_at?->isAfter($since)));
        if ($open) return null;
        $until = $day < $today ? $ends($order) : now();
        $mine = $scans->filter(fn ($s) => $s->created_at && (! $since || $s->created_at->isAfter($since)) && ! $s->created_at->isAfter($until) && ! in_array($s->match_status, LabelScan::DISMISSED, true));
        // to be confirmed by a person, or without a number (the same package may have been scanned in both warehouses)
        if ($mine->contains(fn ($s) => ! $s->user_id || $s->match_status === 'likely' || ! $s->tracking_number)) return null;

        return count($this->packages($mine));
    }

    /** One package has one label with one or more numbers, and it is scanned in each warehouse: any number in common is the same package. */
    private function packages(Collection $scans): array
    {
        $packages = [];
        foreach ($scans as $s) {
            $numbers = array_filter(array_map(fn ($n) => is_scalar($n) ? strtoupper(preg_replace('/[^a-z0-9]/i', '', (string) $n)) : '', [$s->tracking_number, ...array_values($s->other_tracking ?? [])]));
            $same = array_filter($packages, fn ($p) => array_intersect($p, $numbers));
            $packages = [...array_diff_key($packages, $same), array_merge($numbers, ...array_values($same))];
        }

        return $packages;
    }
}
