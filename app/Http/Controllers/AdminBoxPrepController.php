<?php

namespace App\Http\Controllers;

use App\Mail\OrderConsolidatedInvoice;
use App\Models\BoxPrepBill;
use App\Models\Order;
use App\Models\User;
use App\Services\BoxInvoicer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * BOX PREP IN ONE SHOT (2026-12-08, Alex: Erick's daily box prep must bill right the first time). Suite used to bill a customer
 * with 4-6 calls (find orders → merge/reuse/create → mark arrived → status → consolidate); a failure half way left a half-prepared
 * order, the open-order choice was guessed from status, and a wrong match billed the wrong customer (26SGAQZH, Alma for Polet).
 *
 * POST /admin/box-prep/bill: Boxly decides the order and does everything in ONE transaction, the Stripe invoice last.
 *  - expect: what Erick wrote (name / phone / email). It must match the customer or nothing happens (409 wrong_customer).
 *  - the order: open SHIPPING orders in awaiting_packages / packages_complete → 0: a fresh one, 1: that one, 2+: merged into the
 *    oldest. A collecting order (still being built in the app) is never touched. An unpaid awaiting_payment order is refused
 *    (open_invoice_exists) unless replace_invoice, which voids its invoice and bills it again. Paid / processing / shipped are
 *    never touched. A paid legacy deposit is refused (deposit_paid): the box would be billed twice.
 *  - the address: the order's, else the request's delivery_address, else the customer's profile, else their last order's;
 *    none → no_shipping_address (Jesús's message needs it).
 *  - idempotency_key: the same key returns the same result and never bills twice (the key also goes to Stripe).
 *  - dry_run: no writes, no invoice, no email — the plan, the warnings and Jesús's data.
 */
class AdminBoxPrepController extends Controller
{
    private const OPEN = [Order::STATUS_AWAITING_PACKAGES, Order::STATUS_PACKAGES_COMPLETE];

    public function bill(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'required|integer|exists:users,id',
            'expect' => 'required|array',
            'expect.name' => 'nullable|string|max:255',
            'expect.phone' => 'nullable|string|max:40',
            'expect.email' => 'nullable|string|max:255',
            'boxes' => 'required|array|min:1',
            'boxes.*.stripe_price_id' => 'required|string',
            'boxes.*.quantity' => 'nullable|integer|min:1|max:20',
            'boxes.*.price' => 'nullable|numeric|min:0',
            'boxes.*.length' => 'nullable|numeric|min:0|max:999999.99',
            'boxes.*.width' => 'nullable|numeric|min:0|max:999999.99',
            'boxes.*.height' => 'nullable|numeric|min:0|max:999999.99',
            'boxes.*.weight' => 'nullable|numeric|min:0|max:999999.99',
            'ship_date' => 'required|date',
            'payment_method' => 'nullable|in:stripe,manual_transfer',
            'idempotency_key' => 'nullable|string|max:120',
            'dry_run' => 'nullable|boolean',
            'notify' => 'nullable|boolean',
            'replace_invoice' => 'nullable|boolean',
            'delivery_address' => 'nullable|array',
        ]);
        $dry = $request->boolean('dry_run');
        $key = $data['idempotency_key'] ?? null;
        if (! $dry && ! $key) {
            return $this->refuse(422, 'idempotency_key_required', 'A real billing needs an idempotency_key (a retry must never bill twice).');
        }
        // THE SAME KEY, THE SAME RESULT — never a second invoice
        if (! $dry && ($prev = BoxPrepBill::where('idempotency_key', $key)->first())) {
            if ((int) $prev->customer_id !== (int) $data['customer_id']) {
                return $this->refuse(409, 'idempotency_key_reused', "This idempotency_key was already used for customer #{$prev->customer_id}.");
            }
            return response()->json(array_merge($prev->response, ['idempotent_replay' => true]));
        }

        $customer = User::findOrFail($data['customer_id']);
        $expect = array_filter($data['expect'] ?? [], fn ($v) => is_string($v) && trim($v) !== '');
        if (! $expect) {
            return $this->refuse(422, 'expect_required', 'Say who the box is for (expect.name, phone or email, as Erick wrote it).');
        }
        if (! self::expectMatches($customer, $expect)) {
            return $this->refuse(409, 'wrong_customer', "Customer #{$customer->id} is {$customer->name} ({$customer->phone}, {$customer->email}), which does not match what was written ("
                . implode(' / ', $expect) . '). Nothing was billed.');
        }

        $plan = $this->plan($customer, $data);
        if (isset($plan['refusal'])) {
            [$code, $msg, $info] = $plan['refusal'] + [2 => null];
            return $this->refuse(422, $code, $msg, $info);
        }

        $stripe = BoxInvoicer::stripe();
        $invoicer = new BoxInvoicer();
        try {
            $priced = $invoicer->entries($data['boxes'], $stripe);
        } catch (\InvalidArgumentException $e) {
            return $this->refuse(422, 'invalid_box_price', $e->getMessage());
        }

        $jesus = fn (?Order $o) => [
            'name' => $customer->name,
            'phone' => $customer->phone,
            'address' => self::addressLine($plan['address']),
            'delivery_address' => $plan['address'],
            'ship_date' => $data['ship_date'],
            'boxes' => array_map(fn ($e) => ['name' => $e['box_name'], 'quantity' => $e['quantity'], 'length' => $e['length'], 'width' => $e['width'], 'height' => $e['height'], 'weight' => $e['weight']], $priced['entries']),
            'order_number' => $o?->order_number,
        ];
        $summary = [
            'order' => $plan['action'],
            'order_numbers' => array_map(fn ($o) => $o->order_number, $plan['orders']),
            'merged_from' => array_map(fn ($o) => $o->order_number, array_slice($plan['orders'], 1)),
            'items_to_mark_arrived' => $plan['to_arrive'],
            'not_yet_arrived' => $plan['not_yet_arrived'],
            'boxes' => $priced['entries'],
            'total' => $priced['total'],
            'currency' => strtoupper($priced['currency']),
        ];
        if ($dry) {
            return response()->json(['success' => true, 'dry_run' => true, 'plan' => $summary, 'warnings' => $plan['warnings'], 'jesus' => $jesus($plan['orders'][0] ?? null)]);
        }

        $paymentMethod = $data['payment_method'] ?? 'stripe';
        $notify = $request->has('notify') ? $request->boolean('notify') : true;
        $invoiceId = null;
        $invoiceTotal = null;
        // Only a success is stored under the key (refusals and failures never are, so a retry after a fix runs for real). The STRIPE
        // key moves on (…:r1, :r2) only when Stripe's state is KNOWN to be clean: a definitive refusal with the half-made invoice
        // voided and confirmed, or a key whose invoice was voided. An unknown outcome (timeout, dropped connection, 5xx) keeps the
        // key: the retry replays the create and continues Stripe's own invoice — never a second live one (Neon, 2026-12-09).
        $attemptKey = "boxprep-attempt:{$key}";
        $attempt = (int) Cache::get($attemptKey, 0);
        DB::beginTransaction();
        try {
            // re-read under a lock: two runs for one customer never interleave
            $orders = Order::whereIn('id', array_map(fn ($o) => $o->id, $plan['orders']))->lockForUpdate()->get()->keyBy('id');
            if ($plan['action'] === 'replace_invoice') {
                $target = $orders[$plan['orders'][0]->id];
                if ($target->paid_at) throw new \RuntimeException('order_paid');
                if ($target->stripe_invoice_id) $invoicer->voidUnpaid($target->stripe_invoice_id, $stripe);
            } elseif ($plan['action'] === 'fresh') {
                $target = Order::create([
                    'user_id' => $customer->id,
                    'order_number' => Order::generateOrderNumber(),
                    'tracking_number' => Order::generateTrackingNumber(), // required in production (2026-12-09: 4 fresh-order bills failed)
                    'status' => Order::STATUS_PACKAGES_COMPLETE,
                    'order_type' => 'shipping',
                    'delivery_address' => $plan['address'],
                ]);
            } else {
                $target = $orders[$plan['orders'][0]->id];
                foreach (array_slice($plan['orders'], 1) as $src) {
                    $source = $orders[$src->id];
                    foreach ($source->items as $item) { $item->order_id = $target->id; $item->save(); }
                    app(\App\Services\BoxPhotos::class)->merge($source, $target); // before its boxes go
                    $source->boxes()->delete();
                    $source->delete();
                }
            }
            if (! $target->delivery_address && $plan['address']) $target->delivery_address = $plan['address'];
            foreach ($target->items()->where('arrived', false)->get() as $item) {
                $item->update(['arrived' => true, 'arrived_at' => now()]);
            }
            $target->refresh();
            if (! $notify) $target->skipShipDateEmail = true;
            $invoicer->applyBoxes($target, $priced, $data['ship_date']);
            if ($paymentMethod === 'stripe') {
                [$invoiceId, $link, $invoiceTotal] = $invoicer->sendInvoice($target, $priced, $stripe, "boxprep:{$key}" . ($attempt ? ":r{$attempt}" : ''));
                $target->stripe_invoice_id = $invoiceId;
                $target->payment_link = $link;
                $target->skipEmailNotifications = true;
                $target->save();
            }
            $response = [
                'success' => true,
                'order_number' => $target->order_number,
                'order_id' => $target->id,
                'order' => $plan['action'],
                'merged_from' => $summary['merged_from'],
                'invoice_id' => $invoiceId,
                'payment_link' => $target->payment_link,
                'boxes' => $priced['entries'],
                'total' => $priced['total'],
                // what STRIPE billed (amount_due), not our own sum: Suite holds Jesús's message if the two differ (Henry 2026-12-09)
                'invoice_total' => $invoiceTotal,
                'currency' => $summary['currency'],
                'items_marked_arrived' => count($plan['to_arrive']),
                'warnings' => $plan['warnings'],
                'jesus' => $jesus($target),
                'idempotent_replay' => false,
            ];
            BoxPrepBill::create(['idempotency_key' => $key, 'customer_id' => $customer->id, 'order_id' => $target->id, 'response' => $response, 'created_by' => $request->user()?->id]);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $fresh = false;
            if ($e instanceof \App\Services\StaleInvoiceKey) $fresh = true;
            elseif ($e instanceof \App\Services\BillingFailed) $fresh = $e->voided;
            elseif (BoxInvoicer::definitive($e)) $fresh = true; // refused at create: no invoice exists
            elseif ($invoiceId) { // Stripe finished, our side failed after: take the invoice back; a fresh key only once that is confirmed
                try { $invoicer->voidUnpaid($invoiceId, $stripe); $fresh = true; } catch (\Throwable $ignored) {}
            }
            if ($fresh) Cache::put($attemptKey, $attempt + 1, now()->addDays(2));
            Log::error('box-prep bill failed', ['customer_id' => $customer->id, 'key' => $key, 'error' => $e->getMessage()]);
            // also in the server output (the app log is a file inside the container; 2026-12-09 failures were invisible)
            Log::channel('stderr')->error('box-prep bill failed', ['customer_id' => $customer->id, 'key' => $key, 'error' => get_class($e) . ': ' . $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
            $code = in_array($e->getMessage(), ['invoice_paid', 'order_paid'], true) ? $e->getMessage() : 'billing_failed';
            // 500, not 502: the DigitalOcean gateway replaces an app's 502 with its own HTML page and the reason was lost (2026-12-09)
            return $this->refuse($code === 'billing_failed' ? 500 : 422, $code, $code === 'billing_failed' ? 'Billing failed; nothing was changed: ' . $e->getMessage() : 'The order or its invoice is already paid; nothing was changed.');
        }

        if ($notify) {
            try { Mail::to($customer)->queue(new OrderConsolidatedInvoice($target, $paymentMethod)); } catch (\Throwable $e) { Log::error('box-prep email failed', ['error' => $e->getMessage()]); }
        }
        Log::info('box-prep billed', ['customer_id' => $customer->id, 'order' => $target->order_number, 'invoice' => $invoiceId, 'action' => $plan['action'], 'key' => $key]);

        return response()->json($response);
    }

    /** The order to bill, its address and what will change — or a refusal. No writes. */
    private function plan(User $customer, array $data): array
    {
        $all = Order::where('user_id', $customer->id)->with('items')->orderBy('created_at')->get();
        $shipping = $all->filter(fn ($o) => ($o->order_type ?? 'shipping') === 'shipping');
        $warnings = [];
        $unpaid = $shipping->first(fn ($o) => $o->status === Order::STATUS_AWAITING_PAYMENT && ! $o->paid_at);
        $open = $shipping->filter(fn ($o) => in_array($o->status, self::OPEN, true))->values();
        if ($all->contains(fn ($o) => $o->status === Order::STATUS_COLLECTING)) {
            $warnings[] = 'collecting_order_untouched';
        }

        if ($unpaid && ! ($data['replace_invoice'] ?? false)) {
            return ['refusal' => ['open_invoice_exists', "Customer already has an unpaid invoice on order {$unpaid->order_number}. Send replace_invoice=true to void it and bill again.",
                ['order_id' => $unpaid->id, 'order_number' => $unpaid->order_number, 'invoice_id' => $unpaid->stripe_invoice_id, 'payment_link' => $unpaid->payment_link]]];
        }
        if ($unpaid) {
            $orders = [$unpaid];
            $action = 'replace_invoice';
        } else {
            $orders = $open->all();
            $action = count($orders) === 0 ? 'fresh' : (count($orders) === 1 ? 'reuse' : 'merge');
        }
        foreach ($orders as $o) {
            if ($o->deposit_paid_at || (float) ($o->amount_paid ?? 0) > 0) {
                return ['refusal' => ['deposit_paid', "Order {$o->order_number} has a paid deposit; billing the box again would charge twice. A person must decide.",
                    ['order_id' => $o->id, 'order_number' => $o->order_number]]];
            }
        }

        $address = $orders[0]->delivery_address ?? null;
        if (! $address && ! empty($data['delivery_address'])) $address = $data['delivery_address'];
        if (! $address && $customer->hasCompleteAddress()) $address = array_filter($customer->address) + ['full_address' => $customer->full_address];
        if (! $address) $address = $all->sortByDesc('created_at')->first(fn ($o) => ! empty($o->delivery_address))?->delivery_address;
        if (! $address) {
            return ['refusal' => ['no_shipping_address', "No delivery address for {$customer->name}: not on the order, not in the request, not on the profile, not on an earlier order."]];
        }

        $items = collect($orders)->flatMap(fn ($o) => $o->items);
        $toArrive = $items->where('arrived', false)->map(fn ($i) => ['id' => $i->id, 'name' => $i->product_name])->values()->all();
        if ($toArrive) $warnings[] = 'items_not_yet_arrived';

        return ['action' => $action, 'orders' => $orders, 'address' => $address, 'to_arrive' => $toArrive, 'not_yet_arrived' => $toArrive, 'warnings' => $warnings];
    }

    /** What Erick wrote matches the customer (App\Services\CustomerNameMatch: the same rule customers/match uses). */
    public static function expectMatches(User $customer, array $expect): bool
    {
        return \App\Services\CustomerNameMatch::expectMatches($customer, $expect);
    }

    private static function addressLine(?array $a): ?string
    {
        if (! $a) return null;
        if (! empty($a['full_address'])) return $a['full_address'];
        $line = trim(implode(', ', array_filter([trim(($a['street'] ?? '') . ' ' . ($a['exterior_number'] ?? '') . (! empty($a['interior_number']) ? ' Int. ' . $a['interior_number'] : '')), $a['colonia'] ?? null, $a['municipio'] ?? null, $a['estado'] ?? null, ! empty($a['postal_code']) ? 'CP ' . $a['postal_code'] : null])), ', ');
        return $line ?: null;
    }

    /** A refusal: {success:false, code, message} plus `data` (the blocking order) when there is one. */
    private function refuse(int $status, string $code, string $message, ?array $data = null)
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message] + ($data ? ['data' => $data] : []), $status);
    }
}
