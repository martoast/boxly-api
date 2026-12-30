<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A label name a person confirmed as one customer (see the label_match_confidence migration). */
class LabelNameAlias extends Model
{
    protected $fillable = ['name_key', 'user_id', 'count', 'last_seen_at'];
    protected $casts = ['last_seen_at' => 'datetime'];

    /** A person said this scan is this customer: remember its label name (2+ words; never for staff or a dismissal). */
    public static function remember(?string $recipientName, ?int $userId): void
    {
        $key = \App\Services\CustomerNameMatch::aliasKey($recipientName);
        if (! $userId || str_word_count($key) < 2 || mb_strlen($key) > 191) return;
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
