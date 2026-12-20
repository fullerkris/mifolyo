@props(['activity', 'manage' => false])
<div class="mf-activity">
    @forelse ($activity['data'] as $message)
        @php
            $label = ['discussion' => 'New discussion', 'reply' => 'Reply to you', 'scheduled' => 'Event added', 'rescheduled' => 'Event updated', 'cancelled' => 'Event cancelled'][$message['kind']];
            $url = !empty($message['post_id'])
                ? route('threads.show', $message['post_id']).(!empty($message['comment_id']) ? '#comment-'.$message['comment_id'] : '')
                : route('communities.calendar', ['slug' => $message['community'], 'event' => $message['event_id']]);
        @endphp
        <article @class(['mf-message', 'is-unread' => !$message['read']])>
            <p class="mf-muted">{{ !$message['read'] ? 'Unread · ' : '' }}{{ $label }}</p>
            <a href="{{ $url }}">{{ $message['title'] }}</a>
            @if (!empty($message['cancelled']) && $message['kind'] !== 'cancelled')<span class="mf-cancelled">Now cancelled</span>@endif
            <div class="mf-board-actions">
                <time class="mf-muted">{{ substr($message['created_at'], 0, 16) }} UTC</time>
                @if ($manage)
                    <form action="{{ route('inbox.update', $message['id']) }}" method="POST">
                        <x-community-account />
                        @method('PUT')
                        <input type="hidden" name="page" value="{{ $activity['current_page'] }}">
                        <button class="mf-text-link" name="read" value="{{ $message['read'] ? '0' : '1' }}">{{ $message['read'] ? 'Mark unread' : 'Mark read' }}</button>
                    </form>
                @endif
            </div>
        </article>
    @empty
        <p class="mf-muted">No activity yet.</p>
    @endforelse
</div>
