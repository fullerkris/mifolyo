<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

abstract class Controller
{
    /** Serialize discussion writes with account deletion and token revocation before locking the post. */
    protected function lockedActor(Request $request): User
    {
        $actor = User::query()->lockForUpdate()->find($request->user()->id);
        abort_unless($actor && $actor->api_token && $request->bearerToken()
            && hash_equals($actor->api_token, hash('sha256', $request->bearerToken()))
            && ! $actor->api_token_expires_at?->isPast(), 401);

        return $actor;
    }
}
