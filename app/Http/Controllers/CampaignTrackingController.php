<?php

namespace App\Http\Controllers;

use App\Models\CampaignRecipient;
use App\Models\User;
use Illuminate\Http\Request;

class CampaignTrackingController extends Controller
{
    public function pixel(string $token)
    {
        $recipient = CampaignRecipient::where('tracking_token', $token)->first();

        if ($recipient && !$recipient->opened_at) {
            $recipient->update(['opened_at' => now()]);
            $recipient->campaign()->increment('opened_count');
        }

        // Return 1x1 transparent GIF
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');

        return response($gif, 200, [
            'Content-Type' => 'image/gif',
            'Content-Length' => strlen($gif),
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /** The page behind "Ya no quiero recibir estos correos". It only asks: mail scanners open every link, so opening it changes nothing. */
    public function unsubscribe(string $token)
    {
        return response()->view('campaign-unsubscribe', ['token' => $token, 'done' => false]);
    }

    /** They said yes, here or with the mail app's own button (RFC 8058). Offers stop; mail about their orders does not. */
    public function unsubscribed(string $token)
    {
        $recipient = CampaignRecipient::where('tracking_token', $token)->first();
        if ($recipient) User::whereKey($recipient->user_id)->whereNull('marketing_opt_out_at')->update(['marketing_opt_out_at' => now()]);

        return response()->view('campaign-unsubscribe', ['token' => $token, 'done' => true]);
    }

    public function click(string $token)
    {
        $recipient = CampaignRecipient::with('campaign')->where('tracking_token', $token)->first();

        $frontendUrl = config('app.frontend_url') ?: config('app.spa_url') ?: 'https://boxly.mx';

        if (!$recipient || !$recipient->campaign->link_url) {
            return redirect($frontendUrl);
        }

        if (!$recipient->opened_at) {
            $recipient->update(['opened_at' => now()]);
            $recipient->campaign()->increment('opened_count');
        }

        if (!$recipient->clicked_at) {
            $recipient->update(['clicked_at' => now()]);
            $recipient->campaign()->increment('clicked_count');
        }

        return redirect($recipient->campaign->link_url);
    }
}
