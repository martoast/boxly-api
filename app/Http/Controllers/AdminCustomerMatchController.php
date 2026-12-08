<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CustomerNameMatch;
use Illuminate\Http\Request;

/**
 * WHO IS THIS? (2026-12-08, box prep: Suite's fuzzy search picked customers by guesswork). POST /admin/customers/match
 * {name?, phone?, email?} → {match: one customer | null, candidates: [...]}. A match only when it is sure: the same phone
 * (last 10 digits) or email, or exactly ONE customer whose name passes the box-prep guard (CustomerNameMatch). Otherwise the
 * candidates come back and a person picks. A phone pointing at one person and the name at another is never a match.
 */
class AdminCustomerMatchController extends Controller
{
    public function match(Request $request)
    {
        $data = $request->validate(['name' => 'nullable|string|max:255', 'phone' => 'nullable|string|max:40', 'email' => 'nullable|string|max:255']);
        $name = trim($data['name'] ?? ''); $phone = trim($data['phone'] ?? ''); $email = strtolower(trim($data['email'] ?? ''));
        if ($name === '' && $phone === '' && $email === '') {
            return response()->json(['success' => false, 'code' => 'nothing_to_match', 'message' => 'Give a name, phone or email.'], 422);
        }
        $digits = fn ($p) => substr(preg_replace('/\D+/', '', (string) $p), -10);
        $want10 = strlen($digits($phone)) === 10 ? $digits($phone) : null;
        $users = User::query()->where('role', '!=', 'admin')->get(['id', 'name', 'phone', 'email']);

        $byContact = $users->filter(fn ($u) => ($want10 && $digits($u->phone) === $want10) || ($email !== '' && strtolower((string) $u->email) === $email))->values();
        $byName = $name === '' ? collect() : $users->filter(fn ($u) => CustomerNameMatch::expectMatches($u, ['name' => $name]))->values();
        // weaker: the first name matches and at least one more written word does — shown, never auto-picked
        $partial = $name === '' ? collect() : $users->filter(function ($u) use ($name, $byName) {
            if ($byName->contains('id', $u->id)) return false;
            $w = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower(\Illuminate\Support\Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY), fn ($x) => strlen($x) > 2));
            $h = preg_split('/[^a-z0-9]+/', strtolower(\Illuminate\Support\Str::ascii((string) $u->name)), -1, PREG_SPLIT_NO_EMPTY);
            if (! $w || ! $h || ! CustomerNameMatch::wordMatches($w[0], [$h[0]], '')) return false;
            return count(array_filter(array_slice($w, 1), fn ($x) => CustomerNameMatch::wordMatches($x, $h, ''))) >= 1;
        })->values();

        $row = fn ($u, float $score, string $why) => ['id' => $u->id, 'name' => $u->name, 'phone' => $u->phone, 'email' => $u->email, 'score' => $score, 'why' => $why];
        $cands = collect();
        foreach ($byContact as $u) $cands->put($u->id, $row($u, 1.0, $want10 && $digits($u->phone) === $want10 ? 'same phone' : 'same email'));
        foreach ($byName as $u) $cands->put($u->id, $cands->has($u->id) ? array_merge($cands[$u->id], ['score' => 1.0, 'why' => $cands[$u->id]['why'] . ' + name']) : $row($u, 0.9, 'name matches'));
        foreach ($partial as $u) if (! $cands->has($u->id)) $cands->put($u->id, $row($u, 0.5, 'first name and part of the name'));
        $cands = $cands->sortByDesc('score')->values();

        $match = null;
        if ($byContact->count() === 1) {
            $c = $byContact->first();
            // the contact names one person; a name that clearly names SOMEONE ELSE makes it a question, not a match
            $nameElsewhere = $name !== '' && $byName->isNotEmpty() && ! $byName->contains('id', $c->id);
            if (! $nameElsewhere) $match = $cands->firstWhere('id', $c->id);
        } elseif ($byContact->isEmpty() && $byName->count() === 1) {
            $match = $cands->firstWhere('id', $byName->first()->id);
        }

        return response()->json(['success' => true, 'match' => $match, 'candidates' => $cands->take(10)->all()]);
    }
}
