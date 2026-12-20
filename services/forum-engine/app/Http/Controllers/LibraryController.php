<?php

namespace App\Http\Controllers;

use App\Models\Community;
use App\Models\Navigator;
use App\Models\ResearchLibrary;
use App\Models\User;
use App\Services\ResearchReferences;
use App\Support\SourceUrlNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class LibraryController extends Controller
{
    private function result(?User $viewer, array $data): JsonResponse
    {
        return response()->json(['data' => ['viewer_id' => $viewer?->id] + $data])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user('api');
        $libraries = ResearchLibrary::visibleTo($user)->with(['owner:id,username', 'community:id,name,slug'])
            ->latest('id')->get()->map(fn ($library) => $library->summary($user));
        $invitations = $user ? DB::table('library_invitations as i')->join('research_libraries as l', 'l.id', '=', 'i.library_id')
            ->join('users as u', 'u.id', '=', 'l.user_id')->where('i.user_id', $user->id)->where('i.accepted', false)
            ->get(['l.id', 'l.title', 'u.username as owner']) : [];
        $boards = $user ? Community::whereHas('memberships', fn ($m) => $m->where('user_id', $user->id)->where('role', 'owner'))
            ->orderBy('name')->get(['id', 'name', 'slug']) : [];

        return $this->result($user, compact('libraries', 'invitations', 'boards'));
    }

    public function show(Request $request, int $library): JsonResponse
    {
        $user = $request->user('api');
        $book = ResearchLibrary::visibleTo($user)->findOrFail($library);
        $members = $book->user_id === $user?->id && $book->audience === 'invite'
            ? DB::table('library_invitations')->join('users', 'users.id', '=', 'user_id')->where('library_id', $library)
                ->get(['username', 'accepted']) : [];

        return $this->result($user, $book->summary($user) + ['references' => $book->references($user), 'members' => $members]);
    }

    /** Sign the exact audience and reference snapshot, then rebuild it under lock on confirmation. */
    public function share(Request $request, int $navigator): JsonResponse
    {
        $confirm = $request->isMethod('put');
        $input = Validator::make($request->post(), [
            'sources' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'sources.*' => ['required', 'integer', 'min:1', 'distinct'],
            'library_id' => ['sometimes', 'integer', 'min:1'],
            'audience' => ['required_without:library_id', 'prohibits:library_id', 'in:invite,community,public'],
            'title' => ['required_without:library_id', 'prohibits:library_id', 'string', 'max:120'],
            'community_id' => ['required_if:audience,community', 'prohibited_unless:audience,community', 'integer', 'min:1'],
            'preview' => [$confirm ? 'required' : 'prohibited', 'string', 'size:64'],
        ])->validate();

        return DB::transaction(function () use ($request, $input, $navigator, $confirm) {
            $user = $this->lockedActor($request);
            $workspace = Navigator::where('user_id', $user->id)->findOrFail($navigator);
            if (isset($input['library_id'])) {
                $book = $this->lockVisibleLibrary($user, $input['library_id']);
                abort_unless($book->canContribute($user), 403);
            } else {
                $book = new ResearchLibrary;
                $book->user_id = $user->id;
                $book->title = $input['title'];
                $book->audience = $input['audience'];
                if ($book->audience === 'community') {
                    $board = Community::lockForUpdate()->findOrFail($input['community_id']);
                    abort_unless($board->memberships()->where('user_id', $user->id)->where('role', 'owner')->exists(), 403);
                    $book->community_id = $board->id;
                }
            }
            $items = $workspace->sources()->whereKey($input['sources'])->orderBy('id')
                ->get(['id', 'citation', 'source_url', 'source_url_hash']);
            abort_unless($items->count() === count($input['sources']), 404);
            $references = $items->map(fn ($item) => ResearchReferences::snapshot($item))->all();
            $summary = $book->summary($user);
            $signature = hash_hmac('sha256', json_encode([$user->id, $navigator, $book->community_id, $summary, $items->modelKeys(), $references],
                JSON_THROW_ON_ERROR), config('app.key'));
            if (! $confirm) {
                return $this->result($user, ['navigator_id' => $navigator, 'library' => $summary, 'references' => $references, 'preview' => $signature]);
            }
            abort_unless(hash_equals($signature, $input['preview']), 409);
            $book->save();
            $rows = DB::table('library_references')->where('library_id', $book->id);
            abort_if($rows->count() + $items->count() > 500 || $rows->whereIn('source_url_hash', $items->pluck('source_url_hash'))->exists(), 409);
            foreach ($items as $i => $item) {
                DB::table('library_references')->insert([
                    'library_id' => $book->id, 'user_id' => $user->id, 'approved' => $book->user_id === $user->id,
                    'source_url_hash' => $item->source_url_hash, 'reference' => json_encode($references[$i], JSON_THROW_ON_ERROR),
                ]);
            }

            return $this->result($user, ['navigator_id' => $navigator, 'id' => $book->id, 'submitted' => ! $summary['mine']]);
        }, 3);
    }

    public function manage(Request $request, int $library): JsonResponse
    {
        $input = Validator::make($request->post(), [
            'action' => ['required', 'in:invite,revoke,accept,leave,approve,remove,copy,delete'],
            'username' => ['required_if:action,invite,revoke', 'string', 'max:255'],
            'item' => ['required_if:action,approve,remove', 'integer', 'min:1'],
            'name' => ['required_if:action,copy', 'string', 'max:80'],
        ])->validate();

        return DB::transaction(function () use ($request, $library, $input) {
            $user = $this->lockedActor($request);
            $action = $input['action'];
            $invites = DB::table('library_invitations')->where('library_id', $library);
            if (in_array($action, ['accept', 'leave'], true)) {
                ResearchLibrary::where('audience', 'invite')->lockForUpdate()->findOrFail($library);
                $invites->where('user_id', $user->id);
                if ($action === 'accept') {
                    abort_unless($invites->where('accepted', false)->update(['accepted' => true]), 404);
                } else {
                    abort_unless($invites->delete(), 404);
                    $this->removePending($library, $user->id);
                }
            } else {
                $book = $this->lockVisibleLibrary($user, $library);
                if ($action === 'copy') {
                    abort_unless($book->audience === 'public', 403);
                    $workspace = Navigator::named($user, $input['name']);
                    $items = $book->references($user, true);
                    abort_unless($items, 409);
                    foreach ($items as $item) {
                        $reference = $item['reference'];
                        $source = $workspace->sources()->make(['title' => $reference['title']]);
                        $source->source_url = $reference['source_url'];
                        $source->source_url_hash = SourceUrlNormalizer::normalizeV1($source->source_url)['source_url_hash'];
                        $source->citation = Arr::only($reference, ResearchReferences::FIELDS);
                        $source->save();
                    }

                    return $this->result($user, ['id' => $library, 'navigator_id' => $workspace->id]);
                }
                abort_unless($book->user_id === $user->id, 403);
                if ($action === 'delete') {
                    $book->delete();
                } elseif (in_array($action, ['invite', 'revoke'], true)) {
                    abort_unless($book->audience === 'invite', 403);
                    $target = User::where('username', $input['username'])->whereKeyNot($user->id)->firstOrFail();
                    if ($action === 'invite') {
                        abort_if($invites->where('user_id', $target->id)->exists(), 409);
                        $invites->insert(['library_id' => $library, 'user_id' => $target->id]);
                    } else {
                        abort_unless($invites->where('user_id', $target->id)->delete(), 404);
                        $this->removePending($library, $target->id);
                    }
                } else {
                    $item = DB::table('library_references')->where('library_id', $library)->where('id', $input['item']);
                    if ($action === 'approve') {
                        $author = $item->where('approved', false)->value('user_id');
                        abort_unless($author && ($book->audience === 'community'
                            ? $book->community->memberships()->where('user_id', $author)->lockForUpdate()->first()
                            : $invites->where('user_id', $author)->where('accepted', true)->exists()), 409);
                        $item->update(['approved' => true]);
                    } else {
                        abort_unless($item->delete(), 404);
                    }
                }
            }

            return $this->result($user, ['id' => $library]);
        }, 3);
    }

    private function lockVisibleLibrary(User $user, int $id): ResearchLibrary
    {
        $book = ResearchLibrary::visibleTo($user)->lockForUpdate()->findOrFail($id);
        // The visibility query may have waited for a concurrent revocation.
        // Check the grant again under lock before using a previously opened form.
        if ($book->audience === 'community') {
            $book->community->memberships()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
        } elseif ($book->audience === 'invite' && $book->user_id !== $user->id) {
            DB::table('library_invitations')->where('library_id', $id)->where('user_id', $user->id)
                ->where('accepted', true)->lockForUpdate()->firstOrFail();
        }

        return $book;
    }

    private function removePending(int $library, int $user): void
    {
        DB::table('library_references')->where('library_id', $library)->where('user_id', $user)->where('approved', false)->delete();
    }
}
