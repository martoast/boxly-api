<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Who may read /box-photos/updates and record what was told: a token issued with only the 'box-photos:updates' ability (Suite; it reaches
 * nothing else, see FullAccessToken), or an admin with a full token or a session.
 */
class BoxPhotoUpdatesToken
{
    const ABILITY = 'box-photos:updates';

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $abilities = $token instanceof PersonalAccessToken ? (array) $token->abilities : ['*'];
        if (! in_array(self::ABILITY, $abilities, true) && ! ($user?->isAdmin() && in_array('*', $abilities, true))) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        return $next($request);
    }
}
