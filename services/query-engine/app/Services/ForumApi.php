<?php

namespace App\Services;

use App\Support\SearchContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ForumApi
{
    public function call(Request $request, string $method, string $path, array $data = []): Response
    {
        $client = Http::baseUrl(config('services.forum.base_url'))->acceptJson()
            ->timeout(config('services.forum.timeout_seconds'))->connectTimeout(3)->withoutRedirecting();
        if ($encrypted = $request->session()->get('forum.token')) {
            try {
                $client = $client->withToken(Crypt::decryptString($encrypted));
            } catch (DecryptException) {
                $request->session()->forget('forum');
            }
        }
        try {
            $response = $client->{$method}($path, $data);
        } catch (ConnectionException) {
            throw new HttpException(503, 'The community service could not be reached.');
        }
        if ($response->status() === 401) {
            $request->session()->forget('forum');
        }

        return $response;
    }

    public function data(Response $response): array
    {
        abort_unless($response->successful(), in_array($response->status(), [401, 403, 404, 429], true) ? $response->status() : 503);
        $data = $response->json('data');
        abort_unless(is_array($data), 503);

        return $data;
    }

    public function workspaces(Request $request): array
    {
        $workspaces = $this->data($this->call($request, 'get', '/api/navigators'));
        abort_unless(array_is_list($workspaces), 503);
        foreach ($workspaces as $workspace) {
            abort_unless(is_int($workspace['id'] ?? null) && is_string($workspace['name'] ?? null)
                && is_int($workspace['sources_count'] ?? null) && is_array($workspace['collections'] ?? [])
                && ! array_filter($workspace['collections'] ?? [], fn ($label) => ! is_string($label)), 503);
        }

        return $workspaces;
    }

    public static function returnTo(mixed $path): string
    {
        if (is_string($path) && preg_match('~\A/communities/[a-z0-9_-]+/appearance\z~', $path)) {
            return $path;
        }
        if (is_string($path) && preg_match('~\A/(?:communities(?:/[a-z0-9_-]+)?|spheres/[a-z0-9_-]+|moderation)(?:\?(?:mine=1|sort=(?:new|top|hot)|view=(?:open|resolved|dismissed|history)|page=[1-9][0-9]*)(?:&page=[1-9][0-9]*)?)?\z~', $path)) {
            return $path;
        }
        if (is_string($path) && preg_match('~\A/(?:inbox|libraries(?:/[1-9][0-9]*)?|navigators(?:/[1-9][0-9]*(?:/(?:dashboard|customize|calendar|watches|citations|map|sharing))?)?|communities/[a-z0-9_-]+/calendar(?:\?event=[1-9][0-9]*)?)\z~', $path)) {
            return $path;
        }
        if (is_string($path) && str_ends_with($path, '#mf-return')) {
            $search = SearchContext::url(substr($path, 0, -strlen('#mf-return')));

            return $search === null ? '/' : $search.'#mf-return';
        }
        if (is_string($path) && (str_starts_with($path, '/forum') || str_starts_with($path, '/tags/') || str_starts_with($path, '/contributors/'))) {
            return SearchContext::url($path) ?? '/';
        }
        if (is_string($path) && preg_match('~\A(/threads/[1-9][0-9]*(?:\?[^#]*)?)#(?:comment-[1-9][0-9]*|thread-votes)\z~', $path, $matches)) {
            return self::returnTo($matches[1]) === $matches[1] ? $path : '/';
        }

        // Only local reading journeys and the account screen are valid return targets.
        return is_string($path) && ! preg_match('/[\\\\\x00-\x20\x7f]/', $path)
            && preg_match('~\A/(?:threads/[1-9][0-9]*|discussions|search(?:/exact)?|images|page-links|account|topics|guidelines)?(?:\?[^#]*)?\z~', $path)
            ? $path : '/';
    }
}
