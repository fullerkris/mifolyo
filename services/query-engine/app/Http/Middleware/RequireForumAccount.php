<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireForumAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->session()->has(['forum.token', 'forum.user.id'])) {
            return redirect()->route('account.sign-in', [
                'return_to' => $request->isMethod('GET') ? $request->getPathInfo() : match (true) {
                    $request->routeIs('navigators.*') => '/navigators',
                    $request->routeIs('inbox.*') => '/inbox',
                    $request->routeIs('libraries.*') => '/libraries',
                    $request->routeIs('moderation.*') => '/moderation',
                    default => '/communities',
                },
            ]);
        }

        // Never submit a draft or a decision from an old tab under a different account.
        if (! $request->isMethod('GET')) {
            abort_unless(filter_var($request->post('user_id'), FILTER_VALIDATE_INT) === (int) $request->session()->get('forum.user.id'), 409);
        }

        return $next($request)->header('Referrer-Policy', 'no-referrer');
    }
}
