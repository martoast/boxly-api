<?php

namespace App\Services;

use App\Models\LabelScan;
use App\Models\MailboxPickup;
use App\Models\MailboxVisit;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE GUIDED PICKUP (Alex, 2026-12-29: "on rails, so he doesn't have to think"): start, count at the counter, scan one by one, done.
 * It only records what happened and in which step he is. Whether a pickup adds up is still MailboxReconciler's, with or without visits.
 * Every call can be repeated: a phone with no signal sends again what it is not sure arrived.
 */
class MailboxVisits
{
    const OPEN_FOR = 12 * 3600;   // left open this long: it closes itself
    const LATE_UPLOAD = 86400;    // a label the phone kept without signal is still of its visit this long after the start
    const SAME_SESSION = MailboxReconciler::SESSION_GAP;
    const PAID_BEFORE = 600;      // the receipt's clock against ours
    const PAID_AFTER = 1800;

    /** The migration ran (its last step). Code and schema are not deployed at the same second. */
    public static function ready(): bool
    {
        if (app()->bound('mailbox-visits.ready')) return true; // asked once per request
        if (! Schema::hasColumn('label_scans', 'visit_id')) return false;
        app()->instance('mailbox-visits.ready', true);

        return true;
    }

    /** config mailbox.rails: on (everybody), admins (they and who oversees both warehouses, to look at it first), anything else is off. */
    public static function enabled(User $user): bool
    {
        $mode = strtolower((string) config('mailbox.rails'));

        return in_array($mode, ['on', '1', 'true'], true) || ($mode === 'admins' && ($user->isAdmin() || $user->seesAllWarehouses()));
    }

    /** @return array{0: ?MailboxVisit, 1: MailboxVisit[]} the open visit this person is in, and everybody else's */
    public function open(User $user): array
    {
        $this->closeOld();
        $mine = null;
        $others = [];
        foreach (MailboxVisit::whereNull('finished_at')->orderBy('id')->get() as $v) {
            if (! $mine && in_array($user->id, $v->people, true)) $mine = $v; else $others[] = $v;
        }

        return [$mine, $others];
    }

    /**
     * Start one, or the one he is already in. While somebody else has one open nothing is started: he is asked (null), and answers with
     * $join (that visit) or $alone.
     */
    public function start(User $user, ?int $expected, ?int $join, bool $alone): ?MailboxVisit
    {
        // two taps, or two people in the same second, are one after the other
        return Cache::lock('mailbox-visit-start', 10)->block(5, function () use ($user, $expected, $join, $alone) {
            [$mine, $others] = $this->open($user);
            if ($mine) return $mine;
            foreach ($others as $v) {
                if ($v->id === $join) {
                    $v->update(['people' => [...$v->people, $user->id]]);

                    return $v;
                }
            }
            if ($others && ! $alone) return null;

            return MailboxVisit::create(['location' => User::LOCATION_SAN_DIEGO, 'started_at' => now(), 'started_by' => $user->id, 'people' => [$user->id],
                'expected' => $expected]);
        });
    }

    /** What he answered. Once he is scanning only what is still unknown is filled in: a repeated or late call changes nothing. */
    public function step(MailboxVisit $visit, array $d): MailboxVisit
    {
        return DB::transaction(function () use ($visit, $d) {
            $v = MailboxVisit::lockForUpdate()->findOrFail($visit->id);
            if (! $v->finished_at) $this->answer($v, $d)->save();

            return $v;
        });
    }

    /** He is done. $pending: labels still on the phone, without signal: they are on their way, not missing. */
    public function finish(MailboxVisit $visit, array $d = [], int $pending = 0): MailboxVisit
    {
        return DB::transaction(function () use ($visit, $d, $pending) {
            $v = MailboxVisit::lockForUpdate()->findOrFail($visit->id);

            return $v->finished_at ? $v : $this->close($this->answer($v, $d), now(), $pending);
        });
    }

    /**
     * Started by mistake: he goes back to the first screen. Nothing was counted for anybody and nobody is told. With labels already in it,
     * it is a real pickup and stays open; with somebody else in it, only he leaves.
     */
    public function cancel(MailboxVisit $visit, User $user): MailboxVisit
    {
        return DB::transaction(function () use ($visit, $user) {
            $v = MailboxVisit::lockForUpdate()->findOrFail($visit->id);
            if ($v->finished_at || $this->rows($v)) return $v;
            $others = array_values(array_diff($v->people, [$user->id]));
            if ($others) $v->update(['people' => $others]);
            else $this->close($v->fill(['counted' => null, 'clerk_answer' => null]), now());

            return $v;
        });
    }

    /** recount: he corrected the number himself (went back, or had one more), so it wins over the one saved. */
    private function answer(MailboxVisit $v, array $d): MailboxVisit
    {
        $fixed = $v->scanning_at !== null && empty($d['recount']);
        if (isset($d['counted']) && (! $fixed || $v->counted === null)) {
            $v->counted = $d['counted'];
            // fewer than announced is a question for the clerk; as many or more needs none
            $v->clerk_answer = $d['clerk_answer'] ?? ($v->expected === null || $v->counted >= $v->expected ? 'all' : null);
        } elseif (isset($d['clerk_answer']) && (! $fixed || $v->clerk_answer === null)) {
            $v->clerk_answer = $d['clerk_answer'];
        }
        if (! empty($d['scanning'])) $v->scanning_at ??= now();

        return $v;
    }

    private function close(MailboxVisit $v, CarbonInterface $at, int $pending = 0): MailboxVisit
    {
        if ($v->counted !== null) $this->loose($v, $at)->update(['visit_id' => $v->id]);
        $n = $this->scanned($v);
        $left = $v->counted === null ? null : max(0, $v->counted - $n - $pending);
        // announced, and the counter gave him none: nothing is left to scan, but it is not a pickup that went well (gaveNone)
        $none = $v->counted === 0 && $v->expected > 0 && ! $n;
        $v->fill(['finished_at' => $at, 'left_count' => $left, 'result' => $left === 0 && ! $none ? 'complete' : 'left'])->save();

        return $v;
    }

    /** The PO box had announced packages, and at the counter they gave him none of them. */
    public static function gaveNone(?int $expected, ?int $counted, ?string $answer, ?string $result): bool
    {
        return $counted === 0 && $expected > 0 && $answer === 'not_there' && $result === 'left';
    }

    /** Is there something to tell the team the moment it ends? With two people the other phone may still hold labels: half an hour is waited. */
    public function tells(MailboxVisit $v): bool
    {
        return self::gaveNone($v->expected, $v->counted, $v->clerk_answer, $v->result) || ($v->left_count > 0 && count($v->people) < 2)
            || (! $v->left_count && $v->clerk_answer === 'not_there' && $v->expected > $v->counted);
    }

    /**
     * Labels scanned with the everyday scanner while this pickup was going on: they carry no visit, and they are its packages all the same.
     * With another pickup open in those hours, only the ones its own people scanned.
     */
    private function loose(MailboxVisit $v, CarbonInterface $until)
    {
        $another = MailboxVisit::whereKeyNot($v->id)->where('location', $v->location)->where('started_at', '<', $until)
            ->where(fn ($q) => $q->whereNull('finished_at')->orWhere('finished_at', '>', $v->started_at))->exists();

        return LabelScan::whereNull('visit_id')->where('location', $v->location)->whereBetween('created_at', [$v->started_at, $until])
            ->when($another, fn ($q) => $q->whereIn('created_by', $v->people));
    }

    /** Visits nobody finished. Also run by boxly:mailbox-alerts, every 10 minutes. */
    public function closeOld(): void
    {
        foreach (MailboxVisit::whereNull('finished_at')->where('started_at', '<=', now()->subSeconds(self::OPEN_FOR))->pluck('id') as $id) {
            DB::transaction(function () use ($id) {
                $v = MailboxVisit::lockForUpdate()->find($id);
                if ($v && ! $v->finished_at) $this->close($v, $v->started_at->copy()->addSeconds(self::OPEN_FOR));
            });
        }
    }

    // ---- its scans ----------------------------------------------------------------------------------

    /** The visit an upload says it is of, if it can be. Otherwise the label is saved without one: never refused for this. */
    public function accepting(?int $id, User $user): ?MailboxVisit
    {
        if (! $id || ! self::ready() || ! ($v = MailboxVisit::find($id))) return null;
        if (! in_array($user->onlyWarehouse(), [null, $v->location], true)) return null;

        return $v->started_at->getTimestamp() + self::LATE_UPLOAD >= now()->getTimestamp() ? $v : null;
    }

    /** A label scanned just before he tapped Start is one of the packages he has. */
    public function adopt(MailboxVisit $v, LabelScan $row): bool
    {
        if ($row->visit_id !== null || $row->created_at->getTimestamp() < $v->started_at->getTimestamp() - self::SAME_SESSION) return false;

        return (bool) LabelScan::whereKey($row->id)->whereNull('visit_id')->update(['visit_id' => $v->id]);
    }

    /**
     * After an upload: where he is now. added: packages this upload brought (0: the same box again, even if its other number was read).
     * A label that arrives after the end (kept without signal, or found after all) is no longer one of those left.
     */
    public function scannedNow(MailboxVisit $visit, array $newIds): array
    {
        $rows = $this->rows($visit);
        $n = self::packages($rows);
        $v = DB::transaction(function () use ($visit, $n) {
            $v = MailboxVisit::lockForUpdate()->findOrFail($visit->id);
            $v->scanning_at ??= now();
            if ($v->left_count && $v->counted - $n < $v->left_count) {
                $v->left_count = max(0, $v->counted - $n);
                $v->result = $v->left_count ? 'left' : 'complete';
            }
            $v->save();

            return $v;
        });

        return ['id' => $v->id, 'scanned' => $n, 'added' => $n - self::packages(array_filter($rows, fn ($r) => ! in_array($r['id'], $newIds, true))),
            'target' => $v->counted ?? $v->expected, 'finished' => $v->finished_at !== null];
    }

    public function scanned(MailboxVisit $v): int
    {
        return self::packages($this->rows($v));
    }

    private static function packages(array $rows): int
    {
        return MailboxReconciler::packages(array_values($rows));
    }

    private function rows(MailboxVisit $v, bool $loose = false): array
    {
        $columns = ['id', 'created_at', 'tracking_number', 'other_tracking', 'barcodes', 'recipient_name', 'match_status', 'suggested_user_id', 'needs_check', 'created_by', 'image_url'];
        $rows = LabelScan::where('visit_id', $v->id)->where('location', $v->location)->get($columns);
        if ($loose && $v->counted !== null && ! $v->finished_at) $rows = $rows->concat($this->loose($v, now())->get($columns));

        return $rows->sortBy('id')->values()
            ->map(fn ($s) => ['id' => $s->id, 'at' => $s->created_at->getTimestamp(), 'other_tracking' => $s->other_tracking ?? [], 'barcodes' => $s->barcodes ?? []] + $s->getAttributes())->all();
    }

    /**
     * It is over, and all of it is here: what he has plus what he could not find is what he counted. Labels still on the phone make that
     * false; then the usual half hour is waited. $shared: two people did it and some are left: the other phone may still hold them.
     */
    public static function over(?int $finished, ?int $counted, ?int $left, int $scanned, int $now, bool $shared = false): bool
    {
        return $finished !== null && ($counted === null || $left === null || ($scanned + $left >= $counted && ! ($shared && $left)) || $now - $finished >= MailboxReconciler::SCANNING);
    }

    // ---- its receipt --------------------------------------------------------------------------------

    /** A receipt, or a pickup typed by hand, paid during a visit is that visit's. The first one stays. */
    public function link(MailboxPickup $p): void
    {
        if (! self::ready() || MailboxVisit::where('pickup_id', $p->id)->exists()) return;
        $at = $p->picked_up_at->getTimestamp();
        $v = MailboxVisit::whereNull('pickup_id')->whereBetween('started_at', [$p->picked_up_at->copy()->subSeconds(self::OPEN_FOR + self::PAID_AFTER), $p->picked_up_at->copy()->addSeconds(self::PAID_BEFORE)])
            ->orderByDesc('started_at')->get()
            ->first(fn ($v) => ! $v->finished_at || $at <= $v->finished_at->getTimestamp() + self::PAID_AFTER);
        $v?->update(['pickup_id' => $p->id]);
    }

    // ---- as the screens read it ---------------------------------------------------------------------

    /** $for: with the labels this person saved and has not said whose they are, to ask again after a reload. Without: for whoever looks on, who also sees what was scanned outside it. */
    public function show(MailboxVisit $v, ?User $for = null): array
    {
        $rows = $this->rows($v, ! $for);
        $n = self::packages($rows);
        $names = User::whereIn('id', [$v->started_by, ...$v->people])->pluck('name', 'id');
        $iso = fn (?CarbonInterface $t) => $t?->toIso8601ZuluString();
        $p = $v->pickup;
        $target = $v->counted ?? $v->expected;

        return [
            'id'           => $v->id,
            'step'         => match (true) {
                $v->finished_at !== null => 'done',
                $v->scanning_at !== null => 'scan',
                $v->counted !== null && $v->clerk_answer === null => 'ask',
                default => 'count',
            },
            'by'           => $names[$v->started_by] ?? null,
            'people'       => array_values(array_filter(array_map(fn ($id) => $names[$id] ?? null, $v->people))),
            'started_at'   => $iso($v->started_at),
            'expected'     => $v->expected,
            'counted'      => $v->counted,
            'clerk_answer' => $v->clerk_answer,
            'scanning_at'  => $iso($v->scanning_at),
            'scanned'      => $n,
            'target'       => $target,
            'left'         => $target === null ? null : max(0, $target - $n),
            'last_scan_at' => $rows ? $iso(Carbon::createFromTimestamp(max(array_column($rows, 'at')))) : null,
            'paid'         => $p ? ['pickup_id' => $p->id, 'at' => $iso($p->picked_up_at), 'count' => $p->charged_count, 'amount_cents' => $p->charged_amount_cents ?? ($p->charged_count === null ? null : $p->charged_count * 100)] : null,
            'finished_at'  => $iso($v->finished_at),
            'result'       => $v->result,
            'left_count'   => $v->left_count,
        ] + ($for ? ['to_ask' => array_values(array_map(fn ($r) => ['id' => $r['id'], 'recipient_name' => $r['recipient_name'], 'tracking_number' => $r['tracking_number'], 'image_url' => $r['image_url'],
            'candidates' => self::likely($r['recipient_name'], [$r['suggested_user_id']])],
            array_filter($rows, fn ($r) => (int) $r['created_by'] === $for->id && ! $r['needs_check'] && in_array($r['match_status'], [null, 'none', 'ambiguous', 'likely'], true))))] : []);
    }

    /** The up to 3 customers a label could be, best first: {id, name, city}. $first: the ones the match already named. */
    public static function likely(?string $name, array $first = [], int $k = 3): array
    {
        $finder = CustomerFinder::shared();
        $ids = array_filter($first);
        if (count($ids) < $k && trim((string) $name) !== '') $ids = [...$ids, ...array_map(fn ($r) => $r[1]['id'], $finder->rank(CustomerNameMatch::stripLabelPrefix($name), $k + count($ids)))];
        $out = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($u = $finder->user($id)) $out[] = ['id' => $id, 'name' => $u['name'], 'city' => $u['city'] ?? null];
        }

        return array_slice($out, 0, $k);
    }
}
