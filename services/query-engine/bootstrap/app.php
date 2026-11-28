<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MongoDB\Driver\Exception\Exception as MongoException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [\App\Http\Middleware\ResolveForumAccount::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->dontFlash(['token']);
        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($exception instanceof HttpExceptionInterface && $request->is('forgot-password', 'reset-password', 'account', 'account/*')) {
                $status = $exception->getStatusCode();
                if (in_array($status, [401, 409, 419, 429, 503], true)) {
                    [$heading, $message] = match ($status) {
                        401 => ['Please sign in again', 'Your session has expired. Sign in before managing your account.'],
                        409 => ['Your account has changed', 'Reload your account before saving interests for the current reader.'],
                        419 => ['This page has expired', 'Reload the form before submitting it again.'],
                        429 => ['A moment to catch up', 'Please wait a minute before trying again.'],
                        default => ['Account service unavailable', 'We could not reach the account service. Please try again shortly.'],
                    };
                    $route = $request->is('forgot-password') ? 'account.password.request' : ($request->is('reset-password') ? 'account.password.reset' : 'account.show');
                    $retryUrl = route($route, ['return_to' => \App\Services\ForumApi::returnTo($request->input('return_to'))]);

                    return response()->view('account-error', compact('heading', 'message', 'retryUrl'), $status)
                        ->withHeaders($exception->getHeaders())->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
                }
            }
            if ($exception instanceof HttpExceptionInterface && $request->is('threads/*', 'community/*', 'sign-in', 'register', 'sign-out', 'onboarding', 'topics')) {
                $status = $exception->getStatusCode();
                if (in_array($status, [401, 403, 404, 419, 429, 503], true)) {
                    [$heading, $message] = match ($status) {
                        401 => ['Please sign in again', 'Your session has expired. Sign in to continue the conversation.'],
                        403 => ['This conversation is private', 'Only members of this community can read this conversation.'],
                        404 => ['Conversation unavailable', 'This thread may have been removed or the link may be incorrect.'],
                        419 => ['This page has expired', 'Reload the page before submitting your form again.'],
                        429 => ['A moment to catch up', 'Please wait a minute before trying again.'],
                        default => ['Community temporarily unavailable', 'We could not reach the community service. Please try again shortly.'],
                    };

                    return ($request->expectsJson() ? response()->json(['message' => $message], $status)
                        : response()->view('community-error', compact('heading', 'message', 'status'), $status))
                        ->withHeaders($exception->getHeaders())->header('Cache-Control', 'private, no-store');
                }
            }
            if ($request->expectsJson() || ! $request->is('search', 'search/exact', 'api/search', 'api/search_force', 'images', 'api/search_images', 'api/search_images_force', 'page-links', 'api/page-connections')) {
                return null;
            }

            $status = match (true) {
                $exception instanceof ValidationException => 422,
                $exception instanceof MongoException, $exception instanceof QueryException => 503,
                $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
                default => null,
            };
            if (! in_array($status, [422, 429, 503], true)) {
                return null;
            }

            if ($request->is('page-links', 'api/page-connections')) {
                [$heading, $message] = match ($status) {
                    422 => ['Let’s adjust that page URL', 'Enter a complete HTTP or HTTPS URL (up to 2,048 characters). Choose incoming or outgoing links and a page between 1 and 100.'],
                    429 => ['A moment to catch up', 'You’ve explored several pages in a short time. Please wait a minute, then try again.'],
                    default => ['Page links are temporarily unavailable', 'We couldn’t reach the link index. Your source is still here — please try again shortly.'],
                };
                $url = $request->query('url', '');
                $url = is_string($url) && mb_check_encoding($url, 'UTF-8') ? mb_substr($url, 0, 2048) : '';
                $direction = $request->query('direction') === 'incoming' ? 'incoming' : 'outgoing';
                $page = filter_var($request->query('page', 1), FILTER_VALIDATE_INT);
                $retryUrl = $status === 422 ? null : route('page.links', ['url' => $url, 'direction' => $direction, 'page' => max(1, min(100, $page ?: 1))] + \App\Support\SearchContext::parameters($request));

                return response()->view('page-links-error', compact('status', 'heading', 'message', 'url', 'retryUrl'), $status,
                    $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : []);
            }

            [$heading, $message] = match ($status) {
                422 => ['Let’s adjust that search', 'Use up to 20 search terms (500 characters) and a page between 1 and 100. Edit your search above and try again.'],
                429 => ['A moment to catch up', 'You’ve made several searches in a short time. Please wait a minute, then try again.'],
                default => ['Search is temporarily unavailable', 'We couldn’t reach the search index. Your query is still here — please try again shortly.'],
            };
            $query = $request->query('q', '');
            $query = is_string($query) && mb_check_encoding($query, 'UTF-8') ? mb_substr($query, 0, 500) : '';
            $page = filter_var($request->query('page', 1), FILTER_VALIDATE_INT);
            $searchMode = $request->is('images', 'api/search_images', 'api/search_images_force') ? 'images' : 'web';
            $route = $searchMode === 'images' ? 'search.images' : ($request->is('search/exact', 'api/search_force') ? 'search.exact' : 'search');
            $retryUrl = $status === 422 ? null : route($route, ['q' => $query, 'page' => max(1, min(100, $page ?: 1))] + ($searchMode === 'images' ? \App\Support\SearchContext::parameters($request) : []));

            return response()->view('search-error', compact('status', 'heading', 'message', 'query', 'retryUrl', 'searchMode'), $status,
                $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : []);
        });
    })->create();
