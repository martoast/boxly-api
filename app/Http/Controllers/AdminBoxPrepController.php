<?php

namespace App\Http\Controllers;

use App\Mail\OrderConsolidatedInvoice;
use App\Models\BoxPrepBill;
use App\Models\Order;
use App\Models\User;
use App\Services\BoxInvoicer;
use Illuminate\Http\Request;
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
            [$code, $msg] = $plan['refusal'];
            return $this->refuse(422, $code, $msg);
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
                    'status' => Order::STATUS_PACKAGES_COMPLETE,
                    'order_type' => 'shipping',
                    'delivery_address' => $plan['address'],
                ]);
            } else {
                $target = $orders[$plan['orders'][0]->id];
                foreach (array_slice($plan['orders'], 1) as $src) {
                    $source = $orders[$src->id];
                    foreach ($source->items as $item) { $item->order_id = $target->id; $item->save(); }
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
                [$invoiceId, $link] = $invoicer->sendInvoice($target, $priced, $stripe, "boxprep:{$key}");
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
            if ($invoiceId) {
                try { $invoicer->voidUnpaid($invoiceId, $stripe); } catch (\Throwable $ignored) {}
            }
            Log::error('box-prep bill failed', ['customer_id' => $customer->id, 'key' => $key, 'error' => $e->getMessage()]);
            $code = in_array($e->getMessage(), ['invoice_paid', 'order_paid'], true) ? $e->getMessage() : 'billing_failed';
            return $this->refuse($code === 'billing_failed' ? 502 : 422, $code, $code === 'billing_failed' ? 'Billing failed; nothing was changed: ' . $e->getMessage() : 'The order or its invoice is already paid; nothing was changed.');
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
            return ['refusal' => ['open_invoice_exists', "Customer already has an unpaid invoice on order {$unpaid->order_number}. Send replace_invoice=true to void it and bill again."]];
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
                return ['refusal' => ['deposit_paid', "Order {$o->order_number} has a paid deposit; billing the box again would charge twice. A person must decide."]];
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

    /**
     * What Erick wrote matches the customer — the guard stops a different PERSON, never a misspelling (Henry 2026-12-08, Erick's real
     * week: "Areli Peñalazo" = Arely Peñaloza, "Paulette Mataflores" = Polet Mata Flores, "Llesenia Belasquez" = Yesenia Velázquez,
     * "María Sánchez López" = Maria Lopez whose email holds "sanchezlopez"):
     *  - the same phone (last 10 digits) or email matches at once;
     *  - by name: the FIRST written word must be the customer's first name (Alma never passes for Paulette/Polet), and every written
     *    word must be a customer name word, two of them run together ("mataflores"), or part of the email's local part — compared
     *    after Spanish sound folding (ll/y, v/b, silent h, z/s/c, qu/k, x/j, au/o, doubled letters) and allowing a near-typo
     *    (edit distance up to 25% on words of 4+ letters).
     */
    public static function expectMatches(User $customer, array $expect): bool
    {
        $digits = fn ($p) => substr(preg_replace('/\D+/', '', (string) $p), -10);
        if (! empty($expect['phone']) && strlen($digits($expect['phone'])) === 10 && $digits($expect['phone']) === $digits($customer->phone)) return true;
        if (! empty($expect['email']) && strcasecmp(trim($expect['email']), trim((string) $customer->email)) === 0) return true;
        if (empty($expect['name'])) return false;
        $words = fn ($s) => preg_split('/[^a-z0-9]+/', strtolower(\Illuminate\Support\Str::ascii((string) $s)), -1, PREG_SPLIT_NO_EMPTY);
        $want = array_values(array_filter($words($expect['name']), fn ($w) => strlen($w) > 2 && ! in_array($w, ['boxly', 'del', 'las', 'los'], true)));
        $have = $words($customer->name);
        if (! $want || ! $have) return false;
        $email = preg_replace('/[^a-z]+/', '', strtolower(\Illuminate\Support\Str::ascii(strstr((string) $customer->email, '@', true) ?: '')));
        $pairs = [];
        for ($i = 0; $i + 1 < count($have); $i++) $pairs[] = $have[$i] . $have[$i + 1];
        // …and never the other gender's name: María / Mario, Daniela / Danielo differ only by the last vowel a/o — two people
        $fa = self::fold($want[0]); $fb = self::fold($have[0]);
        if (strlen($fa) === strlen($fb) && substr($fa, 0, -1) === substr($fb, 0, -1) && $fa !== $fb && in_array(substr($fa, -1) . substr($fb, -1), ['ao', 'oa'], true)) return false;
        $first = self::wordMatches($want[0], [$have[0]], '');
        if (! $first) return false;
        foreach ($want as $w) {
            if (! self::wordMatches($w, array_merge($have, $pairs), $email)) return false;
        }
        return true;
    }

    /** One written word against the customer's words (and the email's local part): sound-folded, a near-typo allowed. */
    private static function wordMatches(string $w, array $have, string $email): bool
    {
        $fw = self::fold($w);
        foreach ($have as $h) {
            $fh = self::fold($h);
            if ($fw === $fh) return true;
            $len = max(strlen($fw), strlen($fh));
            if (min(strlen($fw), strlen($fh)) >= 4 && levenshtein($fw, $fh) <= floor($len * 0.25)) return true;
        }
        // a word of 4+ letters inside the email's local part ("sanchez" in sanchezlopez@…), folded or not
        return strlen($w) >= 4 && $email !== '' && (str_contains($email, $w) || str_contains(self::fold($email), $fw));
    }

    /** Spanish sound-alikes made equal: ll→y, v→b, silent h, z / soft c → s, qu / hard c → k, x → j, au → o, doubled letters once. */
    private static function fold(string $w): string
    {
        $w = strtolower($w);
        $w = str_replace(['ll', 'au', 'qu', 'ce', 'ci', 'ch'], ['y', 'o', 'k', 'se', 'si', '#'], $w);
        $w = str_replace('h', '', $w);
        $w = str_replace('#', 'ch', $w);
        $w = strtr($w, ['v' => 'b', 'z' => 's', 'c' => 'k', 'x' => 'j', 'w' => 'u']);
        $w = preg_replace('/(.)\1+/', '$1', $w);
        return preg_replace('/y$/', 'i', $w);
    }

    private static function addressLine(?array $a): ?string
    {
        if (! $a) return null;
        if (! empty($a['full_address'])) return $a['full_address'];
        $line = trim(implode(', ', array_filter([trim(($a['street'] ?? '') . ' ' . ($a['exterior_number'] ?? '') . (! empty($a['interior_number']) ? ' Int. ' . $a['interior_number'] : '')), $a['colonia'] ?? null, $a['municipio'] ?? null, $a['estado'] ?? null, ! empty($a['postal_code']) ? 'CP ' . $a['postal_code'] : null])), ', ');
        return $line ?: null;
    }

    private function refuse(int $status, string $code, string $message)
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message], $status);
    }
}
