<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\Post;
use App\Models\Sphere;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublishingDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private Community $board;

    private const POST = [
        'community_slug' => 'rust', 'title' => 'My first instrument', 'body' => 'Measure rainfall with a sensor.',
        'tags' => ['#Rust', 'rust', 'WEATHER'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = User::factory()->create();
        $this->loginAs($this->author);
        $this->board = Community::create(['name' => 'Rust', 'slug' => 'rust']);
        $this->board->memberships()->create(['user_id' => $this->author->id, 'role' => 'owner']);
        foreach (['technology', 'electronics'] as $slug) {
            $this->board->placements()->create(['sphere_id' => Sphere::where('slug', $slug)->firstOrFail()->id]);
        }
    }

    private function loginAs(?User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->withoutToken();
        if ($user) {
            $token = Str::random(60);
            $user->forceFill(['api_token' => hash('sha256', $token), 'api_token_expires_at' => now()->addHour()])->save();
            $this->withToken($token);
        }
    }

    private function original(array $changes = []): int
    {
        return $this->postJson('/api/posts', $changes + self::POST)->assertCreated()->json('data.id');
    }

    public function test_one_board_has_two_formats_and_only_the_link_counts_against_the_v1_source(): void
    {
        $url = 'https://EXAMPLE.test:443/guide#rainfall';
        $original = $this->original(['body' => 'A link in the text is not a source: '.$url]);
        $linked = $this->postJson('/api/threads', ['source_url' => $url] + self::POST)
            ->assertCreated()->assertJsonPath('data.tags', ['rust', 'weather'])
            ->assertJsonPath('data.reading_url', $url)->assertJsonPath('data.source_url', 'https://example.test/guide')
            ->json('data.id');
        $this->assertDatabaseHas('posts', ['id' => $original, 'content_type' => 'text', 'source_url_hash' => null, 'url' => null]);
        $this->getJson('/api/feeds/community/rust')->assertJsonPath('total', 2)->assertJsonPath('data.0.tags', ['rust', 'weather']);
        $this->getJson('/api/threads/by-url?url='.urlencode($url))->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $linked);
        $this->postJson('/api/threads/counts', ['urls' => ['https://example.test/guide#another']])->assertJsonPath('data.0.count', 1);
        foreach ([['url' => $url], ['source_url' => $url], ['body' => ' '], ['content_type' => 'link'], ['tags' => ['#']],
            ['tags' => ['bad/tag']], ['tags' => ['bad' => 'shape']], ['tags' => array_fill(0, 9, 'a')], ['tags' => [str_repeat('b', 41)]]] as $change) {
            $this->postJson('/api/posts', $change + self::POST)->assertUnprocessable();
        }
        $this->assertSame(2, $this->board->refresh()->post_count);
    }

    public function test_global_tags_filters_counts_and_follows_are_scoped_before_pagination(): void
    {
        $one = $this->original();
        Community::create(['name' => 'Outdoors', 'slug' => 'outdoors']);
        $two = $this->original(['community_slug' => 'outdoors', 'tags' => ['weather', 'climate']]);
        Post::whereKey($two)->update(['score' => 5, 'published_at' => now()->subDays(2)]);
        $this->loginAs(null);
        $search = '/api/threads/search?tag=WeAtHer';
        $this->getJson($search.'&sort=top')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.id', $two)
            ->assertJsonPath('popular_tags.0', ['tag' => 'weather', 'total' => 2])->assertHeader('Cache-Control', 'no-store, private');
        foreach (['sphere=technology', 'sphere=electronics', 'community=rust', 'period=day', 'q=%23rust%20rainfall'] as $filter) {
            $this->getJson($search.'&'.$filter)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $one)
                ->assertDontSee('climate');
        }
        $this->getJson('/api/threads/search?q=climate')->assertJsonPath('data.0.community.slug', 'outdoors');
        $this->getJson($search.'&following=1')->assertUnauthorized();
        $this->loginAs($this->author);
        foreach (['#Weather', 'weather', 'rust'] as $tag) {
            $this->putJson('/api/tag-follows', compact('tag'))->assertOk()->assertJsonPath('data.following', true);
        }
        $this->getJson('/api/threads/search?following=1')->assertJsonPath('total', 2)->assertJsonPath('following', ['rust', 'weather']);
        $this->deleteJson('/api/tag-follows', ['tag' => '#WEATHER'])->assertOk();
        $this->getJson('/api/threads/search?following=1')->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $one);
        $this->loginAs(User::factory()->create());
        $this->getJson('/api/threads/search?following=1')->assertJsonPath('total', 0)->assertJsonPath('following', []);
        $this->author->delete();
        $this->assertDatabaseCount('tag_follows', 0);
    }

    public function test_text_and_replies_cannot_leak_hidden_posts_tags_facets_or_totals(): void
    {
        $public = $this->original();
        $board = Community::create(['name' => 'Hidden lab', 'slug' => 'hidden-lab', 'is_private' => true]);
        $board->memberships()->create(['role' => 'member', 'user_id' => $this->author->id]);
        $hidden = $this->original(['community_slug' => 'hidden-lab', 'title' => 'Classified rainfall', 'tags' => ['secret', 'weather']]);
        $this->postJson("/api/posts/$hidden/comments", ['body' => 'Protected reading'])->assertCreated();
        foreach ([['is_removed' => true], ['published_at' => now()->addDay()], ['published_at' => null], ['is_nsfw' => true]] as $update) {
            Post::whereKey($this->original(['title' => 'Hidden rainfall', 'tags' => ['secret', 'weather']]))->update($update);
        }
        $this->getJson('/api/threads/search?q=rainfall')->assertJsonPath('total', 2)->assertJsonPath('data.0.id', $hidden);
        $board->memberships()->delete();
        foreach ([$this->author, null] as $user) {
            $this->loginAs($user);
            foreach (['', '?q=rainfall', '?q=weather', '?tag=weather'] as $q) {
                $this->getJson('/api/threads/search'.$q)->assertOk()->assertJsonPath('total', 1)
                    ->assertJsonPath('data.0.id', $public)->assertDontSee('secret')->assertDontSee('Hidden')->assertDontSee('Classified');
            }
            foreach (['?q=Protected', '?tag=secret', '?community=hidden-lab'] as $q) {
                $this->getJson('/api/threads/search'.$q)->assertJsonPath('total', 0)->assertJsonPath('popular_tags', [])
                    ->assertDontSee('hidden-lab');
            }
        }
    }

    public function test_relevance_then_stable_order_and_one_result_per_matching_thread(): void
    {
        $title = $this->original(['title' => 'Rainfall guide']);
        $body = $this->original();
        $post = $this->original(['body' => 'No precipitation']);
        for ($i = 0; $i < 2; $i++) {
            $id = $this->postJson("/api/posts/$post/comments", ['body' => 'Rainfall log'])->assertCreated()->json('data.id');
        }
        $this->getJson('/api/threads/search?q=rainfall')->assertOk()->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.id', $title)->assertJsonPath('data.1.id', $body)
            ->assertJsonPath('data.2.matching_comment_id', $id - 1);
        $this->deleteJson("/api/posts/$post/comments/$id", ['content_revision' => 1])->assertOk();
        $this->postJson('/api/mod/actions', ['target_type' => 'comment', 'target_id' => $id - 1, 'action' => 'remove'])->assertOk();
        $this->getJson('/api/threads/search?q=rainfall')->assertJsonPath('total', 2);
        for ($i = 0; $i < 11; $i++) {
            $this->original();
        }
        $first = $this->getJson('/api/threads/search?q=rainfall&sort=new')->assertJsonPath('total', 13)
            ->assertJsonCount(12, 'data')->assertJsonPath('last_page', 2)->json('data');
        $this->assertNotContains($title, array_column($first, 'id'));
        $this->getJson('/api/threads/search?q=rainfall&sort=new&page=2')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $title);
        foreach (['sort=invalid', 'period=yesterday', 'q='.urlencode(str_repeat('a ', 21)), 'page=0', 'tag=bad%2Ftag'] as $filter) {
            $this->getJson('/api/threads/search?'.$filter)->assertUnprocessable();
        }
    }

    public function test_tag_revisions_and_moderation_interoperate_without_resurrecting_deleted_posts(): void
    {
        $post = $this->original();
        $other = $this->original(['tags' => ['other']]);
        $this->postJson('/api/navigator-discussions', ['name' => 'Research', 'post_id' => $post])->assertCreated();
        $path = "/api/posts/$post";
        $this->patchJson($path, ['content_revision' => 1, 'tags' => ['weather', 'rust']])->assertJsonPath('data.content_revision', 1);
        $report = $this->postJson('/api/reports', [
            'reportable_type' => 'post', 'reportable_id' => $post, 'reason' => 'Check tags',
        ])->assertCreated()->json('data.id');
        $this->patchJson($path, ['content_revision' => 1, 'tags' => ['#SÉRIES']])->assertJsonPath('data.content_revision', 2);
        $this->patchJson($path, ['content_revision' => 1, 'body' => 'stale'])->assertConflict();
        $dismiss = "/api/mod/reports/$report/dismiss";
        $this->postJson($dismiss, ['content_revision' => 1, 'reason' => 'Stale decision'])->assertConflict();
        $this->getJson('/api/mod/queue')->assertJsonPath('data.0.reportable.tags', ['séries'])
            ->assertJsonPath('data.0.reportable.content_revision', 2);
        $this->postJson($dismiss, ['content_revision' => 2, 'reason' => 'Tags updated'])->assertOk();
        $action = ['target_id' => $post, 'target_type' => 'post', 'action' => 'remove'];
        $this->postJson('/api/mod/actions', $action + ['content_revision' => 1])->assertConflict();
        $this->getJson('/api/threads/search?tag=rust')->assertJsonPath('total', 0);
        $this->getJson('/api/threads/search?q='.urlencode('#séries'))->assertJsonPath('total', 1);
        $this->deleteJson($path, ['content_revision' => 2])->assertOk();
        $this->postJson('/api/mod/actions', $action)->assertConflict();
        $this->assertSame(1, $this->board->refresh()->post_count);
        $this->getJson($path)->assertJsonPath('data.tags', []);
        $this->getJson('/api/threads/search')->assertJsonPath('total', 1)->assertDontSee('séries');
        $this->postJson('/api/navigators/1/search')->assertJsonPath('data.discussions.0.title', null);
        $this->postJson('/api/mod/actions', ['target_id' => $other] + $action)->assertOk();
        $this->getJson('/api/threads/search')->assertJsonPath('total', 0)->assertJsonPath('popular_tags', []);
        $this->assertNull($this->board->refresh()->last_posted_at);
    }

    public function test_combined_research_reuses_discovery_and_v1_identity_and_rechecks_membership_on_rerun(): void
    {
        $id = $this->postJson('/api/navigator-sources', [
            'name' => 'Project', 'title' => 'Data', 'source_url' => 'https://example.test/a#read', 'note' => 'Rainfall plan',
        ])->assertCreated()->json('data.navigator_id');
        $post = $this->original();
        $this->board->update(['is_private' => true]);
        $filters = ['scope' => 'combined', 'q' => 'rainfall', 'domains' => ['example.test'], 'communities' => ['rust', 'general']];
        $this->postJson('/api/navigator-searches', $filters + ['label' => 'Morning', 'navigator_id' => $id])->assertCreated();
        $path = "/api/navigators/$id/search";
        $this->postJson($path, $filters + ['web_urls' => ['https://EXAMPLE.test:443/a', 'https://example.test/b']])
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.web_matches', [['id' => 1, 'page' => 1], null])
            ->assertJsonPath('data.forum.data.0.id', $post)->assertJsonPath('data.searches.0.domains', ['example.test'])
            ->assertJsonPath('data.searches.0.communities', ['rust', 'general']);
        $this->postJson($path, ['scope' => 'communities', 'communities' => ['general']])
            ->assertJsonPath('data.forum.total', 0)->assertJsonPath('data.sources', [])->assertDontSee('Rainfall plan');
        $this->board->memberships()->delete();
        $this->postJson($path, $filters)->assertJsonPath('data.forum.total', 0)->assertDontSee('instrument');
        foreach ([['domains' => ['*.test']], ['communities' => ['../rust']], ['scope' => 'notes'], ['q' => null]] as $invalid) {
            $this->postJson($path, $invalid + $filters)->assertUnprocessable();
        }
        $this->loginAs(User::factory()->create());
        $this->postJson($path, $filters)->assertNotFound();
    }

    public function test_combined_results_reference_a_saved_source_on_another_page_only_when_it_matches_the_library_filters(): void
    {
        $source = 'https://example.test/a';
        $saved = $this->postJson('/api/navigator-sources', [
            'name' => 'Project', 'source_url' => $source.'#read', 'title' => 'Rainfall instrument',
        ])->assertCreated()->json('data');
        $id = $saved['navigator_id'];
        for ($index = 1; $index <= 12; $index++) {
            $this->postJson('/api/navigator-sources', [
                'navigator_id' => $id, 'source_url' => $source.$index, 'title' => 'Rainfall', 'collection' => 'Other',
            ])->assertCreated();
        }
        $this->postJson('/api/threads', ['source_url' => $source.'#notes'] + self::POST)->assertCreated();
        $filters = ['scope' => 'combined', 'q' => 'rainfall', 'web_urls' => [$source]];
        $path = "/api/navigators/$id/search";
        $match = ['id' => $saved['id'], 'page' => 2];
        $this->postJson($path, $filters)->assertJsonPath('data.web_matches.0', $match)
            ->assertJsonPath('data.forum.data.0.saved_source', $match)->assertDontSee('Rainfall instrument');
        $this->postJson($path, $filters + ['page' => 2])->assertJsonPath('data.sources.0.id', $saved['id']);
        $this->postJson($path, $filters + ['collection' => 'Other'])->assertJsonPath('data.web_matches', [null])
            ->assertJsonPath('data.forum.data.0.saved_source', null);
    }
}
