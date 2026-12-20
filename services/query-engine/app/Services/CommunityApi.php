<?php

namespace App\Services;

use Illuminate\Http\Request;

class CommunityApi
{
    public function __construct(private ForumApi $forum, private Request $request) {}

    public function page(string $path, array $filters): array
    {
        $response = $this->forum->call($this->request, 'get', $path, $filters + ['per_page' => 12]);
        abort_if($response->status() === 422, 422);
        $data = $this->forum->data($response);
        abort_unless(array_is_list($data) && count($data) <= 12
            && $response->json('current_page') === (int) ($filters['page'] ?? 1)
            && is_int($response->json('last_page')) && $response->json('last_page') > 0, 503);
        foreach ($data as $item) {
            abort_unless(is_int($item['id'] ?? null) && $item['id'] > 0, 503);
        }

        return $response->json();
    }

    public function read(string $path): array
    {
        return $this->forum->data($this->forum->call($this->request, 'get', $path));
    }

    public function write(string $method, string $path, array $payload = []): array
    {
        $response = $this->forum->call($this->request, $method, $path, $payload);
        if ($response->status() === 429) {
            $seconds = (int) $response->header('Retry-After');
            abort(429, '', ['Retry-After' => $seconds > 0 && $seconds <= 3600 ? $seconds : 60]);
        }
        if (in_array($response->status(), [409, 422, 423], true)) {
            abort($response->status());
        }

        return $this->forum->data($response);
    }
}
