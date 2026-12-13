<?php

namespace App\Http\Controllers;

use App\Services\ForumApi;
use App\Support\ThreadContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ContributionController extends Controller
{
    public function __invoke(Request $request, ForumApi $forum, int $thread, ?int $comment = null): RedirectResponse
    {
        $back = ThreadContext::url($request, $thread, $comment);
        $actor = $request->session()->get('forum.user.id');
        if (! $actor || ! $request->session()->has('forum.token')) {
            return redirect()->route('account.sign-in', ['return_to' => $back]);
        }

        $delete = $request->isMethod('delete');
        $rules = ['content_revision' => ['required', 'integer', 'min:1']];
        if ($delete) {
            $rules['confirm_delete'] = ['accepted'];
        } elseif ($comment === null) {
            $rules['title'] = ['required', 'string', 'max:300'];
            $rules['body'] = ['present', 'nullable', 'string', 'max:50000'];
        } else {
            $rules['body'] = ['required', 'string', 'max:10000'];
        }

        // Keep edits separate from the reply composer and from other authors' sessions.
        $feedback = compact('actor', 'thread', 'comment', 'delete');
        if (! $delete) {
            foreach (['title' => 300, 'body' => $comment === null ? 50000 : 10000] as $field => $limit) {
                $value = $request->input($field);
                if (isset($rules[$field]) && (is_string($value) || $value === null) && mb_strlen((string) $value) <= $limit) {
                    $feedback['draft'][$field] = (string) $value;
                }
            }
        }
        $validator = Validator::make($request->all(), $rules, ['confirm_delete.accepted' => 'Confirm deletion before continuing.']);
        if ($validator->fails()) {
            if (! $validator->errors()->has('content_revision')) {
                $feedback['revision'] = (int) $request->input('content_revision');
            }

            return redirect($back)->with('contribution', $feedback + ['error' => $validator->errors()->first()]);
        }

        $input = $validator->validated();
        unset($input['confirm_delete']);
        $revision = (int) $input['content_revision'];
        $input['content_revision'] = $revision;
        $path = '/api/posts/'.$thread.($comment === null ? '' : '/comments/'.$comment);
        try {
            $response = $forum->call($request, $delete ? 'delete' : 'patch', $path, $input);
            $status = $response->status();
            $data = $response->json('data');
            if ($status === 200 && is_array($data) && ($data['post_id'] ?? null) === $thread
                && ($data['id'] ?? null) === ($comment ?? $thread) && ($data['deleted'] ?? null) === $delete
                && ($data['type'] ?? null) === ($comment === null ? 'post' : 'comment')
                && in_array($data['content_revision'] ?? null, $delete ? [$revision + 1] : [$revision, $revision + 1], true)) {
                $label = $comment === null ? 'Thread' : 'Reply';

                return redirect($back)->with('notice', $label.($delete ? ' deleted.' : ' saved.'));
            }
        } catch (HttpExceptionInterface) {
            $status = 503;
        }
        if ($status === 401) {
            return redirect()->route('account.sign-in', ['return_to' => $back])
                ->with('notice', 'Please sign in again and review the conversation before retrying.');
        }
        $message = match ($status) {
            403, 404 => 'This contribution is no longer available for you to change.',
            409 => 'This contribution changed elsewhere. Review the latest version before trying again.',
            422 => 'Check the title and text. Replies and text posts cannot be empty.',
            423 => 'This contribution is locked.',
            429 => 'Too many changes. Wait a minute before trying again.',
            default => 'Could not confirm the change. Check the conversation before trying again.',
        };

        return redirect($back)->with('contribution', $feedback + ['error' => $message, 'revision' => $revision]);
    }
}
