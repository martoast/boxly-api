<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LabelScan;
use App\Models\User;
use App\Services\CustomerNameMatch;
use App\Services\LabelScanMatcher;
use App\Services\MailboxVisits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Label scans — packages that arrived at the warehouse, read off label photos.
 * The reading happens before this (barcodes on the phone, name via the app's
 * /api/label-read); store() only saves one photo and the package(s) read from it.
 * Mounted under both /admin and /employee.
 *
 * Two warehouses (2026-10-09): every scan records its `location` — san_diego (packages arriving from US
 * carriers) or tijuana (the same packages arriving across the border). A warehouse employee sees, counts,
 * edits and scans ONLY their own warehouse; admins see both (optionally one: location=san_diego|tijuana).
 */
class AdminLabelScanController extends Controller
{
    /**
     * Packages that arrived at the warehouse, newest first — one row per package read off a label photo:
     * recipient_name, tracking_number (exact, from the barcode), carrier, other_tracking, image_url, needs_check
     * (true = a person should look: no barcode, no name, or an unsure read), created_at. Query: search (name /
     * tracking number), needs_check=1, since (ISO date-time: only rows uploaded after it — poll for new arrivals),
     * until (ISO date-time: only rows uploaded before it — with since, one day / week / month), operator
     * (user id of who scanned them), location (san_diego | tijuana — admins; an employee always gets their
     * own warehouse), per_page (default 100), page. Paginated: data.data[], data.total,
     * data.last_page.
     */
    public function index(Request $request)
    {
        $query = $this->forWarehouse($request, LabelScan::with('creator:id,name'));

        if ($since = $request->input('since')) {
            $query->where('created_at', '>', \Illuminate\Support\Carbon::parse($since));
        }

        if ($until = $request->input('until')) {
            $query->where('created_at', '<', \Illuminate\Support\Carbon::parse($until));
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('tracking_number', 'like', "%{$search}%")
                  ->orWhere('recipient_name', 'like', "%{$search}%")
                  ->orWhere('ship_from', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('needs_check')) {
            $query->where('needs_check', true);
        }

        if ($operator = $request->input('operator')) {
            $query->where('created_by', (int) $operator);
        }

        $scans = $query->orderByDesc('id')->paginate((int) $request->input('per_page', 100));

        return response()->json(['success' => true, 'data' => $scans]);
    }

    /**
     * How many packages were scanned — in total, per warehouse day and per operator (who scanned them).
     * Answers "how many did Mauricio scan today?" and feeds the operator's day / week / month / year view.
     * Query: either day (YYYY-MM-DD, one warehouse day) or since + until (ISO date-times); operator (user id:
     * only that person's scans); tz (IANA zone the days are counted in; default America/Los_Angeles — the
     * San Diego warehouse, same clock as America/Tijuana). Returns data.total, data.needs_check,
     * data.per_day [{day, count}] (days with scans, oldest first), data.per_operator [{user_id, name,
     * count}] (most first), data.window {since, until, tz}, data.operator, data.location. Query location
     * (san_diego | tijuana) for admins; a warehouse employee always counts their own warehouse.
     * Admin and warehouse employee.
     */
    public function stats(Request $request)
    {
        $validated = $request->validate([
            'day'      => 'nullable|date_format:Y-m-d|required_without_all:since,until',
            'since'    => 'nullable|date|required_without:day',
            'until'    => 'nullable|date|required_without:day',
            'operator' => 'nullable|integer',
            'tz'       => 'nullable|timezone',
            'location' => 'nullable|in:san_diego,tijuana',
        ]);
        $tz = $validated['tz'] ?? 'America/Los_Angeles';

        if (! empty($validated['day'])) {
            $since = \Illuminate\Support\Carbon::parse($validated['day'], $tz)->startOfDay()->utc();
            $until = $since->copy()->setTimezone($tz)->addDay()->startOfDay()->utc();
        } else {
            $since = \Illuminate\Support\Carbon::parse($validated['since'])->utc();
            $until = \Illuminate\Support\Carbon::parse($validated['until'])->utc();
        }

        $rows = $this->forWarehouse($request, LabelScan::query())
            ->with('creator:id,name')
            ->where('created_at', '>=', $since)
            ->where('created_at', '<', $until)
            ->when($validated['operator'] ?? null, fn ($q, $op) => $q->where('created_by', (int) $op))
            ->get(['created_at', 'needs_check', 'created_by']);

        $perDay = [];
        $perOperator = [];
        foreach ($rows as $row) {
            $day = $row->created_at->copy()->setTimezone($tz)->toDateString();
            $perDay[$day] = ($perDay[$day] ?? 0) + 1;
            $uid = (int) $row->created_by;
            $perOperator[$uid] ??= ['user_id' => $uid, 'name' => $row->creator?->name, 'count' => 0];
            $perOperator[$uid]['count']++;
        }
        ksort($perDay);
        usort($perOperator, fn ($a, $b) => $b['count'] <=> $a['count']);

        return response()->json(['success' => true, 'data' => [
            'total'        => $rows->count(),
            'needs_check'  => $rows->where('needs_check', true)->count(),
            'per_day'      => array_map(fn ($d, $c) => ['day' => $d, 'count' => $c], array_keys($perDay), $perDay),
            'per_operator' => array_values($perOperator),
            'window'       => ['since' => $since->toIso8601String(), 'until' => $until->toIso8601String(), 'tz' => $tz],
            'operator'     => isset($validated['operator']) ? (int) $validated['operator'] : null,
            'location'     => $this->warehouseOf($request),
        ]]);
    }

    /**
     * Save one label photo and the package(s) read from it (multipart: image file, packages = JSON array of
     * {tracking_number, carrier, recipient_name, needs_check, …}, optional batch). Normally called by the
     * label-scans page, which does the reading; a photo showing two labels yields two rows sharing the image.
     * A tracking number the warehouse already has is not saved twice: that row is returned with duplicate=true
     * (and when every package is one, nothing is uploaded: response duplicate=true, status 200).
     *
     * GUIDED PICKUP: visit_id says which one it is of (then the warehouse is that one's, and a visit that cannot take it any more never refuses
     * the label). The answer adds `visit` {id, scanned, added, target, finished} (added 0: a package he already had) and, on each row
     * without a sure customer, `candidates`: up to 3 {id, name, city}. scan_key: the phone's own id of this upload; sent again with
     * the same one, its rows come back as they were, not as duplicates.
     */
    public function store(Request $request)
    {
        // Multipart upload: the packages ride along as one JSON string next to the photo.
        if (is_string($request->input('packages'))) {
            $request->merge(['packages' => json_decode($request->input('packages'), true)]);
        }

        $validated = $request->validate([
            // the photo may come later (POST label-scans/photo): on a weak warehouse signal the reading goes first, ~3 KB, so the
            // box is saved and matched at once; the ~100 KB photo follows in the background (2026-12-13)
            'image'                            => 'nullable|image|mimes:jpeg,jpg,png,webp|max:10240',
            // how long this scan took on the phone (ms, bytes): see the timing column
            'timing'                           => 'nullable|array',
            'batch'                            => 'nullable|string|max:40',
            'visit_id'                         => 'nullable|integer',
            'scan_key'                         => 'nullable|string|max:60',
            'packages'                         => 'required|array|min:1|max:5',
            'packages.*.tracking_number'       => 'nullable|string|max:255',
            'packages.*.carrier'               => 'nullable|string|max:40',
            'packages.*.other_tracking'        => 'nullable|array',
            'packages.*.recipient_name'        => 'nullable|string|max:255',
            'packages.*.suite'                 => 'nullable|string|max:40',
            'packages.*.ship_from'             => 'nullable|string|max:255',
            'packages.*.store_order_numbers'   => 'nullable|array',
            'packages.*.barcodes'              => 'nullable|array',
            'packages.*.model_tracking_read'   => 'nullable|string|max:255',
            'packages.*.confidence'            => 'nullable|string|max:10',
            'packages.*.needs_check'           => 'nullable|boolean',
            // the phone's own label reader (no OpenAI): ranked candidate lines for the recipient
            'packages.*.name_lines'            => 'nullable|array|max:40',
            'packages.*.name_lines.*.text'     => 'required|string|max:255',
            'packages.*.name_lines.*.source'   => 'nullable|string|max:20',
            'packages.*.name_lines.*.score'    => 'nullable|numeric',
            // every rotation the phone read, in its order: tried until one names a customer (B2: rotate until matched)
            'packages.*.passes'                => 'nullable|array|max:4',
            'packages.*.passes.*.name'         => 'nullable|string|max:255',
            'packages.*.passes.*.name_lines'   => 'nullable|array|max:40',
            'packages.*.passes.*.name_lines.*.text'   => 'required|string|max:255',
            'packages.*.passes.*.name_lines.*.source' => 'nullable|string|max:20',
            'packages.*.passes.*.name_lines.*.score'  => 'nullable|numeric',
        ]);

        // Where it was scanned: an employee's own warehouse; an admin says which, default Tijuana — that is where the
        // admins scan (Alex, 2026-10-31: San Diego default mislabelled a whole Tijuana session).
        // Who oversees both says which too; not said, it is his own.
        $user = $request->user();
        $location = $user->onlyWarehouse()
            ?? (in_array($request->input('location'), User::LOCATIONS, true) ? $request->input('location') : ($user->isWarehouseEmployee() ? $user->warehouseLocation() : User::LOCATION_TIJUANA));

        $visits = new MailboxVisits();
        $asked = isset($validated['visit_id']);
        $visit = $visits->accepting($validated['visit_id'] ?? null, $request->user());
        // the PO box is San Diego's: an admin's scan of a visit is never saved as Tijuana for not saying where
        if ($visit) $location = $visit->location;
        elseif ($asked && ! $user->onlyWarehouse() && ! $request->input('location')) $location = User::LOCATION_SAN_DIEGO;
        $scanKey = isset($validated['scan_key']) && MailboxVisits::ready() ? $validated['scan_key'] : null;
        $likely = []; // who else each label could be, from its match
        $respond = function (array $rows, array $more, int $status) use ($visit, $visits, $asked, &$likely) {
            if ($visit) $more['visit'] = $visits->scannedNow($visit, array_map(fn ($r) => $r->id, array_filter($rows, fn ($r) => $r->visit_id === $visit->id && ! $r->duplicate)));
            elseif ($asked) $more['visit'] = null;
            if ($asked) {
                foreach ($rows as $r) {
                    if (! $r->duplicate && ! $r->user_id && in_array($r->match_status, ['none', 'ambiguous', 'likely'], true)) $r->setAttribute('candidates', MailboxVisits::likely($r->recipient_name, [$r->suggested_user_id, ...($likely[$r->id] ?? [])]));
                }
            }

            return response()->json(['success' => true, 'data' => $rows] + $more, $status);
        };

        // A package this warehouse already has (the same box shot twice, two phones, a page reload) is not saved
        // again: its existing row comes back marked `duplicate`. Per warehouse — the San Diego and the Tijuana scan
        // of one box are both real (2026-11-17: 119 doubles in a month, mostly two shots of one label).
        $existing = [];
        foreach ($validated['packages'] as $i => $package) {
            // this very upload, sent again: the phone did not hear that it had arrived
            if ($scanKey && ($row = LabelScan::with('creator:id,name')->where('scan_key', "{$scanKey}#{$i}")->first())) {
                $existing[$i] = $row;
                continue;
            }
            $tracking = trim((string) ($package['tracking_number'] ?? ''));
            if ($tracking !== '' && ($row = LabelScan::with('creator:id,name')->where('location', $location)->where('tracking_number', $tracking)->orderBy('id')->first())) {
                if ($visit && $visits->adopt($visit, $row)) $row->visit_id = $visit->id; // scanned just before Start: he has it, and it counts
                else $row->setAttribute('duplicate', true);
                $existing[$i] = $row;
            }
        }
        if (count($existing) === count($validated['packages'])) {
            return $respond(array_values($existing), array_filter($existing, fn ($r) => $r->duplicate) ? ['duplicate' => true] : [], 200);
        }

        [$path, $url] = [null, null];
        if ($request->hasFile('image')) {
            try {
                [$path, $url] = $this->putPhoto($request->file('image'));
            } catch (\Exception $e) {
                Log::error('Label scan image upload failed', ['error' => $e->getMessage()]);
                return response()->json(['success' => false, 'message' => 'Image upload failed'], 500);
            }
        }
        $timing = $this->cleanTiming($request->input('timing'));

        $rows = [];
        $matcher = null; // the customer each label names (confident matches only): reads every customer, so only when the phone sent no lines (0.2 s a scan)
        // the same upload twice in the same instant: the unique scan_key lets one in, the other gets its row
        $create = function (array $values) {
            try {
                return LabelScan::create($values);
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                return LabelScan::where('scan_key', $values['scan_key'] ?? '')->first() ?? throw $e;
            }
        };
        foreach ($validated['packages'] as $i => $package) {
            if (isset($existing[$i])) {
                $rows[] = $existing[$i];
                continue;
            }
            $rowTiming = $timing;
            // read on the phone (name_lines): the label rule — 2D name first, then the best line, then exactly one customer across the
            // lines; two possible customers stay a question for the card. Otherwise (the old AI read) the old matcher.
            if (! empty($package['name_lines']) || ! empty($package['passes'])) {
                $passes = ! empty($package['passes']) ? $package['passes'] : [['name' => $package['recipient_name'] ?? null, 'name_lines' => $package['name_lines']]];
                [$used, $match, $matchPass] = CustomerNameMatch::pickFromPasses($passes, null);
                // which rotation named the customer (-1: none): with timing.first_priority it shows whether stopping after an upright
                // first read would ever change the name (2026-12-18)
                if ($rowTiming) $rowTiming += ['match_pass' => $matchPass, 'passes_sent' => count($passes)];
                $package['recipient_name'] = $used ?? ($package['recipient_name'] ?? null);
                // LIKELY keeps its one candidate as a suggestion for the card, never as the owner
                $package['match_why'] = $match['why'];
                if ($match['status'] === 'likely') { $package['suggested_user_id'] = $match['user_id']; $match['user_id'] = null; }
            } else {
                $match = ($matcher ??= new LabelScanMatcher())->match($package['recipient_name'] ?? null);
            }
            unset($package['name_lines'], $package['passes']);
            $row = $create([
                ...$package,
                ...($visit ? ['visit_id' => $visit->id] : []),
                ...($scanKey ? ['scan_key' => "{$scanKey}#{$i}"] : []),
                'user_id'      => $match['user_id'],
                'match_status' => $match['status'],
                'needs_check' => (bool) ($package['needs_check'] ?? false),
                'batch'       => $validated['batch'] ?? null,
                'image_path'  => $path,
                'image_url'   => $url,
                'timing'      => $rowTiming,
                'created_by'  => $request->user()->id,
                'location'    => $location,
            ])->load('creator:id,name');
            if ($asked) $likely[$row->id] = $match['candidates'] ?? [];
            $rows[] = $row;
        }

        return $respond($rows, [], 201);
    }

    /**
     * Correct one package: recipient_name, tracking_number, carrier, needs_check (false = checked by a person).
     * Admins may also move it to the other warehouse: location (san_diego | tijuana), and with whole_batch=1
     * every row of the same scanning session moves too, so a session saved under the wrong warehouse is fixed
     * in one go. Response `moved` = how many rows changed warehouse.
     */
    public function update(Request $request, LabelScan $labelScan)
    {
        $this->ensureSameWarehouse($request, $labelScan);
        $validated = $request->validate([
            'tracking_number' => 'sometimes|nullable|string|max:255',
            'carrier'         => 'sometimes|nullable|string|max:40',
            'recipient_name'  => 'sometimes|nullable|string|max:255',
            'suite'           => 'sometimes|nullable|string|max:40',
            'ship_from'       => 'sometimes|nullable|string|max:255',
            'needs_check'     => 'sometimes|boolean',
            'location'        => 'sometimes|in:' . implode(',', User::LOCATIONS),
            'whole_batch'     => 'sometimes|boolean',
            'user_id'         => 'sometimes|nullable|integer|exists:users,id',
            'dismiss'         => 'sometimes|in:' . implode(',', array_keys(LabelScan::DISMISSED)),
        ]);
        $dismiss = $validated['dismiss'] ?? null;
        unset($validated['dismiss']);

        // Only an admin moves scans between warehouses: an employee's scans are always their own warehouse.
        $location = $validated['location'] ?? null;
        $wholeBatch = (bool) ($validated['whole_batch'] ?? false);
        unset($validated['location'], $validated['whole_batch']);
        if ($location && $request->user()->isWarehouseEmployee()) {
            abort(403, 'Only an admin can move a scan to another warehouse.');
        }
        $moved = 0;
        if ($location) {
            $rows = $wholeBatch && $labelScan->batch
                ? LabelScan::where('batch', $labelScan->batch)
                : LabelScan::whereKey($labelScan->id);
            $moved = $rows->where('location', '!=', $location)->update(['location' => $location]);
        }

        // A person correcting the name or tracking has checked the label: clear "Revisar" unless they set it.
        if (! array_key_exists('needs_check', $validated)
            && (array_key_exists('recipient_name', $validated) || array_key_exists('tracking_number', $validated))) {
            $validated['needs_check'] = false;
        }

        // THE CUSTOMER: a person's choice (user_id, or null = "nobody") is kept as 'manual' and never re-matched; a corrected
        // name is matched again unless a person already chose.
        if (array_key_exists('user_id', $validated)) {
            $validated['match_status'] = 'manual';
        } elseif (array_key_exists('recipient_name', $validated) && $labelScan->match_status !== 'manual') {
            $match = (new LabelScanMatcher())->match($validated['recipient_name']);
            $validated['user_id'] = $match['user_id'];
            $validated['match_status'] = $match['status'];
        }
        // NOT A CUSTOMER'S PACKAGE, said by a person at the scanner (not a customer / a return / staff): nobody, never asked about again
        if (array_key_exists('user_id', $validated) || $dismiss) $validated['suggested_user_id'] = null; // a person decided
        if ($dismiss) {
            $validated['user_id'] = null;
            $validated['match_status'] = LabelScan::DISMISSED[$dismiss];
            $validated['needs_check'] = false;
        }
        // A HELD ROW CLEARED BY A PERSON (needs_check true -> false) records when: /label-scans/arrivals returns it in that window too
        if ($labelScan->needs_check && array_key_exists('needs_check', $validated) && $validated['needs_check'] === false) {
            $validated['cleared_at'] = now();
        }
        // in a pickup he can take a tap back at once: the wrong customer must not stay remembered for that name
        if ($labelScan->visit_id && $labelScan->match_status === 'manual' && $labelScan->user_id && array_key_exists('user_id', $validated) && (int) $validated['user_id'] !== (int) $labelScan->user_id) {
            \App\Models\LabelNameAlias::forget($labelScan->recipient_name, (int) $labelScan->user_id);
        }
        if ($validated) {
            $labelScan->update($validated);
        }
        // a person chose the customer: remember what this label name means (the next one with it is sure — see LabelNameAlias)
        if (array_key_exists('user_id', $validated) && $validated['user_id'] && ! $dismiss) {
            \App\Models\LabelNameAlias::remember($labelScan->recipient_name, (int) $validated['user_id']);
        }

        return response()->json(['success' => true, 'data' => $labelScan->fresh()->load('creator:id,name'), 'moved' => $moved]);
    }

    /**
     * WHO COULD THIS BE? (2026-12-08, Alex: fix a doubtful scan at the scanner while the box is in hand.) POST
     * /admin|employee/label-scans/{id}/candidates {q?}. Without q: the customers the label's name could be — the strict rule (the
     * one box prep uses) first, then the loose one, then first name + one more word. With q: a search by name, phone digits (4+)
     * or email. Each: {id, name, city, phone_last4, why} — never the full phone or email (warehouse staff use this). Never a
     * pick: a person taps one, which is PUT {user_id} (match_status 'manual').
     */
    public function candidates(Request $request, LabelScan $labelScan)
    {
        $this->ensureSameWarehouse($request, $labelScan);
        $q = trim((string) ($request->validate(['q' => 'nullable|string|max:100'])['q'] ?? ''));
        // ids first (from the finder's in-memory index), then ONE query for just those customers (was: all ~1,800 per request)
        $ids = []; $why = [];
        $push = function (array $list, string $w) use (&$ids, &$why) { foreach ($list as $id) if ($id && ! isset($why[$id])) { $ids[] = (int) $id; $why[$id] = $w; } };
        if ($q !== '') {
            $push(CustomerNameMatch::search($q, null, 8), 'search');
        } else {
            $name = CustomerNameMatch::stripLabelPrefix($labelScan->recipient_name);
            $push([$labelScan->user_id], 'current');
            $push([$labelScan->suggested_user_id], 'suggested');
            // what the matcher says now (an alias a person confirmed since, a clear suggestion), then everyone the name could be, best first
            $now = CustomerNameMatch::labelMatch($name);
            $push([$now['user_id']], $now['why']);
            $push(array_map(fn ($r) => $r[1]['id'], \App\Services\CustomerFinder::shared()->rank($name, 8)), 'name');
        }
        $ids = array_slice($ids, 0, 8);
        $rows = User::whereIn('id', $ids)->where('role', User::ROLE_CUSTOMER)->get(['id', 'name', 'phone', 'municipio', 'estado'])->keyBy('id');
        $found = [];
        foreach ($ids as $id) {
            if (! ($u = $rows[$id] ?? null)) continue;
            $found[] = ['id' => $u->id, 'name' => $u->name, 'city' => $u->municipio ?: $u->estado,
                'phone_last4' => substr(preg_replace('/\D+/', '', (string) $u->phone), -4) ?: null, 'why' => $why[$id]];
        }

        return response()->json(['success' => true, 'data' => array_slice(array_values($found), 0, 8)]);
    }

    /**
     * MATCH WITHOUT SAVING (2026-12-08, Alex's own iPhone test of the phone reader): POST /admin|employee/label-scans/match-text
     * {passes: [{rotation?, name?, name_lines: [{text, score, source}]}]} → what the upload WOULD decide for the phone's text:
     * {status: matched|likely|ambiguous|none, why, line, customer: {id, name, city} | null, candidates: [{id, name, city}]}. When it is not sure,
     * `likely` has the up to 3 customers to offer for one tap, so nothing else has to be asked.
     */
    public function matchText(Request $request)
    {
        $v = $request->validate([
            'passes'                         => 'required|array|min:1|max:4',
            'passes.*.name'                  => 'nullable|string|max:255',
            'passes.*.name_lines'            => 'nullable|array|max:40',
            'passes.*.name_lines.*.text'     => 'required|string|max:255',
            'passes.*.name_lines.*.source'   => 'nullable|string|max:20',
            'passes.*.name_lines.*.score'    => 'nullable|numeric',
        ]);
        [$line, $m] = CustomerNameMatch::pickFromPasses($v['passes']);
        $finder = \App\Services\CustomerFinder::shared();
        $names = collect(array_filter(array_merge([$m['user_id']], $m['candidates'])))->mapWithKeys(fn ($id) => [$id => $finder->user((int) $id)]);
        $who = fn ($id) => ['id' => $id, 'name' => $names[$id]['name'] ?? null, 'city' => $names[$id]['city'] ?? null];
        return response()->json(['success' => true, 'data' => [
            'status' => $m['status'], 'why' => $m['why'], 'line' => $line,
            'customer' => $m['user_id'] ? $who($m['user_id']) : null,
            'candidates' => array_values(array_map($who, array_slice($m['candidates'], 0, 8))),
            'likely' => $m['status'] === 'matched' ? [] : MailboxVisits::likely($line, [$m['user_id'], ...$m['candidates']]),
        ]]);
    }

    /**
     * EVERY CUSTOMER, TO SEARCH ON THE PHONE while the box is in his hand (2026-12-29): data = [[id, name, city], ...] by name, nothing else about
     * them. Loaded once per session and kept in memory: never stored, by the phone or anything in between. Staff only, like this whole group.
     */
    public function customers()
    {
        $rows = \Illuminate\Support\Facades\DB::table('users')->where('role', User::ROLE_CUSTOMER)->whereNotNull('name')->where('name', '!=', '')
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'municipio', 'estado']);
        // a pickup begins: after a new customer the matching index is built once more (2 to 3 s), now and not while he holds the first unsure label
        \Illuminate\Support\defer(fn () => rescue(fn () => \App\Services\CustomerFinder::shared()));

        return response()->json(['success' => true, 'data' => $rows->map(fn ($u) => [(int) $u->id, trim($u->name), $u->municipio ?: $u->estado])],
            200, ['Cache-Control' => 'no-store, private'], JSON_UNESCAPED_UNICODE);
    }

    /**
     * THE PACKAGES NOBODY HAS SAID WHOSE THEY ARE (Alex 2026-12-30: "it should be his job to know which Ximena that is"): on the home of
     * who oversees both warehouses, until somebody does. From the day it began (config label_scans.ask_from), at most two weeks back: no old
     * backlog. "I don't know" (needs_check) leaves it here; not a customer's, a return and Boxly's own are answers.
     */
    public function toAsk(Request $request)
    {
        $from = max(\Illuminate\Support\Carbon::parse(config('label_scans.ask_from'), 'America/Tijuana')->utc(), now()->subDays(14));
        $rows = LabelScan::when($request->user()->onlyWarehouse(), fn ($q, $loc) => $q->where('location', $loc))->whereNull('user_id')->where('created_at', '>=', $from)
            ->where(fn ($q) => $q->whereNull('match_status')->orWhereNotIn('match_status', ['staff', ...array_values(LabelScan::DISMISSED)]))
            ->orderBy('id')->limit(50)->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($r) => $r->only(['id', 'recipient_name', 'tracking_number', 'carrier', 'location', 'image_url', 'created_at'])
            + ['candidates' => MailboxVisits::likely($r->recipient_name, [$r->suggested_user_id])])]);
    }

    /**
     * THE PHONE READER'S MODEL FILES (2026-12-08). The fine-tuned recognizer learned our customers' names, so it is never a public
     * file (the app's repo is public): it lives PRIVATE in Spaces and only signed-in staff get it, through the API.
     * POST /admin/label-scans/reader-model {name, file} (admin) stores one; GET /admin|employee/label-scans/reader-model/{name}
     * streams it (the phone caches it after the first load).
     */
    const READER_FILES = ['det.onnx', 'cls.onnx', 'rec.onnx', 'dict.txt'];

    public function storeReaderModel(Request $request)
    {
        abort_unless($request->user()?->role === User::ROLE_ADMIN, 403);
        $v = $request->validate(['name' => 'required|in:' . implode(',', self::READER_FILES), 'file' => 'required|file|max:30720']);
        $path = Storage::disk('spaces')->putFileAs('label-reader', $request->file('file'), $v['name'], ['visibility' => 'private']);
        return response()->json(['success' => true, 'data' => ['name' => $v['name'], 'bytes' => $request->file('file')->getSize(), 'sha256' => hash_file('sha256', $request->file('file')->getRealPath()), 'path' => $path]]);
    }

    public function readerModel(string $name)
    {
        abort_unless(in_array($name, self::READER_FILES, true), 404);
        $disk = Storage::disk('spaces');
        abort_unless($disk->exists("label-reader/{$name}"), 404);
        return response()->stream(function () use ($disk, $name) {
            $in = $disk->readStream("label-reader/{$name}");
            fpassthru($in);
            fclose($in);
        }, 200, [
            'Content-Type' => str_ends_with($name, '.txt') ? 'text/plain; charset=utf-8' : 'application/octet-stream',
            'Content-Length' => (string) $disk->size("label-reader/{$name}"),
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** Delete one package row (its photo stays in storage: another row from the same photo may use it). */
    public function destroy(Request $request, LabelScan $labelScan)
    {
        $this->ensureSameWarehouse($request, $labelScan);
        $labelScan->delete();

        return response()->json(['success' => true, 'message' => 'Label scan deleted']);
    }

    /**
     * THE DAY'S ARRIVALS BY CUSTOMER — for the 5 PM WhatsApp (Suite, 2026-11-25). Query: since (ISO date-time, required: rows
     * uploaded after it), until (ISO, default now: up to and including it), location (san_diego | tijuana, default san_diego).
     * Returns data.customers [{user_id, name, phone (E.164, only numbers that look like WhatsApp numbers), scans [...]}],
     * data.unmatched [scan + recipient_name + match_status (ambiguous | none | staff | manual | no_phone)], data.needs_check
     * [scan + recipient_name + user_id: held until a person clears the flag], data.window. A scan: {id (stable), tracking_number,
     * carrier, image_url (public, permanent), image_shared (the photo also shows another package's label: send no photo),
     * scanned_at (upload time, ISO), cleared_at (when a person cleared its needs_check, or null)}. A held row a person cleared
     * comes back in the window its cleared_at falls in too. Read by a token with the 'label-scans:arrivals' ability, or an admin.
     */
    public function arrivals(Request $request)
    {
        $validated = $request->validate([
            'since'    => 'required|date',
            'until'    => 'nullable|date',
            'location' => 'nullable|in:san_diego,tijuana',
        ]);
        $since = \Illuminate\Support\Carbon::parse($validated['since'])->utc();
        $until = isset($validated['until']) ? \Illuminate\Support\Carbon::parse($validated['until'])->utc() : now()->utc();
        $location = $validated['location'] ?? User::LOCATION_SAN_DIEGO;
        $rows = LabelScan::with(['user:id,name,phone,role', 'suggested:id,name'])
            ->where('location', $location)
            // uploaded in the window, or held and cleared by a person in it (same row, same id: callers dedupe by id)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('created_at', '>', $since)->where('created_at', '<=', $until))
                ->orWhere(fn ($w) => $w->where('cleared_at', '>', $since)->where('cleared_at', '<=', $until)))
            ->orderBy('id')
            ->get();
        // a photo that holds several labels shows other people's names: counted over every row that uses it
        $photoUses = $rows->isEmpty() ? collect() : LabelScan::whereIn('image_url', $rows->pluck('image_url')->filter()->unique()->values())
            ->selectRaw('image_url, COUNT(*) as uses')->groupBy('image_url')->pluck('uses', 'image_url');
        $scan = fn (LabelScan $r) => [
            'id'              => $r->id,
            'tracking_number' => $r->tracking_number,
            'carrier'         => $r->carrier,
            'image_url'       => $r->image_url,
            'image_shared'    => (int) ($photoUses[$r->image_url] ?? 1) > 1,
            'scanned_at'      => $r->created_at?->toIso8601String(),
            'cleared_at'      => $r->cleared_at?->toIso8601String(),
        ];
        $customers = [];
        $unmatched = [];
        $held = [];
        foreach ($rows as $r) {
            if (in_array($r->match_status, LabelScan::DISMISSED, true)) continue; // a person said: not a customer's package
            if ($r->needs_check) {
                // WHY it is held (2026-12-08, the phone reader): no tracking number at all; a number read off the PRINT (no barcode
                // carried it — a UPS / OnTrac / LaserShip print can be misread and still look valid); or the old generic check
                $inBarcodes = $r->tracking_number && collect($r->barcodes ?? [])->contains(fn ($b) => is_string($b) && stripos($b, (string) $r->tracking_number) !== false);
                $held[] = $scan($r) + ['recipient_name' => $r->recipient_name, 'user_id' => $r->user_id,
                    'customer' => $r->user && $r->user->role === User::ROLE_CUSTOMER ? ['id' => $r->user->id, 'name' => $r->user->name] : null,
                    'needs_check_reason' => ! $r->tracking_number ? 'no_tracking' : (! $inBarcodes ? 'printed_tracking' : 'check')];
                continue;
            }
            $u = $r->user;
            if (! $u || $u->role !== User::ROLE_CUSTOMER) {
                $unmatched[] = $scan($r) + ['recipient_name' => $r->recipient_name, 'match_status' => $r->match_status ?? 'none']
                    // LIKELY: the one customer it could be (name only) — Erick confirms or says who it is
                    + ($r->match_status === 'likely' && $r->suggested ? ['likely_customer' => ['id' => $r->suggested->id, 'name' => $r->suggested->name]] : []);
                continue;
            }
            if (! preg_match('/^\+[1-9]\d{10,14}$/', (string) $u->phone)) {
                $unmatched[] = $scan($r) + ['recipient_name' => $r->recipient_name, 'match_status' => 'no_phone', 'user_id' => $u->id];
                continue;
            }
            $customers[$u->id] ??= ['user_id' => $u->id, 'name' => $u->name, 'phone' => $u->phone, 'scans' => []];
            $customers[$u->id]['scans'][] = $scan($r);
        }
        return response()->json(['success' => true, 'data' => [
            'customers'   => array_values($customers),
            'unmatched'   => $unmatched,
            'needs_check' => $held,
            'window'      => ['since' => $since->toIso8601String(), 'until' => $until->toIso8601String(), 'location' => $location],
        ]]);
    }

    /**
     * Match existing scans to customers again (admin): every row uploaded after `since` (default: all) whose customer was not
     * chosen by a person. Optional location. Returns how many rows got each status.
     */
    public function rematch(Request $request)
    {
        $validated = $request->validate(['since' => 'nullable|date', 'location' => 'nullable|in:san_diego,tijuana']);
        $matcher = new LabelScanMatcher();
        $counts = [];
        LabelScan::query()
            ->where(fn ($q) => $q->whereNull('match_status')->orWhere('match_status', '!=', 'manual'))
            ->when($validated['since'] ?? null, fn ($q, $s) => $q->where('created_at', '>', \Illuminate\Support\Carbon::parse($s)->utc()))
            ->when($validated['location'] ?? null, fn ($q, $l) => $q->where('location', $l))
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use ($matcher, &$counts) {
                foreach ($chunk as $row) {
                    $m = $matcher->match($row->recipient_name);
                    $row->forceFill(['user_id' => $m['user_id'], 'match_status' => $m['status']])->saveQuietly();
                    $counts[$m['status']] = ($counts[$m['status']] ?? 0) + 1;
                }
            });
        return response()->json(['success' => true, 'data' => $counts]);
    }

    /** The warehouse a request is about: the employee's own (the one he asks for, when he oversees both), or the admin's location filter (null = both). */
    private function warehouseOf(Request $request): ?string
    {
        $user = $request->user();
        if ($only = $user->onlyWarehouse()) {
            return $only;
        }
        $loc = $request->input('location');

        return in_array($loc, User::LOCATIONS, true) ? $loc : ($user->isWarehouseEmployee() ? $user->warehouseLocation() : null);
    }

    private function forWarehouse(Request $request, $query)
    {
        $loc = $this->warehouseOf($request);

        return $loc ? $query->where('location', $loc) : $query;
    }

    /** An employee never edits or deletes the other warehouse's scans (404, as if it weren't there). */
    /**
     * The photo of scans already saved without one (store() first, ~3 KB; the photo follows in the background). One photo can
     * hold several packages: every row of `ids` gets it. Only rows this user saved, still without a photo — a retry never
     * replaces a photo. `timing` may add the photo's own upload time and size to each row.
     */
    public function photo(Request $request)
    {
        $data = $request->validate([
            'image'   => 'required|image|mimes:jpeg,jpg,png,webp|max:10240',
            'ids'     => 'required|array|min:1|max:5',
            'ids.*'   => 'integer',
            'timing'  => 'nullable|array',
        ]);
        $rows = LabelScan::whereIn('id', $data['ids'])->where('created_by', $request->user()->id)->get();
        $todo = $rows->whereNull('image_path');
        if ($todo->isEmpty()) {
            return response()->json(['success' => true, 'data' => $rows->map->only(['id', 'image_url'])->values(), 'already' => true]);
        }
        try {
            [$path, $url] = $this->putPhoto($request->file('image'));
        } catch (\Exception $e) {
            Log::error('Label scan photo upload failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Image upload failed'], 500);
        }
        $extra = $this->cleanTiming($request->input('timing')) ?? [];
        foreach ($todo as $row) {
            $row->update(['image_path' => $path, 'image_url' => $url, 'timing' => array_merge($row->timing ?? [], $extra) ?: null]);
        }

        return response()->json(['success' => true, 'data' => $rows->fresh()->map->only(['id', 'image_url'])->values()]);
    }

    /** @return array{0: string, 1: string} the stored path and public URL of a label photo */
    private function putPhoto($file): array
    {
        $path = Storage::disk('spaces')->putFileAs(
            'label-scans/' . now()->format('Y-m-d'),
            $file,
            Str::random(12) . '.' . ($file->getClientOriginalExtension() ?: 'jpg'),
            'public'
        );

        return [$path, config('filesystems.disks.spaces.url') . '/' . $path];
    }

    /** The phone's timing: whole numbers only (ms / bytes / counts), at most 20 keys — it is a measurement, never content. */
    private function cleanTiming($t): ?array
    {
        if (! is_array($t)) return null;
        $out = [];
        foreach (array_slice($t, 0, 20, true) as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z_]{1,30}$/', $k) && is_numeric($v)) $out[$k] = (int) round((float) $v);
        }

        return $out ?: null;
    }

    private function ensureSameWarehouse(Request $request, LabelScan $labelScan): void
    {
        if (! in_array($request->user()->onlyWarehouse(), [null, $labelScan->location], true)) {
            abort(404);
        }
    }
}
