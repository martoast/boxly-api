<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Who may post PO box notices: a token issued with only the 'mailbox:ingest' ability (it reaches nothing else, see
 * FullAccessToken), or an admin with a full token or a session. A token limited to another job is refused, an admin's too.
 */
class MailboxIngest
{
    const ABILITY = 'mailbox:ingest';

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $abilities = $token instanceof PersonalAccessToken ? (array) $token->abilities : ['*'];
        $scoped = in_array(self::ABILITY, $abilities, true);
        $admin = $user?->isAdmin() && in_array('*', $abilities, true);
        if (! $scoped && ! $admin) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        return $next($request);
    }
}
