<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * POST /admin/meta/ingest — Suite's Meta feeds, relayed by omarchy's boxly-meta-sync (hourly): per-ad daily insights and the
 * people who wrote from an ad. Upserts, so the same rows sent again change nothing. A Messenger referral has no phone or email:
 * it is kept by Suite's contact id with the profile name (Alex 2026-12-19: "match it with the name"); with neither, it is not kept.
 */
class AdminMetaAdsController extends Controller
{
    public function ingest(Request $request)
    {
        $request->validate([ // the rows are then read whole (validate() keeps only the keys it checks)
            'insights' => 'array|max:5000',
            'insights.*.date' => 'required|date',
            'insights.*.ad_id' => 'required|string|max:40',
            'referrals' => 'array|max:5000',
            'referrals.*.ad_id' => 'required|string|max:40',
            'referrals.*.channel' => 'required|string|max:20',
            'referrals.*.first_message_at' => 'required|date',
        ]);
        $now = now();
        $cut = fn ($s, $n) => is_string($s) && trim($s) !== '' ? mb_substr(trim($s), 0, $n) : null;
        $insights = array_map(fn ($r) => [
            'date' => Carbon::parse($r['date'])->toDateString(), 'ad_id' => $r['ad_id'],
            'ad_name' => $cut($r['ad_name'] ?? null, 255), 'adset_name' => $cut($r['adset_name'] ?? null, 255), 'campaign_name' => $cut($r['campaign_name'] ?? null, 255),
            'spend_mxn' => (float) ($r['spend_mxn'] ?? 0), 'impressions' => (int) ($r['impressions'] ?? 0), 'clicks' => (int) ($r['clicks'] ?? 0),
            'conversations_started' => (int) ($r['conversations_started'] ?? 0), 'created_at' => $now, 'updated_at' => $now,
        ], (array) $request->input('insights', []));
        if ($insights) {
            DB::table('meta_ad_insights')->upsert($insights, ['date', 'ad_id'], ['ad_name', 'adset_name', 'campaign_name', 'spend_mxn', 'impressions', 'clicks', 'conversations_started', 'updated_at']);
        }
        $referrals = [];
        foreach ((array) $request->input('referrals', []) as $r) {
            $phone = $cut($r['phone_e164'] ?? null, 20);
            $phone = $phone ? '+' . preg_replace('/\D/', '', $phone) : null;
            $email = ($e = $cut($r['email'] ?? null, 255)) ? mb_strtolower($e) : null;
            $name = $cut($r['contact_name'] ?? null, 255);
            $contact = $cut(is_scalar($r['contact_id'] ?? null) ? (string) $r['contact_id'] : null, 100); // Suite's ids are numbers
            $key = $phone ?? $email ?? ($contact && $name ? 'suite:' . $contact : null);
            if (! $key) continue;
            $referrals[] = [
                'channel' => $r['channel'], 'contact_key' => $key, 'phone_e164' => $phone, 'email' => $email, 'contact_name' => $name, 'suite_contact_id' => $contact, 'ad_id' => $r['ad_id'],
                'ad_name' => $cut($r['ad_name'] ?? null, 255), 'campaign_name' => $cut($r['campaign_name'] ?? null, 255), 'headline' => $cut($r['headline'] ?? null, 255),
                'first_message_at' => Carbon::parse($r['first_message_at'])->utc(), 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        if ($referrals) {
            // the FIRST message from that ad stays the first
            DB::table('meta_ad_referrals')->upsert($referrals, ['channel', 'contact_key', 'ad_id'], ['ad_name', 'campaign_name', 'headline', 'contact_name', 'suite_contact_id', 'updated_at']);
        }

        return response()->json(['success' => true, 'insights' => count($insights), 'referrals' => count($referrals)]);
    }
}
