<?php

namespace Tests\Feature;

use App\Services\ForumApi;
use App\Services\IndexedPages;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublishingDiscoveryTest extends TestCase
{
    private const POST = [
        'id' => 71, 'title' => 'Rain gauge <script>alert(1)</script>', 'body' => 'Compare <em>calibration</em>.',
        'tags' => ['weather', 'hardware'], 'content_type' => 'text', 'comment_count' => 2, 'score' => 5,
        'community' => ['name' => 'Workshop', 'slug' => 'workshop', 'is_private' => false],
        'published_at' => '2026-12-13T12:00:00Z', 'matching_comment_id' => 12,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.forum.base_url' => 'http://forum.test']);
        Http::preventStrayRequests();
    }

    private function reader(array $responses = []): void
    {
        $user = ['id' => 7, 'username' => 'reader'];
        $this->withSession(['forum' => ['token' => Crypt::encryptString('test-token'), 'user' => $user]]);
        Http::fake($responses + [
            'forum.test/api/auth/me' => Http::response(['data' => $user]),
            'forum.test/api/navigators' => Http::response(['data' => [['id' => 9, 'name' => 'Field notes', 'sources_count' => 0]]]),
        ]);
    }

    private function results(?int $reader = null): array
    {
        return [
            'viewer_id' => $reader, 'current_page' => 1, 'last_page' => 1, 'total' => 1, 'data' => [self::POST],
            'popular_tags' => [['tag' => 'weather', 'total' => 1]], 'following' => [], 'communities' => [], 'spheres' => [],
        ];
    }

    public function test_both_composers_bind_the_board_actor_and_format_and_recover_invalid_drafts_privately(): void
    {
        $this->reader([
            'forum.test/api/posts' => Http::response(['data' => ['id' => 2]], 201),
            'forum.test/api/threads' => Http::response(['data' => ['id' => 3]], 201),
        ]);
        $post = ['user_id' => '7', 'title' => 'Readings', 'body' => 'Our draft', 'community_slug' => 'different',
            'tags' => '#WEATHER, pi-5', 'content_type' => 'link'];
        $url = ['source_url' => 'https://example.test/guide#hardware'];
        $this->post('/communities/workshop/posts', ['user_id' => '8'] + $post)->assertConflict()->assertDontSee('Our draft');
        foreach ([$url, ['tags' => 'not/a/tag'], ['tags' => str_repeat('tag ', 9)]] as $invalid) {
            $this->post('/communities/workshop/posts', $invalid + $post)
                ->assertUnprocessable()->assertSee('Our draft')->assertSessionMissing('_old_input');
        }
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->post('/communities/workshop/posts', $post)->assertRedirect('/threads/2');
        $this->post('/communities/workshop/discussions', $post + $url)->assertRedirect('/threads/3');
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/posts'
            && $request['community_slug'] === 'workshop' && $request['content_type'] === 'text'
            && ! isset($request['source_url']) && $request['tags'] === ['weather', 'pi-5']);
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/threads'
            && $request['community_slug'] === 'workshop' && ! isset($request['content_type'])
            && $request['source_url'] === $url['source_url'] && $request['tags'] === ['weather', 'pi-5']);
    }

    public function test_search_result_discussions_support_custom_communities_and_reject_stale_actors(): void
    {
        $this->reader(['forum.test/api/threads' => Http::response(['data' => ['id' => 5]], 201)]);
        $fields = ['title' => 'Readings', 'source_url' => 'https://example.test/read#detail',
            'tags' => '#Pi', 'community_slug' => 'custom', 'board' => 'weather-stations'];
        $this->postJson('/community/threads', ['user_id' => 8] + $fields)->assertConflict()->assertSessionMissing('forum_thread_draft');
        $this->postJson('/community/threads', ['user_id' => 7, 'board' => '../text'] + $fields)->assertUnprocessable();
        $this->postJson('/community/threads', ['user_id' => 7] + $fields)->assertCreated();
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/threads'
            && $request['community_slug'] === 'weather-stations' && $request['tags'] === ['pi']
            && ! isset($request['board']) && ! isset($request['user_id']));
    }

    public function test_hashtag_routes_preserve_filters_pagination_and_safe_return_navigation(): void
    {
        $this->get('/explore?q=%23WEATHER')->assertRedirect('/tags/weather');
        $this->get('/forum?q=%23Weather&sort=hot')->assertRedirect('/tags/weather?sort=hot');
        $this->get('/forum?following=1')->assertRedirect('/sign-in?return_to=%2Fforum%3Ffollowing%3D1');
        $this->assertSame('/', ForumApi::returnTo('/tags/%2F%2Foutside.test'));
        $this->assertSame('/', ForumApi::returnTo('/forum?sort=invalid'));
        $this->assertSame('/tags/weather?sort=new', ForumApi::returnTo('/tags/weather?sort=new&from=https://outside.test'));
        $this->get('/forum?community[]=workshop')->assertUnprocessable();
        Http::fake(['forum.test/api/threads/search*' => Http::response(['total' => 13, 'last_page' => 2] + $this->results())]);
        $this->get('/tags/weather?community=workshop&sort=new')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Sign in to follow')->assertSee('Workshop')->assertSee('Read matching reply')
            ->assertSee('/threads/71?from=%2Ftags%2Fweather%3Fcommunity%3Dworkshop%26sort%3Dnew#comment-12', false)
            ->assertSee('?community=workshop&amp;sort=new&amp;page=2#posts', false)
            ->assertDontSee('<script>alert(1)', false)->assertDontSee('<em>calibration', false);
        Http::assertSent(fn ($request) => $request['tag'] === 'weather' && $request['community'] === 'workshop'
            && $request['sort'] === 'new' && ! $request->hasHeader('Authorization'));
    }

    public function test_discovery_fails_closed_for_wrong_viewer_hidden_content_and_mismatched_board(): void
    {
        $sequence = Http::sequence()->push(['viewer_id' => 8] + $this->results())
            ->push(['following' => ['secret']] + $this->results());
        foreach ([['is_removed' => true], ['author_deleted_at' => 'now'], ['tags' => ['bad/tag']],
            ['community' => ['is_private' => true] + self::POST['community']], ['community' => ['slug' => 'elsewhere'] + self::POST['community']]] as $change) {
            $sequence->push(['data' => [$change + self::POST]] + $this->results());
        }
        Http::fake(['forum.test/api/threads/search*' => $sequence]);
        for ($i = 0; $i < 7; $i++) {
            $this->get('/forum?community=workshop')->assertStatus(503)->assertDontSee('Rain gauge')->assertDontSee('secret');
        }
    }

    public function test_only_the_current_reader_can_change_private_tag_follows(): void
    {
        $this->reader(['forum.test/api/tag-follows' => Http::sequence()
            ->push(['data' => ['tag' => 'weather', 'following' => true]])
            ->push(['data' => ['tag' => 'weather', 'following' => false]])]);
        $this->put('/tags/weather', ['user_id' => '6'])->assertConflict();
        $this->put('/tags/weather?sort=no', ['user_id' => '7'])->assertUnprocessable();
        $this->put('/tags/Weather?sort=top', ['user_id' => '7'])->assertRedirect('/tags/weather?sort=top');
        $this->delete('/tags/weather', ['user_id' => '7'])->assertRedirect('/tags/weather');
        foreach (['PUT', 'DELETE'] as $method) {
            Http::assertSent(fn ($request) => $request->method() === $method && $request->data() === ['tag' => 'weather']
                && $request->hasHeader('Authorization', 'Bearer test-token'));
        }
    }

    public function test_combined_search_uses_private_post_and_persists_only_the_selected_scopes(): void
    {
        $fields = ['user_id' => '7', 'scope' => 'combined', 'q' => 'private phrase', 'domains' => 'Example.test, other.test', 'communities' => 'workshop'];
        $this->reader([
            'forum.test/api/navigators/9/search' => Http::response(['data' => [
                'navigator_id' => 9, 'sources' => [], 'total' => 0, 'page' => 1, 'last_page' => 1,
                'forum' => $this->results(7), 'web_matches' => [null],
            ]]),
            'forum.test/api/navigator-searches' => Http::response(['data' => ['id' => 1, 'navigator_id' => 9]], 201),
        ]);
        $this->mock(IndexedPages::class)->shouldReceive('search')->once()
            ->with('private phrase', 1, 12, ['example.test', 'other.test'])
            ->andReturn([[['_id' => 'https://example.test/a', 'title' => 'A web page', 'summary_text' => '', 'description' => '']], 13]);
        $this->post('/navigators/9', $fields)->assertOk()->assertSee('Page 1 of 2')
            ->assertSee('A web page')->assertSee('Rain gauge')->assertDontSee('q=private')
            ->assertDontSee('from=%2Fnavigators')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->post('/navigators/searches', $fields + ['destination' => '9', 'label' => 'Field work'])
            ->assertRedirect('/navigators/9')->assertSessionMissing('_old_input');
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/navigators/9/search'
            && $request->method() === 'POST' && $request['web_urls'] === ['https://example.test/a']
            && $request['communities'] === ['workshop'] && $request['q'] === 'private phrase');
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/navigator-searches'
            && $request['domains'] === ['example.test', 'other.test'] && $request['communities'] === ['workshop']
            && ! isset($request['web_urls']));
    }

    public function test_invalid_private_restrictions_never_silently_widen_the_search(): void
    {
        $this->reader();
        $this->mock(IndexedPages::class)->shouldNotReceive('search');
        foreach (['https://example.test', '*.example.test', 'a.test,A.test', ', ,', 'example.test:443', 'a@test.org'] as $domains) {
            $this->post('/navigators/9', ['user_id' => 7, 'scope' => 'indexed', 'q' => 'private phrase', 'domains' => $domains])
                ->assertUnprocessable()->assertSessionMissing('_old_input')->assertDontSee('private phrase');
        }
        $this->post('/navigators/9', ['user_id' => 7, 'scope' => 'communities', 'communities' => 'workshop,../private'])
            ->assertUnprocessable();
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_off_page_matches_use_private_navigation_and_reject_broken_references(): void
    {
        $fields = ['user_id' => '7', 'scope' => 'combined', 'q' => 'private phrase', 'domains' => 'example.test'];
        $match = ['page' => 1, 'id' => 12];
        $post = ['saved_source' => $match, 'content_type' => 'link', 'source_url' => 'https://example.test/a'] + self::POST;
        $data = [
            'navigator_id' => 9, 'sources' => [], 'total' => 1, 'page' => 2, 'last_page' => 1,
            'forum' => ['current_page' => 2, 'last_page' => 2, 'total' => 13, 'data' => [$post]] + $this->results(7),
            'web_matches' => [$match],
        ];
        $this->reader(['forum.test/api/navigators/9/search' => Http::sequence()
            ->push(['data' => $data])
            ->push(['data' => ['web_matches' => [['page' => 3, 'id' => 12]]] + $data])]);
        $this->mock(IndexedPages::class)->shouldReceive('search')->twice()
            ->andReturn([[['_id' => 'https://example.test/a', 'title' => 'Test source']], 13]);
        $this->post('/navigators/9', $fields + ['page' => 2])->assertOk()->assertSee('View saved source and notes')
            ->assertSee('Already in your research: Test source')->assertSee('/navigators/9#saved-12', false)
            ->assertDontSee('q=private')->assertDontSee('data-discuss-url', false);
        $this->post('/navigators/9', $fields + ['page' => 2])->assertStatus(503)->assertDontSee('private phrase');
    }
}
