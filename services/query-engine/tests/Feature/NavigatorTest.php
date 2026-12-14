<?php

namespace Tests\Feature;

use App\Services\ForumApi;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NavigatorTest extends TestCase
{
    private const LIBRARY = [
        ['id' => 8, 'name' => 'ARM Computing', 'sources_count' => 1],
        ['id' => 9, 'name' => 'Work', 'sources_count' => 1],
    ];

    private const SOURCE = [
        'title' => 'Example <script>unsafe()</script>',
        'source_url' => 'https://example.test/test?a=1&b=2#section',
        'collection' => 'Benchmarks',
        'note' => 'Compare <img src=x onerror=alert(1)> at the wall',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.forum.base_url' => 'http://forum.test']);
        Http::preventStrayRequests();
    }

    private function signIn(array $responses = []): void
    {
        $user = ['id' => 5, 'username' => 'reader'];
        $this->withSession(['forum' => ['token' => Crypt::encryptString('server-secret'), 'user' => $user]]);
        Http::fake($responses + [
            'forum.test/api/auth/me' => Http::response(['data' => $user]),
            'forum.test/api/navigators' => Http::response(['data' => self::LIBRARY]),
        ]);
    }

    public function test_private_reads_require_login_and_forms_cannot_cross_accounts_or_bypass_csrf(): void
    {
        $this->get('/navigators/8')->assertRedirect('/sign-in?return_to=%2Fnavigators%2F8');
        $this->assertSame('/navigators/8', ForumApi::returnTo('/navigators/8'));
        $this->assertSame('/', ForumApi::returnTo('/navigators/8?q=secret'));
        $this->signIn();
        $this->post('/navigators/sources', ['user_id' => 3, 'destination' => '8'] + self::SOURCE)
            ->assertConflict()->assertDontSee('at the wall')->assertSessionMissing('_old_input');
        $this->post('/navigators/8', ['user_id' => 5, 'q' => 'private phrase', 'scope' => 'web'])
            ->assertUnprocessable()->assertSessionMissing('_old_input')->assertDontSee('private phrase');
        $this->app['env'] = 'local';
        $this->post('/navigators', ['user_id' => 5, 'name' => 'Private'])->assertStatus(419);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_scoped_search_uses_a_private_post_and_escapes_notes_and_metadata(): void
    {
        $item = ['id' => 7, 'navigator_id' => 8, 'revision' => 1, 'created_at' => '2026-12-13T13:00:00Z'] + self::SOURCE;
        $page = ['navigator_id' => 8, 'sources' => [$item], 'total' => 1, 'page' => 1, 'last_page' => 1];
        $this->signIn(['forum.test/api/navigators/8/search' => Http::response(['data' => $page])]);
        $this->post('/navigators/8', ['user_id' => 5, 'scope' => 'notes', 'q' => 'private phrase'])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('ARM Computing')->assertSee('Work')->assertSee(self::SOURCE['note'])->assertSee(self::SOURCE['title'])
            ->assertDontSee('<script>unsafe()', false)->assertDontSee('<img src=x', false)->assertDontSee('server-secret')
            ->assertDontSee('q=private')->assertSessionMissing('_old_input');
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/navigators/8/search'
            && $request->method() === 'POST' && $request->hasHeader('Authorization', 'Bearer server-secret')
            && $request['q'] === 'private phrase' && $request['scope'] === 'notes' && ! isset($request['user_id']));
        $this->get('/navigators/12')->assertNotFound()->assertDontSee('ARM Computing');
    }

    public function test_stale_note_edits_can_be_copied_without_persisting_the_draft_in_the_session(): void
    {
        $this->signIn(['forum.test/api/navigators/8/sources/7' => Http::response([], 409)]);
        $this->put('/navigators/8/sources/7', ['user_id' => 5, 'revision' => 1] + self::SOURCE)
            ->assertConflict()->assertSee('Copy your note')->assertSee(self::SOURCE['note'])
            ->assertDontSee('<img src=x', false)->assertSessionMissing('_old_input')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_save_sends_only_private_source_fields_and_preserves_the_web_return_context(): void
    {
        $result = ['id' => 7, 'navigator_id' => 8, 'created' => true];
        $this->signIn(['forum.test/api/navigator-sources' => Http::sequence()
            ->push(['data' => $result], 201)
            ->push(['data' => ['created' => false] + $result])
            ->push(['data' => ['navigator_id' => 9] + $result], 201),
        ]);
        $data = ['user_id' => 5, 'destination' => '8', 'name' => 'ignored', 'from' => '/search?q=arm&page=2'] + self::SOURCE;
        $this->post('/navigators/prepare', ['from' => '//elsewhere.test'] + $data)
            ->assertOk()->assertSee('Choose a Navigator')->assertDontSee('elsewhere.test')->assertDontSee('at the wall');
        $this->post('/navigators/sources', $data)->assertRedirect('/navigators/8')
            ->assertSessionHas('navigator_return', '/search?q=arm&page=2')->assertSessionMissing('_old_input');
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/navigator-sources'
            && $request->hasHeader('Authorization', 'Bearer server-secret') && $request->data() == self::SOURCE + ['navigator_id' => 8]);
        $this->post('/navigators/sources', $data)->assertOk()->assertSee('Already saved')->assertSee(self::SOURCE['note']);
        $this->post('/navigators/sources', $data)->assertStatus(503)->assertDontSee('Source saved privately.');
    }

    public function test_bad_source_links_and_mismatched_search_results_are_never_rendered_as_private_research(): void
    {
        $this->signIn(['forum.test/api/navigators/8/search' => Http::response(['data' => [
            'navigator_id' => 8, 'sources' => [['navigator_id' => 9, 'note' => 'wrong workspace']],
            'total' => 1, 'page' => 1, 'last_page' => 1,
        ]])]);
        foreach (['javascript:alert(1)', 'https://other:secret@example.test/path'] as $url) {
            $this->post('/navigators/prepare', ['user_id' => 5, 'title' => 'Test', 'source_url' => $url])
                ->assertUnprocessable()->assertDontSee($url);
        }
        $this->get('/navigators/8')->assertStatus(503)->assertDontSee('wrong workspace');
    }

    public function test_only_web_searches_are_links_and_private_filters_and_annotations_are_escaped(): void
    {
        $annotation = ['id' => 7, 'navigator_source_id' => 34, 'passage' => '<script>passage()</script>',
            'commentary' => 'My </textarea> interpretation', 'question' => 'Power?', 'resolved' => false, 'accessed_on' => '2026-12-12'];
        $source = ['id' => 34, 'navigator_id' => 8, 'revision' => 3, 'review_status' => 'relevant',
            'annotations' => [$annotation], 'created_at' => '2026-12-13T12:00:00Z'] + self::SOURCE;
        $page = ['navigator_id' => 8, 'sources' => [$source], 'total' => 1, 'page' => 1, 'last_page' => 1,
            'searches' => [
                ['id' => 2, 'navigator_id' => 8, 'label' => 'Private search', 'q' => 'private-secret', 'scope' => 'notes',
                    'collection' => 'Benchmarks', 'review_status' => 'relevant'],
                ['id' => 3, 'navigator_id' => 8, 'label' => 'Search images', 'scope' => 'images', 'q' => 'Arm & Linux'],
                ['id' => 4, 'navigator_id' => 8, 'label' => 'Search web', 'scope' => 'web', 'q' => 'boards'],
            ],
            'discussions' => [['id' => 4, 'navigator_id' => 8, 'post_id' => null, 'title' => null]],
        ];
        $this->signIn(['forum.test/api/navigators/8/search' => Http::response(['data' => $page])]);
        $response = $this->get('/navigators/8')->assertOk()->assertSee('Private search')->assertSee('Discussion unavailable')
            ->assertSee($annotation['passage'])->assertSee($annotation['commentary'])->assertDontSee('<script>passage()', false)
            ->assertSee('name="q" value="private-secret"', false)->assertSee('name="review_status" value="relevant"', false)
            ->assertSee('/images?q=Arm%20%26%20Linux', false)->assertSee('/search?q=boards', false);
        $this->assertDoesNotMatchRegularExpression('/(?:href|action)="[^"]*private-secret/', $response->getContent());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'private-secret'));
    }

    public function test_out_of_scope_bookmarks_or_external_searches_with_private_filters_are_not_displayed(): void
    {
        $page = ['navigator_id' => 8, 'sources' => [], 'total' => 0, 'page' => 1, 'last_page' => 1];
        $search = ['id' => 13, 'label' => 'Private', 'scope' => 'notes', 'q' => 'out-of-scope'];
        $this->signIn(['forum.test/api/navigators/8/search' => Http::sequence()
            ->push(['data' => $page + ['searches' => [['navigator_id' => 9] + $search]]])
            ->push(['data' => $page + ['searches' => [['navigator_id' => 8, 'scope' => 'web', 'collection' => 'Research'] + $search]]])
            ->push(['data' => $page + ['discussions' => [['id' => 1, 'navigator_id' => 9, 'post_id' => 55, 'title' => 'out-of-scope']]]]),
        ]);
        for ($i = 0; $i < 3; $i++) {
            $this->get('/navigators/8')->assertStatus(503)->assertDontSee('out-of-scope');
        }
    }

    public function test_a_duplicate_search_name_can_be_corrected_without_losing_its_filters_or_flashing_them(): void
    {
        $this->signIn(['forum.test/api/navigator-searches' => Http::response(['errors' => ['label' => ['Duplicate']]], 422)]);
        $this->post('/navigators/searches', [
            'destination' => '8', 'user_id' => 5, 'label' => 'Review', 'scope' => 'questions',
            'q' => 'sensitive term', 'collection' => 'Benchmarks', 'review_status' => 'needs_verification',
        ])->assertUnprocessable()->assertSee('Choose a different search name')->assertSee('Open questions')
            ->assertSee('value="sensitive term"', false)->assertSee('Collection: Benchmarks')->assertSee('Status: Needs verification')
            ->assertSee('value="8" selected', false)->assertSessionMissing('_old_input')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_saving_searches_and_discussions_forwards_only_the_intended_context(): void
    {
        $saved = ['id' => 13, 'navigator_id' => 8];
        $this->signIn([
            'forum.test/api/navigator-searches' => Http::response(['data' => $saved], 201),
            'forum.test/api/navigator-discussions' => Http::response(['data' => $saved + ['post_id' => 77, 'created' => true]], 201),
        ]);
        $values = ['user_id' => 5, 'destination' => '8', 'note' => 'private', 'name' => 'ignored', 'page' => 4];
        $search = ['label' => 'Read later', 'scope' => 'questions', 'q' => 'Private phrase',
            'collection' => 'Benchmarks', 'review_status' => 'conflicting'];
        $this->post('/navigators/searches', $values + $search)->assertRedirect('/navigators/8')
            ->assertSessionHas('navigator_panel', 'searches')->assertSessionMissing('_old_input');
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/navigator-searches'
            && $request->method() === 'POST' && $request->data() == $search + ['navigator_id' => 8]);
        $this->post('/navigators/discussions', $values + $search + ['post_id' => 77])->assertRedirect('/navigators/8');
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/navigator-discussions'
            && $request->data() == ['navigator_id' => 8, 'post_id' => 77]);
        foreach (['javascript', 'images', 'web', 'exact'] as $scope) {
            $this->post('/navigators/searches', ['scope' => $scope] + $values + $search)
                ->assertUnprocessable()->assertDontSee('Private phrase')->assertSessionMissing('_old_input');
        }
        $this->post('/navigators/searches', ['user_id' => 99] + $values + $search)->assertConflict();
        $this->assertCount(2, Http::recorded(fn ($request) => $request->method() !== 'GET'));
    }

    public function test_annotation_conflicts_return_private_drafts_only_to_the_current_account(): void
    {
        $url = '/navigators/8/sources/34/annotations';
        $this->signIn(["forum.test/api$url" => Http::sequence()
            ->push([], 409)
            ->push(['data' => ['id' => 2, 'source_id' => 34, 'navigator_id' => 8, 'revision' => 5, 'deleted' => false]], 201),
        ]);
        $fields = ['revision' => 4, 'passage' => '<script>unsafe()</script>', 'commentary' => 'Private interpretation',
            'question' => 'Meter accuracy?', 'accessed_on' => '2026-12-01'];
        $this->post($url, ['user_id' => 4] + $fields)->assertConflict()->assertDontSee('Private interpretation');
        $this->post($url, ['user_id' => 5] + $fields)->assertConflict()->assertSee($fields['passage'])
            ->assertSee($fields['commentary'])->assertSee($fields['question'])->assertDontSee('<script>unsafe()', false)
            ->assertSessionMissing('_old_input')->assertHeader('Cache-Control', 'no-store, private');
        $this->post($url, ['user_id' => 5, 'post_id' => 22] + $fields)->assertRedirect('/navigators/8#saved-34');
        Http::assertSent(fn ($request) => $request->url() === "http://forum.test/api$url" && $request->data() == $fields);
        $this->post($url, ['user_id' => 5, 'revision' => 5, 'accessed_on' => '2026-12-01'])
            ->assertUnprocessable()->assertSee('Add a passage')->assertSessionMissing('_old_input');
    }
}
