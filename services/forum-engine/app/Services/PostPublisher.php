<?php

namespace App\Services;

use App\Models\Community;
use App\Models\Post;
use App\Models\PostTag;
use App\Models\User;
use App\Support\SourceUrlNormalizer;
use Illuminate\Support\Str;

class PostPublisher
{
    public function __construct(private ActivityInbox $inbox) {}

    /** Both endpoints enter with a locked actor and validated, format-specific fields. */
    public function publish(User $author, array $input): Post
    {
        $board = Community::where('slug', $input['community_slug'])->lockForUpdate()->firstOrFail();
        $thread = isset($input['source_url']);
        if ($board->is_private && ! $board->memberships()->where('user_id', $author->id)->exists()) {
            abort(403, $thread ? 'You must be a member to create a thread in this private community.'
                : 'You must be a member to post in this private community.');
        }

        $url = $input['source_url'] ?? $input['url'] ?? null;
        $identity = $url === null ? [] : SourceUrlNormalizer::normalizeV1($url);
        $base = substr(Str::slug($input['title']), 0, 300);
        if ($base === '') {
            $base = $thread ? 'thread' : 'post';
        }
        $slug = $base;
        for ($suffix = 2; $board->posts()->where('slug', $slug)->exists(); $suffix++) {
            $slug = $base.'-'.$suffix;
        }
        $post = $board->posts()->create($identity + [
            'author_user_id' => $author->id,
            'title' => $input['title'],
            'slug' => $slug,
            'body' => $input['body'] ?? null,
            'content_type' => $url === null ? 'text' : 'link',
            'url' => $identity['source_url'] ?? null,
            'reading_url' => $url,
            'is_nsfw' => $input['is_nsfw'] ?? false,
            'published_at' => now(),
        ]);
        if (! empty($input['tags'])) {
            PostTag::replace($post, $input['tags']);
        }
        $board->update(['post_count' => $board->post_count + 1, 'last_posted_at' => $post->published_at]);

        $post->setRelation('community', $board);
        $this->inbox->published($post);

        return $post->load('author:id,name,username,level');
    }
}
