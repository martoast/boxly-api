<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A label name a person confirmed as one customer (see the label_match_confidence migration). */
class LabelNameAlias extends Model
{
    protected $fillable = ['name_key', 'user_id', 'count', 'last_seen_at'];
    protected $casts = ['last_seen_at' => 'datetime'];

    /** Who SENT the box, not who it is for: read as the name and said to be one customer, the next box of that store would be theirs too
     *  (2026-12-30: "ULTA BEAUTY"). Never remembered, and one that was is not used. */
    const STORES = ['ulta beauty', 'bath body works', 'bath and body works', 'victoria s secret', 'victorias secret', 'old navy', 'banana republic', 'best buy', 'foot locker', 'tj maxx', 't j maxx', 'urban outfitters',
        'free people', 'new balance', 'under armour', 'american eagle', 'american eagle outfitters', 'lululemon athletica', 'nordstrom rack', 'coach outlet', 'michael kors', 'kate spade', 'tory burch', 'ralph lauren', 'polo ralph lauren',
        'calvin klein', 'tommy hilfiger', 'hot topic', 'pottery barn', 'dick s sporting goods', 'dicks sporting goods', 'saks fifth avenue', 'neiman marcus', 'sam s club', 'home depot', 'the home depot', 'karl lagerfeld', 'fashion nova',
        'forever 21', 'amazon com', 'amazon fulfillment', 'fulfillment center', 'distribution center', 'returns department', 'returns center', 'fedex home', 'fedex ground', 'ups ground', 'home delivery', 'ground advantage', 'priority mail'];

    public static function isStore(string $key): bool
    {
        return in_array($key, self::STORES, true);
    }

    /** A person said this scan is this customer: remember its label name (2+ words; never for staff or a dismissal). */
    public static function remember(?string $recipientName, ?int $userId): void
    {
        $key = \App\Services\CustomerNameMatch::aliasKey($recipientName);
        if (! $userId || str_word_count($key) < 2 || mb_strlen($key) > 191 || self::isStore($key)) return;
        if (! User::whereKey($userId)->where('role', User::ROLE_CUSTOMER)->exists()) return;
        $row = self::firstOrNew(['name_key' => $key, 'user_id' => $userId]);
        $row->count = $row->exists ? $row->count + 1 : 1;
        $row->last_seen_at = now();
        $row->save();
    }

    /** That was a slip: one time less, and gone when it was the only one. */
    public static function forget(?string $recipientName, int $userId): void
    {
        $row = self::where('name_key', \App\Services\CustomerNameMatch::aliasKey($recipientName))->where('user_id', $userId)->first();
        if ($row) $row->count > 1 ? $row->decrement('count') : $row->delete();
    }
}
