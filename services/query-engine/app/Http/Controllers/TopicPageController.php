<?php

namespace App\Http\Controllers;

use App\Services\ForumApi;
use App\Support\SearchResultPresenter;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class TopicPageController extends Controller
{
    public function index(Request $request, ForumApi $forum)
    {
        $input = $request->validate([
            'topic' => ['sometimes', 'required', 'string', Rule::in(array_keys(config('topics')))],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
        ]);
        $threads = [];
        $meta = null;
        $status = 200;
        $headers = [];
        try {
            $response = $forum->call($request, 'get', '/api/threads/suggestions', $input);
            if ($response->status() === 401) {
                return redirect()->route('account.sign-in', ['return_to' => ForumApi::returnTo($request->getRequestUri())]);
            }
            $threads = $forum->data($response);
            $meta = $response->json('meta');
            abort_unless(is_array($meta) && is_bool($meta['personalized'] ?? null)
                && is_array($meta['topics'] ?? null) && array_is_list($meta['topics'])
                && count($meta['topics']) > 0 && count(array_filter($meta['topics'], fn ($topic) => is_string($topic) && isset(config('topics')[$topic]))) === count($meta['topics'])
                && is_int($meta['total'] ?? null) && $meta['total'] >= 0
                && ($meta['current_page'] ?? null) === (int) ($input['page'] ?? 1)
                && is_int($meta['last_page'] ?? null) && $meta['last_page'] >= 1
                && array_is_list($threads) && count($threads) <= 12, 503);
            foreach ($threads as $thread) {
                abort_unless(is_array($thread) && is_int($thread['id'] ?? null) && $thread['id'] > 0
                    && is_string($thread['title'] ?? null) && SearchResultPresenter::isSourceUrl($thread['source_url'] ?? null)
                    && in_array(data_get($thread, 'community.slug'), $meta['topics'], true), 503);
            }
        } catch (HttpExceptionInterface $exception) {
            $status = $exception->getStatusCode() === 429 ? 429 : 503;
            if (isset($response) && $response->header('Retry-After')) {
                $headers['Retry-After'] = $response->header('Retry-After');
            }
            $threads = [];
            $meta = null;
        }

        return response()->view('topics', compact('threads', 'meta', 'input', 'status'), $status, $headers);
    }
}
