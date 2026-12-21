<?php

use App\Http\Middleware\ResolveForumAccount;
use App\Services\ForumApi;
use App\Support\SearchContext;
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
        $middleware->web(append: [ResolveForumAccount::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->dontFlash(['token']);
        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($request->is('communities', 'communities/*', 'spheres/*', 'reports', 'moderation', 'moderation/*', 'forum', 'tags/*', 'contributors/*')
                && ($exception instanceof ValidationException || $exception instanceof HttpExceptionInterface)) {
                $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();
                $back = match (true) {
                    $request->is('forum', 'tags/*', 'contributors/*') => '/forum',
                    $request->is('moderation', 'moderation/*') => '/moderation',
                    default => '/communities',
                };
                if ($request->route('slug') && ! in_array($status, [403, 404], true)) {
                    $back = route('communities.show', $request->route('slug'), false);
                }
                if ($request->isMethod('GET') && in_array($status, [429, 503], true)) {
                    $back = ForumApi::returnTo($request->getRequestUri());
                }
                $back = $request->attributes->get('community_back', $back);
                $message = match ($status) {
                    401 => 'Please sign in again to continue.',
                    403 => $request->routeIs('communities.create') ? 'You need 30 active days to create a community.' : 'You don’t have access to this action or page.',
                    404 => $request->is('contributors/*') ? 'No contributions are visible on this page.' : 'This community, member or item is unavailable.',
                    409 => match (true) {
                        $request->routeIs('communities.appearance.preview') => 'This preview is out of date. Reload the editor to see the latest design.',
                        $request->routeIs('communities.appearance.update') => 'This design or your account changed. Review the latest draft before publishing or restoring.',
                        $request->routeIs('communities.events.*') => 'Check your account and the latest event. Cancelled, past or changed events cannot be updated from this form.',
                        $request->routeIs('tags.follow') => 'Check your account and followed tags. You can follow up to 100 tags.',
                        $request->is('moderation/*') => 'The report, item or your account changed. Check the queue before acting again.',
                        $request->is('reports') => 'Check your account. You may already have an open report for this item.',
                        default => 'Your account or membership may have changed. Reload before trying again.',
                    },
                    419 => 'This page has expired. Open the page again before submitting.',
                    422 => match (true) {
                        $request->routeIs('communities.appearance.update') => 'Check the monogram, widget positions and custom panel. Use supported tags and styles, balanced closing tags and contrasting colors.',
                        $request->routeIs('communities.events.*') => 'Check the event details. Choose a future start and a later end time in UTC.',
                        $request->routeIs('communities.create', 'communities.sub') => 'Choose an unused name and check your community details.',
                        $request->routeIs('communities.discuss', 'communities.publish') => $exception instanceof ValidationException ? $exception->validator->errors()->first() : 'Check your post, source link and tags.',
                        $request->is('contributors/*') => 'Choose a valid page of contributions.',
                        $request->is('forum', 'tags/*') => 'Check your filters. Search with up to 20 terms and eight tags.',
                        default => 'Check the form fields and try again.',
                    },
                    429 => 'Please wait a minute, then try again.',
                    default => $request->is('contributors/*') ? 'We couldn’t load these contributions. Try again shortly.' : 'We couldn’t confirm the result. Check the latest page before submitting again.',
                };
                // Keep private reports out of session-wide old input and return URLs.
                $draft = [];
                if (in_array($status, [422, 429, 503], true) && ! $request->isMethod('GET')
                    && $request->session()->has('forum.user.id') && (string) $request->session()->get('forum.user.id') === $request->post('user_id')) {
                    $draft = array_filter($request->only(['reason', 'details', 'description', 'welcome', 'rules', 'title', 'body', 'source_url', 'tags', 'html', 'css']), 'is_string');
                }

                return response()->view('community-problem', compact('status', 'message', 'back', 'draft'), $status,
                    $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [])
                    ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
            }
            if ($request->is('navigators', 'navigators/*', 'inbox', 'inbox/*', 'libraries', 'libraries/*') && ($exception instanceof ValidationException || $exception instanceof HttpExceptionInterface)) {
                // Render in place: redirecting with old input could flash private notes into unrelated forms.
                $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();
                $message = match ($status) {
                    401 => 'Sign in again to open your private workspaces.',
                    403, 404 => $request->routeIs('inbox.*', 'navigators.calendar.*', 'libraries.*') ? 'This item is no longer available.' : 'This Navigator or saved source is unavailable.',
                    409 => match (true) {
                        $request->routeIs('navigators.manage') && $request->isMethod('DELETE') => 'Check your current account and remove all sources, searches, discussion bookmarks, calendar selections and watches before deleting this Navigator.',
                        $request->routeIs('navigators.share') => 'Check your account and preview the latest references. Libraries can hold 500 distinct sources, including pending suggestions.',
                        $request->routeIs('navigators.links.*') => 'Check your account and the latest map. Each connection can only be added once.',
                        default => 'Your account or research has changed. Check the latest version before trying again.',
                    },
                    419 => 'This page has expired. Open your Navigator again before making changes.',
                    422 => match (true) {
                        $request->routeIs('navigators.citation') => 'Check the title, publication year or date, access date, DOI and ISBN check digit.',
                        $request->routeIs('navigators.export') => 'Select up to 500 reviewed citations to export.',
                        $request->routeIs('navigators.links.*') => 'Choose two different items in this Navigator.',
                        $request->routeIs('navigators.share', 'libraries.*') => 'Select reviewed references and check the library name, destination or username.',
                        $request->routeIs('navigators.layout') => 'Check the available communities, spheres and tags. Each list can have up to 24 entries.',
                        $request->routeIs('navigators.watch') => 'Enter a valid public HTTP or HTTPS page URL without a username or password.',
                        $request->routeIs('inbox.*', 'navigators.calendar*') => 'Check your selection and try again.',
                        $request->routeIs('navigators.show') => 'Use up to 20 words. Web and combined searches need a query. Enter up to eight domains or community short names, separated by commas.',
                        $request->routeIs('navigators.annotations.*') => 'Add a passage, interpretation or question and a valid date.',
                        $request->routeIs('navigators.searches.*') => 'Check the search and choose a unique search name in this Navigator.',
                        default => 'Check the source, title and note. Each Navigator needs a different name.',
                    },
                    429 => 'Please wait a minute before trying again.',
                    default => 'We couldn’t reach your research. Check your Navigator before retrying a save.',
                };

                $draft = in_array($status, [409, 429, 503], true) ? $request->attributes->get('navigator_note') : null;

                return response()->view('navigator-error', compact('status', 'message', 'draft'), $status,
                    $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [])
                    ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
            }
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
                    $retryUrl = route($route, ['return_to' => ForumApi::returnTo($request->input('return_to'))]);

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
                $retryUrl = $status === 422 ? null : route('page.links', ['url' => $url, 'direction' => $direction, 'page' => max(1, min(100, $page ?: 1))] + SearchContext::parameters($request));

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
            $retryUrl = $status === 422 ? null : route($route, ['q' => $query, 'page' => max(1, min(100, $page ?: 1))] + ($searchMode === 'images' ? SearchContext::parameters($request) : []));

            return response()->view('search-error', compact('status', 'heading', 'message', 'query', 'retryUrl', 'searchMode'), $status,
                $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : []);
        });
    })->create();
