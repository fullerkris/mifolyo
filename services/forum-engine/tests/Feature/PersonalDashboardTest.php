<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityEvent;
use App\Models\Post;
use App\Models\Sphere;
use App\Models\User;
use App\Services\ActivityInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonalDashboardTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://EXAMPLE.test:443/weather#measurements';

    private User $owner;

    private User $reader;

    private Community $board;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->reader = User::factory()->create(['interests' => ['science']]);
        $this->board = Community::create(['name' => 'Weather', 'slug' => 'weather', 'owner_user_id' => $this->owner->id]);
        $this->board->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->board->placements()->create(['sphere_id' => Sphere::where('slug', 'science')->value('id')]);
        $this->asReader($this->reader);
    }

    private function asReader(User $reader): void
    {
        $token = Str::random(32);
        $reader->forceFill(['api_token' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token);
    }

    private function workspace(string $template = 'personal'): int
    {
        return $this->postJson('/api/navigators', ['name' => $template, 'template' => $template, 'copy_interests' => true])
            ->assertCreated()->json('data.id');
    }

    private function discussion(string $title, array $extra = []): int
    {
        return $this->postJson('/api/threads', $extra + [
            'title' => $title, 'community_slug' => 'weather', 'source_url' => 'https://example.test/weather#other', 'tags' => ['rain'],
        ])->assertCreated()->json('data.id');
    }

    private function event(string $title): array
    {
        return [
            'title' => $title, 'location' => 'Library',
            'starts_at' => now()->addDay()->format('Y-m-d\TH:i'), 'ends_at' => now()->addDays(2)->format('Y-m-d\TH:i'),
        ];
    }

    public function test_private_templates_preferences_filtering_and_stale_layouts(): void
    {
        $personal = '/api/navigators/'.$this->workspace().'/dashboard';
        $blank = '/api/navigators/'.$this->workspace('blank').'/dashboard';
        $this->discussion('Rainfall');
        $this->discussion('Hidden topic', ['tags' => ['storm']]);
        $this->discussion('Adult', ['is_nsfw' => true]);
        $this->postJson($personal)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.settings.spheres', ['science'])->assertJsonCount(2, 'data.feed.data')
            ->assertJsonPath('data.suggestions.0.slug', 'weather')->assertDontSee('Adult');
        $this->postJson($blank)->assertJsonPath('data.settings.spheres', [])->assertJsonMissingPath('data.feed');
        $layout = ['revision' => 1, 'layout' => [['questions'], ['feed', 'library'], ['suggestions', 'pins']],
            'feed' => 'following', 'recommendations' => 'fewer', 'pins' => ['weather'], 'spheres' => [],
            'tags' => ['#RAIN'], 'muted' => ['Storm']];
        $this->putJson($blank, ['layout' => [['feed'], ['feed'], []]] + $layout)->assertUnprocessable();
        $this->putJson($blank, $layout)->assertOk()->assertJsonPath('data.revision', 2);
        $this->putJson($blank, $layout)->assertConflict();
        $this->postJson($blank)->assertJsonPath('data.settings.layout', $layout['layout'])
            ->assertJsonPath('data.settings.tags', ['rain'])->assertJsonCount(1, 'data.feed.data')
            ->assertJsonPath('data.feed.data.0.title', 'Rainfall')->assertDontSee('Hidden topic');
        $this->postJson($personal)->assertJsonPath('data.revision', 1)->assertJsonCount(2, 'data.feed.data');
        $this->assertDatabaseCount('community_memberships', 1);
        $this->assertDatabaseCount('tag_follows', 0);
        $this->board->update(['is_private' => true]);
        $this->postJson($blank)->assertJsonPath('data.pins', [])->assertJsonPath('data.settings.pins', [])
            ->assertJsonPath('data.feed.data', [])->assertDontSee('Weather');
        $this->putJson($blank, ['revision' => 2] + $layout)->assertUnprocessable();
        $this->asReader($this->owner);
        $this->postJson($personal)->assertNotFound();
        $this->putJson($blank, $layout)->assertNotFound();
    }

    public function test_live_agendas_are_owner_managed_deduplicated_and_recheck_private_access(): void
    {
        $path = '/api/navigators/'.$this->workspace().'/calendar';
        $other = '/api/navigators/'.$this->workspace('project').'/calendar';
        $events = '/api/communities/weather/events';
        $this->postJson($events, $this->event('Workshop'))->assertForbidden();
        $this->board->update(['is_private' => true]);
        $this->getJson($events)->assertNotFound();
        $this->postJson("$path/entries", ['community_id' => $this->board->id])->assertNotFound();
        $this->board->memberships()->create(['user_id' => $this->reader->id, 'role' => 'member']);
        $this->postJson("$path/entries?alerts=1", ['community_id' => $this->board->id])->assertOk();
        $this->asReader($this->owner);
        $this->postJson($path)->assertNotFound();
        $this->postJson($events, ['ends_at' => '2000-01-01T00:00'] + $this->event('Bad time'))->assertUnprocessable();
        $id = $this->postJson($events, $this->event('Workshop'))->assertCreated()->json('data.id');
        $this->asReader($this->reader);
        $this->getJson('/api/inbox')->assertJsonPath('data.activity.unread', 0);
        $entry = $this->postJson("$path/entries", ['community_event_id' => $id, 'alerts' => true])->assertOk()->json('data.id');
        $this->postJson("$path/entries", ['community_event_id' => $id])->assertJsonPath('data.id', $entry);
        $this->postJson("$path/entries", ['community_id' => $this->board->id, 'alerts' => true])->assertOk();
        $this->postJson($path)->assertJsonCount(1, 'data.data')->assertJsonCount(2, 'data.entries');
        $this->postJson($path, ['community_id' => 888])->assertJsonCount(0, 'data.data');
        $this->postJson($other)->assertJsonCount(0, 'data.data');
        $this->deleteJson("$other/entries/$entry")->assertNotFound();
        $this->asReader($this->owner);
        $this->putJson("$events/$id", ['revision' => 1] + $this->event('Changed'))->assertOk();
        $this->deleteJson("$events/$id", ['revision' => 1])->assertConflict();
        $this->deleteJson("$events/$id", ['revision' => 2])->assertOk();
        $this->putJson("$events/$id", ['revision' => 3] + $this->event('Revived'))->assertConflict();
        app(ActivityInbox::class)->scheduled(CommunityEvent::findOrFail($id), $this->owner);
        $this->asReader($this->reader);
        $this->getJson($events)->assertJsonPath('data.data.0.title', 'Changed');
        $this->postJson($path)->assertJsonPath('data.data.0.title', 'Changed')->assertJsonPath('data.data.0.revision', 3)
            ->assertJsonPath('data.data.0.cancelled_at', fn ($value) => $value !== null);
        $this->getJson('/api/inbox')->assertJsonPath('data.activity.unread', 2)->assertJsonPath('data.activity.data.0.kind', 'cancelled');
        $this->board->memberships()->where('user_id', $this->reader->id)->delete();
        $this->getJson('/api/inbox')->assertJsonPath('data.activity.unread', 0)->assertDontSee('Changed');
        $this->postJson($path)->assertJsonPath('data.data', [])->assertDontSee('Weather')->assertDontSee('Changed');
        $this->deleteJson("$path/entries/$entry")->assertOk();
    }

    public function test_watches_are_separate_from_saves_and_have_one_shared_read_state(): void
    {
        $id = $this->workspace();
        $second = $this->workspace('research');
        $path = "/api/navigators/$id/watches";
        $other = "/api/navigators/$second/watches";
        $source = ['navigator_id' => $id, 'title' => 'My reading', 'source_url' => self::URL];
        $this->postJson('/api/navigator-sources?watch=1', $source)->assertCreated();
        $this->postJson($path)->assertJsonCount(0, 'data.watches');
        $this->postJson('/api/navigator-sources', $source + ['watch' => true])->assertOk();
        $this->putJson($path, ['source_url' => self::URL])->assertOk();
        $watch = $this->postJson($path)->assertJsonCount(1, 'data.watches')->json('data.watches.0.id');
        $this->postJson("/api/navigators/$id/search")->assertJsonPath('data.sources.0.watch_id', $watch);
        $this->putJson($other, ['source_url' => self::URL])->assertOk();
        $this->deleteJson("$other/$watch")->assertNotFound();
        $this->discussion('My own post');
        $this->assertDatabaseCount('inbox_items', 0);
        $this->asReader($this->owner);
        $this->putJson($path, ['source_url' => self::URL])->assertNotFound();
        $this->board->update(['is_private' => true]);
        $this->discussion('Private');
        $this->board->update(['is_private' => false]);
        $this->discussion('Different query', ['source_url' => 'https://example.test/weather?q=other']);
        $post = $this->discussion('New observations');
        app(ActivityInbox::class)->published(Post::findOrFail($post));
        $this->assertDatabaseCount('inbox_items', 1);
        $this->assertDatabaseCount('inbox_targets', 2);
        $this->asReader($this->reader);
        $message = $this->getJson('/api/inbox')->assertJsonPath('data.activity.unread', 1)->json('data.activity.data.0.id');
        $this->putJson("/api/inbox/$message", ['read' => true])->assertOk();
        $this->postJson($other)->assertJsonPath('data.activity.unread', 0)->assertJsonPath('data.activity.data.0.read', true);
        $this->deleteJson("$path/$watch")->assertOk();
        $this->postJson($path)->assertJsonPath('data.activity.data', []);
        $this->postJson($other)->assertJsonCount(1, 'data.activity.data');
        $this->asReader($this->owner);
        $this->putJson("/api/inbox/$message", ['read' => false])->assertNotFound();
        $this->discussion('Another update');
        $this->asReader($this->reader);
        $this->postJson($path)->assertJsonPath('data.activity.data', []);
        $this->postJson($other)->assertJsonCount(2, 'data.activity.data');
        Post::whereKey($post)->update(['is_removed' => true]);
        $this->getJson('/api/inbox')->assertJsonCount(1, 'data.activity.data')->assertDontSee('New observations');
    }

    public function test_participation_requires_opt_in_and_cannot_reverse_an_explicit_unwatch(): void
    {
        $path = '/api/navigators/'.$this->workspace().'/watches';
        $other = '/api/navigators/'.$this->workspace('research').'/watches';
        $id = $this->discussion('Existing thread');
        $this->assertDatabaseCount('url_watches', 0);
        $this->putJson($path, ['participation' => true])->assertOk();
        $this->postJson("/api/posts/$id/comments", ['body' => 'Joined'])->assertCreated();
        $watch = $this->postJson($path)->assertJsonPath('data.watches.0.origin', 'participation')->json('data.watches.0.id');
        $this->postJson($other)->assertJsonPath('data.watches', []);
        $this->deleteJson("$path/$watch")->assertOk();
        $this->discussion('Participating again');
        $this->postJson($path)->assertJsonPath('data.watches', []);
        $this->putJson($path, ['source_url' => self::URL])->assertOk();
        $watch = $this->postJson($path)->assertJsonPath('data.watches.0.origin', 'explicit')->json('data.watches.0.id');
        $this->putJson($path, ['participation' => false])->assertOk();
        $this->deleteJson("$path/$watch")->assertOk();
        $this->assertDatabaseMissing('url_watches', ['source_url' => 'https://example.test/weather']);
        $this->putJson($path, ['participation' => true])->assertOk();
        $this->postJson("/api/posts/$id/comments", ['body' => 'Still in this discussion'])->assertCreated();
        $this->postJson($path)->assertJsonPath('data.watches', []);
        $this->discussion('A new page', ['source_url' => 'https://example.test/clouds']);
        $this->postJson($path)->assertJsonCount(1, 'data.watches')->assertJsonPath('data.watches.0.source_url', 'https://example.test/clouds');
    }

    public function test_only_direct_replies_notify_and_removed_replies_disappear_before_counts(): void
    {
        $id = $this->discussion('My question');
        $path = "/api/posts/$id/comments";
        $this->asReader($this->owner);
        $this->postJson($path, ['body' => 'Before opt in'])->assertCreated();
        $this->asReader($this->reader);
        $this->putJson('/api/inbox', ['replies' => true])->assertOk();
        $parent = $this->postJson($path, ['body' => 'My own reply'])->assertCreated()->json('data.id');
        $this->assertDatabaseCount('inbox_items', 0);
        $this->asReader($this->owner);
        $answer = $this->postJson($path, ['parent_comment_id' => $parent, 'body' => 'Answer'])->assertCreated()->json('data.id');
        $this->postJson($path, ['parent_comment_id' => $answer, 'body' => 'Aside'])->assertCreated();
        $this->asReader($this->reader);
        $this->getJson('/api/inbox')->assertJsonPath('data.activity.unread', 1)->assertJsonPath('data.activity.data.0.comment_id', $answer);
        Comment::whereKey($answer)->update(['author_deleted_at' => now()]);
        $this->getJson('/api/inbox')->assertJsonPath('data.activity.unread', 0);
    }
}
