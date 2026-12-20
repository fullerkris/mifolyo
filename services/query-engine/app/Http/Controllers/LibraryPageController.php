<?php

namespace App\Http\Controllers;

use App\Services\CommunityApi;
use App\Support\Bibliography;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class LibraryPageController extends Controller
{
    private static function viewer(Request $request, array $data): void
    {
        abort_unless(array_key_exists('viewer_id', $data) && $data['viewer_id'] === $request->session()->get('forum.user.id'), 503);
    }

    private static function checkSummary(array $book, bool $signedIn, bool $new = false): void
    {
        abort_unless(($new || is_int($book['id'] ?? null)) && is_string($book['title'] ?? null)
            && is_string($book['owner'] ?? null) && is_bool($book['mine'] ?? null)
            && in_array($book['audience'] ?? null, ['public', 'invite', 'community'], true)
            && ($signedIn || ($book['audience'] === 'public' && ! $book['mine']))
            && ($book['audience'] !== 'community' ? ! isset($book['community'])
                : is_int($book['community']['id'] ?? null) && is_string($book['community']['name'] ?? null)
                && is_string($book['community']['slug'] ?? null) && preg_match('/^[a-z0-9_-]+$/D', $book['community']['slug'])), 503);
    }

    public static function directory(Request $request, CommunityApi $api): array
    {
        $data = $api->read('/api/libraries');
        self::viewer($request, $data);
        $signedIn = $data['viewer_id'] !== null;
        foreach (['libraries', 'invitations', 'boards'] as $key) {
            abort_unless(is_array($data[$key] ?? null) && array_is_list($data[$key]), 503);
        }
        abort_if(! $signedIn && ($data['invitations'] || $data['boards']), 503);
        foreach ($data['libraries'] as $book) {
            abort_unless(is_array($book), 503);
            self::checkSummary($book, $signedIn);
        }
        foreach ($data['invitations'] as $invite) {
            abort_unless(is_int($invite['id'] ?? null) && is_string($invite['title'] ?? null) && is_string($invite['owner'] ?? null), 503);
        }
        foreach ($data['boards'] as $board) {
            abort_unless(is_int($board['id'] ?? null) && is_string($board['name'] ?? null), 503);
        }

        return $data;
    }

    public function index(Request $request, CommunityApi $api)
    {
        return view('libraries', self::directory($request, $api));
    }

    public function show(Request $request, CommunityApi $api, int $library)
    {
        $book = $api->read("/api/libraries/$library");
        self::viewer($request, $book);
        self::checkSummary($book, $book['viewer_id'] !== null);
        abort_unless($book['id'] === $library && is_array($book['references'] ?? null) && array_is_list($book['references'])
            && is_array($book['members'] ?? null) && array_is_list($book['members'])
            && (! $book['members'] || ($book['mine'] && $book['audience'] === 'invite')), 503);
        foreach ($book['references'] as $entry) {
            abort_unless(is_int($entry['id'] ?? null) && is_bool($entry['approved'] ?? null) && ($entry['approved'] || $book['mine']), 503);
            Bibliography::check($entry['reference'] ?? null);
        }
        foreach ($book['members'] as $member) {
            abort_unless(is_string($member['username'] ?? null) && is_bool($member['accepted'] ?? null), 503);
        }

        return view('library', ['book' => $book, 'id' => $library]);
    }

    public function share(Request $request, CommunityApi $api, int $navigator)
    {
        $confirm = $request->isMethod('put');
        $input = Validator::make($request->post(), [
            'sources' => ['required', 'array', 'list', 'max:100'], 'sources.*' => ['integer', 'distinct', 'min:1'],
            'destination' => ['required', 'string', 'regex:/\A(?:invite|public|(?:community|library):[1-9]\d*)\z/'],
            'title' => ['nullable', 'string', 'max:120'],
            'preview' => [$confirm ? 'required' : 'prohibited', 'string', 'size:64'],
        ])->validate();
        [$audience, $id] = array_pad(explode(':', $input['destination']), 2, null);
        $payload = ['sources' => $input['sources']];
        if ($audience === 'library') {
            $payload['library_id'] = (int) $id;
        } else {
            abort_unless(isset($input['title']), 422);
            $payload += ['title' => $input['title'], 'audience' => $audience];
            if ($id) {
                $payload['community_id'] = (int) $id;
            }
        }
        if ($confirm) {
            $payload['preview'] = $input['preview'];
        }
        $result = $api->write($confirm ? 'put' : 'post', "/api/navigators/$navigator/sharing", $payload);
        self::viewer($request, $result);
        abort_unless(($result['navigator_id'] ?? null) === $navigator, 503);
        if ($confirm) {
            abort_unless(is_int($result['id'] ?? null) && is_bool($result['submitted'] ?? null)
                && ($audience === 'library' ? $result['id'] === (int) $id : ! $result['submitted']), 503);

            return redirect()->route('libraries.show', $result['id'])->with('notice', $result['submitted']
                ? 'References submitted for owner review.' : 'References shared.');
        }
        $book = $result['library'] ?? null;
        abort_unless(is_array($book) && is_string($result['preview'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $result['preview'])
            && is_array($result['references'] ?? null) && array_is_list($result['references'])
            && count($result['references']) === count($input['sources']), 503);
        self::checkSummary($book, true, $audience !== 'library');
        abort_unless($audience === 'library' ? $book['id'] === (int) $id
            : ($audience === $book['audience'] && $book['mine'] && $book['title'] === $input['title']), 503);
        abort_if($audience === 'community' && $book['community']['id'] !== (int) $id, 503);
        foreach ($result['references'] as $reference) {
            Bibliography::check($reference);
        }

        return view('library-preview', compact('input', 'result', 'book', 'navigator'));
    }

    public function manage(Request $request, CommunityApi $api, int $library)
    {
        $input = Validator::make($request->post(), [
            'action' => ['required', 'in:invite,revoke,accept,leave,approve,remove,copy,delete'],
            'username' => ['required_if:action,invite,revoke', 'string', 'max:255'],
            'item' => ['required_if:action,approve,remove', 'integer', 'min:1'],
            'name' => ['required_if:action,copy', 'string', 'max:80'],
        ])->validate();
        $result = $api->write('post', "/api/libraries/$library", $input);
        self::viewer($request, $result);
        abort_unless(($result['id'] ?? null) === $library, 503);
        if ($input['action'] === 'copy') {
            abort_unless(is_int($result['navigator_id'] ?? null), 503);

            return redirect()->route('navigators.citations', $result['navigator_id'])->with('notice', 'References copied to a new private Navigator.');
        }

        return (in_array($input['action'], ['leave', 'delete'], true)
            ? redirect()->route('libraries.index') : redirect()->route('libraries.show', $library))
            ->with('notice', 'Library updated.');
    }
}
