<?php

namespace App\Services;

use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityEvent;
use App\Models\InboxItem;
use App\Models\Navigator;
use App\Models\Post;
use App\Models\UrlWatch;
use App\Models\User;
use App\Support\SourceUrlNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Record references in the publishing transaction. Never snapshot private titles or bodies. */
class ActivityInbox
{
    public function __construct(private DiscussionSearch $search) {}

    public function published(Post $post): void
    {
        if ($post->content_type !== 'link' || $post->is_nsfw || $post->community->is_nsfw
            || $post->source_url_canonicalization_version !== SourceUrlNormalizer::CANONICALIZATION_VERSION) {
            return;
        }
        UrlWatch::participated($post->author_user_id, $post);
        $watches = DB::table('url_watches as w')->where('origin', '!=', 'muted')
            ->where('source_url_hash', $post->source_url_hash)->where('source_url', $post->source_url);
        $this->deliver($watches, $post->community, $post->author_user_id, 'url_watch_id', [
            'occurrence' => "discussion:$post->id", 'kind' => 'discussion', 'post_id' => $post->id,
        ]);
    }

    public function replied(Post $post, Comment $comment, ?Comment $parent): void
    {
        if ($post->is_nsfw || $post->community->is_nsfw || ! $post->published_at || $post->published_at->isFuture()) {
            return;
        }
        UrlWatch::participated($comment->author_user_id, $post);
        $recipient = ($parent ?? $post)->author_user_id;
        if (! $recipient || $recipient === $comment->author_user_id) {
            return;
        }
        $reader = User::where('notify_replies', true)->find($recipient);
        if ($reader && $post->accessibleTo($reader)) {
            InboxItem::insertOrIgnore([
                'user_id' => $recipient, 'occurrence' => "reply:$comment->id", 'kind' => 'reply',
                'post_id' => $post->id, 'comment_id' => $comment->id, 'created_at' => now(),
            ]);
        }
    }

    public function scheduled(CommunityEvent $event, User $actor): void
    {
        $entries = DB::table('calendar_entries as w')->where('alerts', true)
            ->where(fn ($q) => $q->where('community_id', $event->community_id)->orWhere('community_event_id', $event->id));
        $this->deliver($entries, $event->community, $actor->id, 'calendar_entry_id', [
            'occurrence' => "event:$event->id:$event->revision",
            'kind' => $event->cancelled_at ? 'cancelled' : ($event->revision === 1 ? 'scheduled' : 'rescheduled'),
            'community_event_id' => $event->id,
        ]);
    }

    private function deliver(Query $selections, Community $community, int $actor, string $reference, array $event): void
    {
        $selections->join('navigators as n', 'n.id', '=', 'w.navigator_id')
            ->where('n.user_id', '!=', $actor)->select(['w.id', 'w.navigator_id', 'n.user_id']);
        if ($community->is_private) {
            $selections->whereIn('n.user_id', $community->memberships()->select('user_id')->toBase());
        }
        // One read state per account/occurrence, even across batches and overlapping selections.
        $selections->sharedLock()->chunkById(250, function (Collection $rows) use ($event, $reference) {
            $owners = $rows->pluck('user_id')->unique();
            InboxItem::insertOrIgnore($owners->map(fn ($id) => $event + ['user_id' => $id, 'created_at' => now()])->values()->all());
            $items = InboxItem::where('occurrence', $event['occurrence'])->whereIn('user_id', $owners)->pluck('id', 'user_id');
            DB::table('inbox_targets')->insertOrIgnore($rows->map(fn ($row) => [
                'inbox_item_id' => $items[$row->user_id], 'navigator_id' => $row->navigator_id, $reference => $row->id,
            ])->all());
        }, 'w.id', 'id');
    }

    public function visible(User $reader, ?Navigator $navigator = null): Builder
    {
        $targets = DB::table('inbox_targets')->select('inbox_item_id')
            ->when($navigator, fn ($q) => $q->where('navigator_id', $navigator->id));
        $posts = $this->search->visible($reader)->select('id');
        $comments = Comment::where('is_removed', false)->whereNull('author_deleted_at')->select('id');
        $events = CommunityEvent::visibleTo($reader)->select('id');

        return InboxItem::where('user_id', $reader->id)
            ->where(function ($q) use ($navigator, $targets) {
                $q->whereIn('id', $targets);
                if (! $navigator) {
                    $q->orWhere('kind', 'reply');
                }
            })
            ->where(fn ($q) => $q->whereIn('post_id', $posts)->orWhereIn('community_event_id', $events))
            ->where(fn ($q) => $q->whereNull('comment_id')->orWhereIn('comment_id', $comments));
    }

    public function page(User $reader, ?Navigator $navigator = null, int $page = 1, int $size = 15): array
    {
        $query = $this->visible($reader, $navigator);
        $unread = (clone $query)->whereNull('read_at')->count();
        $items = $query->with(['post:id,title', 'event:id,title,community_id,cancelled_at', 'event.community:id,slug'])
            ->latest('id')->paginate($size, ['*'], 'page', $page);

        return [
            'unread' => $unread, 'current_page' => $page, 'last_page' => $items->lastPage(),
            'data' => $items->getCollection()->map(fn ($item) => [
                'id' => $item->id, 'kind' => $item->kind, 'created_at' => $item->created_at, 'read' => $item->read_at !== null,
                'title' => $item->post?->title ?? $item->event?->title, 'post_id' => $item->post_id, 'comment_id' => $item->comment_id,
                'event_id' => $item->community_event_id, 'community' => $item->event?->community?->slug,
                'cancelled' => $item->event?->cancelled_at !== null,
            ]),
        ];
    }
}
