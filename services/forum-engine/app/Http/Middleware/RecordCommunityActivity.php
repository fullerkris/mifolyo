<?php

namespace App\Http\Middleware;

use App\Services\CommunityEligibility;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordCommunityActivity
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response->isSuccessful() && $request->is(
            'api/feeds/*', 'api/posts', 'api/posts/*', 'api/threads', 'api/threads/by-url', 'api/threads/suggestions',
            'api/threads/search', 'api/tag-follows', 'api/votes', 'api/navigators', 'api/navigators/*', 'api/navigator-*', 'api/communities/*'
        ) && ($user = $request->user('api'))) {
            CommunityEligibility::record($user);
        }

        return $response;
    }
}
