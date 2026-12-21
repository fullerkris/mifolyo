<?php

namespace Tests\Feature;

use App\Services\ForumApi;
use App\Support\BoardTheme;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CommunityPageTest extends TestCase
{
    private const REPORT = [
        'user_id' => '4', 'reportable_type' => 'comment', 'reportable_id' => 7, 'thread_id' => 5,
        'reason' => 'Spam', 'details' => 'Private context <script>example</script>',
    ];

    private const REVIEW = ['user_id' => '4', 'target_type' => 'post', 'target_id' => 8, 'action' => 'lock', 'reason' => 'Moderator context'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.forum.base_url' => 'http://forum.test']);
        Http::preventStrayRequests();
    }

    private function signedIn(array $responses = []): void
    {
        $user = ['id' => 4, 'username' => 'reader'];
        $this->withSession(['forum' => ['token' => Crypt::encryptString('reader-token'), 'user' => $user]]);
        Http::fake($responses + ['forum.test/api/auth/me' => Http::response(['data' => $user])]);
    }

    public function test_writes_require_a_current_account_csrf_and_a_consistent_target(): void
    {
        $this->get('/moderation')->assertRedirect('/sign-in?return_to=%2Fmoderation');
        $this->signedIn();
        $this->post('/reports', ['user_id' => '1'] + self::REPORT)->assertConflict()->assertDontSee('Private context');
        $this->post('/reports', ['reportable_type' => 'post'] + self::REPORT)->assertUnprocessable()->assertSessionMissing('_old_input');
        $this->post('/moderation/1', ['target_type' => 'placement'] + self::REVIEW)->assertUnprocessable();
        $this->post('/communities/general/manage', ['user_id' => '4', 'section' => 'profile',
            'resources' => [['label' => 'Bad URL', 'url' => 'javascript:alert(1)']]])->assertUnprocessable();
        $this->app['env'] = 'local';
        $this->post('/moderation/1', self::REVIEW)->assertStatus(419)->assertDontSee('Moderator context');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_comment_report_keeps_search_context_and_sensitive_fields_out_of_the_url(): void
    {
        $this->signedIn(['forum.test/api/reports' => Http::response(['data' => ['status' => 'open', 'reportable_id' => 7]], 201)]);
        $this->post('/reports', self::REPORT + ['from' => '/search?q=example', 'reporter_user_id' => 54])
            ->assertRedirect('/threads/5?from=%2Fsearch%3Fq%3Dexample#comment-7');
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/reports'
            && $request->hasHeader('Authorization', 'Bearer reader-token') && $request['thread_id'] === 5
            && $request['details'] === self::REPORT['details'] && ! isset($request['user_id']) && ! isset($request['reporter_user_id']));
    }

    public function test_throttle_and_uncertain_results_preserve_an_escaped_draft_only_in_the_current_response(): void
    {
        $this->signedIn(['forum.test/api/reports' => Http::sequence()
            ->push(['message' => 'internal diagnostic'], 429, ['Retry-After' => '12'])
            ->push(['data' => ['status' => 'open', 'reportable_id' => 79]], 201)
            ->push([], 403)]);
        $this->post('/reports', self::REPORT)->assertStatus(429)->assertHeader('Retry-After', '12')
            ->assertSee(self::REPORT['details'])->assertDontSee('internal diagnostic')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('/threads/5#comment-7')->assertSessionMissing('_old_input');
        $this->post('/reports', self::REPORT)->assertStatus(503)->assertSee('Copy your draft')->assertDontSee('<script>example', false);
        $this->post('/reports', self::REPORT)->assertForbidden()->assertDontSee('Private context');
    }

    public function test_review_handles_lost_access_concurrent_decisions_and_wrong_action_responses(): void
    {
        $this->signedIn([
            'forum.test/api/mod/queue*' => Http::response(['data' => [['reason' => 'Forbidden report']]], 403),
            'forum.test/api/mod/actions' => Http::sequence()->push([], 409)
                ->push(['data' => ['report_status' => 'resolved', 'target' => ['id' => 9, 'type' => 'post', 'is_locked' => true]]]),
            'forum.test/api/mod/reports/3/dismiss' => Http::response(['data' => ['report_status' => 'dismissed']]),
        ]);
        $this->get('/moderation')->assertForbidden()->assertDontSee('Forbidden report');
        $this->post('/moderation/2', self::REVIEW)->assertConflict()->assertSee('Check the queue');
        $this->post('/moderation/2', self::REVIEW)->assertStatus(503)->assertSee('Moderator context');
        $this->post('/moderation/3', ['action' => 'dismiss'] + self::REVIEW)->assertRedirect('/moderation');
        Http::assertSent(fn ($request) => $request->url() === 'http://forum.test/api/mod/actions' && $request['report_id'] === 2);
    }

    public function test_public_directory_does_not_offer_owner_actions_and_cannot_be_an_external_redirect(): void
    {
        Http::fake(['forum.test/api/communities*' => Http::response([
            'current_page' => 1, 'last_page' => 2, 'sphere' => ['slug' => 'education', 'name' => 'Education'],
            'spheres' => [['slug' => 'education', 'name' => 'Education']],
            'data' => [['id' => 3, 'name' => 'Group <one>', 'slug' => 'group-one', 'placements' => [],
                'member_count' => 5, 'is_private' => false, 'viewer_role' => null]],
        ])]);
        $this->get('/spheres/education')->assertOk()->assertSee('Group <one>')->assertSee('/communities/group-one')
            ->assertSee('?page=2')->assertDontSee('Manage community')->assertDontSee('Send report');
        $this->assertSame('/communities/group-one?sort=top&page=2', ForumApi::returnTo('/communities/group-one?sort=top&page=2'));
        $this->assertSame('/', ForumApi::returnTo('/communities/../sign-out'));
        $this->assertSame('/', ForumApi::returnTo('/moderation?details=anything'));
    }

    public function test_inconsistent_private_board_and_invitation_responses_never_render(): void
    {
        $board = ['id' => 7, 'name' => 'Confidential club', 'slug' => 'club', 'member_count' => 2,
            'placements' => [], 'is_private' => true, 'viewer_role' => 'member'];
        $page = ['current_page' => 1, 'last_page' => 1, 'spheres' => []];
        Http::fake(['forum.test/api/communities*' => Http::sequence()
            ->push($page + ['data' => [$board]])
            ->push($page + ['data' => [], 'invitations' => [['name' => $board['name'], 'slug' => 'club']]])
            ->push(['data' => ['viewer_role' => null, 'moderators' => [], 'related' => [], 'sub_spheres' => [],
                'sub_sphere_posts' => [], 'available_spheres' => []] + $board])]);

        $this->get('/communities')->assertServiceUnavailable()->assertDontSee('Confidential club');
        $this->get('/communities')->assertServiceUnavailable()->assertDontSee('Confidential club');
        $this->signedIn();
        $this->get('/communities/club')->assertServiceUnavailable()->assertDontSee('Confidential club');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/feeds/'));
    }

    public function test_theme_renders_only_compiled_markup_and_falls_back_without_losing_core_controls(): void
    {
        $board = ['id' => 7, 'name' => 'Garden <club>', 'slug' => 'club', 'member_count' => 2,
            'placements' => [], 'is_private' => false, 'viewer_role' => null, 'description' => null,
            'moderators' => [], 'related' => [], 'sub_spheres' => [], 'sub_sphere_posts' => [],
            'available_spheres' => [], 'rules' => null, 'welcome' => null, 'resources' => []];
        $theme = ['mark' => 'GC', 'layout' => [[], ['feature'], ['about', 'resources', 'spheres']],
            'panel' => [['tag' => 'h2', 'styles' => ['color' => '#124432']], ['text' => 'Join {{name}} <img>'], ['end' => 'h2']],
        ] + BoardTheme::DEFAULT;
        $responses = Http::sequence();
        foreach ([$theme, $theme,
            ['panel' => [['tag' => 'script', 'styles' => []], ['end' => 'script']]] + $theme,
            ['panel' => [['tag' => 'div', 'styles' => ['color' => '#ffffff;position:fixed']], ['end' => 'div']]] + $theme,
            ['panel' => [['tag' => 'p', 'styles' => []], ['tag' => 'section', 'styles' => []], ['end' => 'section'], ['end' => 'p']]] + $theme,
            ['layout' => [['about'], ['feature'], ['resources']]] + $theme,
        ] as $design) {
            $responses->push(['data' => ['theme' => $design] + $board]);
        }
        Http::fake(['forum.test/api/communities/club' => $responses,
            'forum.test/api/feeds/community/club*' => Http::response(['data' => [], 'current_page' => 1, 'last_page' => 1])]);
        $this->get('/communities/club')->assertOk()->assertSee('Join Garden <club> <img>')
            ->assertSee('<h2 style="color:#124432">', false)->assertDontSee('Join Garden <club>', false);
        foreach (['?plain=1', '', '', '', ''] as $suffix) {
            $this->get('/communities/club'.$suffix)->assertOk()->assertDontSee('mf-theme-panel')->assertDontSee('position:fixed')
                ->assertSee('Search this community')->assertSee('Sign in to join')->assertSee('id="sub-spheres"', false);
        }
    }

    public function test_the_editor_rejects_future_or_unordered_publication_history(): void
    {
        $draft = ['viewer_id' => 4, 'board' => ['name' => 'Club', 'slug' => 'club'], 'revision' => 4,
            'draft' => ['html' => 'Private design'] + BoardTheme::DEFAULT, 'preview' => BoardTheme::DEFAULT];
        $responses = Http::sequence();
        foreach ([[5], [2, 4], [4, 4]] as $versions) {
            $history = array_map(fn ($revision) => ['revision' => $revision, 'created_at' => '2026-12-14 12:00:00'], $versions);
            $responses->push(['data' => $draft + ['history' => $history]]);
        }
        $this->signedIn(['forum.test/api/communities/club/appearance' => $responses]);
        for ($request = 0; $request < 3; $request++) {
            $this->get('/communities/club/appearance')->assertServiceUnavailable()->assertDontSee('Private design');
        }
    }

    public function test_editor_checks_viewer_and_rejects_stale_or_cross_account_publications(): void
    {
        $path = '/communities/club/appearance';
        $this->get($path)->assertRedirect('/sign-in?return_to=%2Fcommunities%2Fclub%2Fappearance');
        $this->signedIn(['forum.test/api/communities/club/appearance' => Http::sequence()
            ->push(['data' => ['viewer_id' => 6, 'draft' => ['html' => 'Private panel']]])
            ->push([], 409)]);
        $this->get($path)->assertServiceUnavailable()->assertDontSee('Private panel');
        $this->put($path, ['user_id' => '8', 'action' => 'publish', 'revision' => 1])->assertConflict();
        $this->put($path, ['user_id' => '4', 'action' => 'publish', 'revision' => 1, 'html' => 'Do not forward'])
            ->assertConflict()->assertSee('Review the latest draft')->assertDontSee('Do not forward')->assertSessionMissing('_old_input');
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r['revision'] === 1 && ! isset($r['html']));
    }
}
