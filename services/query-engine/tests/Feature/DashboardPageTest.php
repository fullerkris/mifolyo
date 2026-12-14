<?php

namespace Tests\Feature;

use App\Services\ForumApi;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DashboardPageTest extends TestCase
{
    private function reader(array $responses = []): void
    {
        config(['services.forum.base_url' => 'http://forum.test']);
        Http::preventStrayRequests();
        $user = ['id' => 5, 'username' => 'reader'];
        $this->withSession(['forum' => ['token' => Crypt::encryptString('secret-token'), 'user' => $user]]);
        Http::fake($responses + [
            'forum.test/api/auth/me' => Http::response(['data' => $user]),
            'forum.test/api/navigators' => Http::response(['data' => [['id' => 8, 'name' => 'Weather', 'sources_count' => 0]]]),
        ]);
    }

    public function test_private_destinations_require_current_account_and_never_accept_sensitive_return_queries(): void
    {
        foreach (['/inbox', '/navigators/8/dashboard', '/navigators/8/customize', '/navigators/8/calendar', '/navigators/8/watches'] as $path) {
            $this->get($path)->assertRedirect('/sign-in?return_to='.urlencode($path));
            $this->assertSame($path, ForumApi::returnTo($path));
            $this->assertSame('/', ForumApi::returnTo($path.'?source_url=secret'));
        }
        $this->reader();
        $this->put('/navigators/8/watches', ['user_id' => 6, 'source_url' => 'https://example.test/private'])
            ->assertConflict()->assertDontSee('example.test')->assertSessionMissing('_old_input');
        $this->post('/navigators/calendar', ['user_id' => 6, 'navigator_id' => 8, 'community_id' => 11])->assertConflict();
        $this->put('/inbox/1', ['user_id' => 6, 'read' => true])->assertConflict();
        $this->put('/navigators/8/watches', ['user_id' => 5, 'source_url' => 'https://secret@example.test/'])
            ->assertUnprocessable()->assertSessionMissing('_old_input');
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_inconsistent_dashboard_and_calendar_responses_fail_closed(): void
    {
        $this->reader([
            'forum.test/api/navigators/8/dashboard' => Http::response(['data' => ['viewer_id' => 5, 'navigator_id' => 9, 'sources' => ['secret']]]),
            'forum.test/api/inbox' => Http::response(['data' => ['viewer_id' => 6, 'activity' => ['secret']]]),
            'forum.test/api/communities/weather/events' => Http::response(['data' => [
                'viewer_id' => 6, 'board' => ['id' => 10, 'slug' => 'weather', 'is_private' => true, 'name' => 'secret'],
                'data' => [], 'current_page' => 1, 'last_page' => 1, 'can_manage' => true,
            ]]),
        ]);
        foreach (['/navigators/8/dashboard', '/inbox', '/communities/weather/calendar'] as $path) {
            $this->get($path)->assertStatus(503)->assertDontSee('secret')->assertHeader('Cache-Control', 'no-store, private');
        }
    }

    public function test_saving_a_calendar_needs_an_explicit_choice_to_enable_alerts(): void
    {
        $result = ['data' => ['id' => 5, 'viewer_id' => 5, 'navigator_id' => 8, 'deleted' => false]];
        $this->reader(['forum.test/api/navigators/8/calendar/entries' => Http::response($result)]);
        $fields = ['user_id' => 5, 'navigator_id' => 8, 'community_id' => 12];
        $this->post('/navigators/calendar?alerts=1', $fields)->assertRedirect('/navigators/8/calendar');
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->data() === ['community_id' => 12]);
        $this->post('/navigators/calendar', $fields + ['alerts' => 1])->assertRedirect('/navigators/8/calendar');
        Http::assertSent(fn ($r) => $r->method() === 'POST' && ($r['alerts'] ?? null) === 1);
    }

    public function test_dashboard_feed_and_research_links_escape_private_text_and_use_post_for_pagination(): void
    {
        $this->reader(['forum.test/api/navigators/8/dashboard' => Http::response(['data' => [
            'viewer_id' => 5, 'navigator_id' => 8, 'revision' => 1, 'pins' => [], 'spheres' => [],
            'settings' => [
                'template' => 'research', 'feed' => 'latest', 'layout' => [['library'], ['feed', 'sources'], ['questions']],
                'pins' => [], 'spheres' => [], 'tags' => [], 'muted' => [], 'recommendations' => 'off',
            ],
            'sources' => [['id' => 7, 'navigator_id' => 8, 'title' => 'Research page', 'review_status' => 'unread', 'note' => '<img onerror=secret>']],
            'searches' => [['id' => 6, 'navigator_id' => 8, 'label' => 'Run search', 'q' => 'very private', 'scope' => 'notes']],
            'questions' => ['<script>question()</script>'],
            'feed' => ['data' => [], 'sort' => 'following', 'current_page' => 2, 'last_page' => 3],
        ]])]);
        $this->post('/navigators/8/dashboard', ['user_id' => 5, 'feed' => 'following', 'page' => 2])
            ->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('Weather')
            ->assertSee('Page 2 of 3')->assertSee('Run search')->assertDontSee('?q=very')->assertDontSee('secret-token')
            ->assertSee('<img onerror=secret>')->assertDontSee('<img onerror=secret>', false)->assertDontSee('<script>question()', false);
        Http::assertSent(fn ($r) => $r->url() === 'http://forum.test/api/navigators/8/dashboard'
            && $r->method() === 'POST' && $r['feed'] === 'following' && $r['page'] === 2 && ! isset($r['user_id']));
    }

    public function test_mixed_workspace_data_and_invalid_events_cannot_render_in_private_widgets(): void
    {
        $dashboard = ['viewer_id' => 5, 'navigator_id' => 8, 'revision' => 1, 'pins' => [], 'spheres' => [],
            'settings' => [
                'template' => 'research', 'feed' => 'latest', 'layout' => [[], ['sources'], ['events']],
                'pins' => [], 'spheres' => [], 'tags' => [], 'muted' => [], 'recommendations' => 'off',
            ]];
        $this->reader(['forum.test/api/navigators/8/dashboard' => Http::sequence()
            ->push(['data' => $dashboard + [
                'sources' => [['id' => 7, 'navigator_id' => 9, 'title' => 'Private source', 'review_status' => 'unread', 'note' => 'Private notes']],
                'events' => [],
            ]])
            ->push(['data' => $dashboard + ['sources' => [], 'events' => [[
                'id' => 1, 'revision' => 1, 'community_id' => 12, 'community' => ['id' => 12, 'name' => 'Lab', 'slug' => 'lab'],
                'title' => 'Private workshop', 'details' => null, 'location' => 'School', 'cancelled_at' => null,
                'starts_at' => 'invalid', 'ends_at' => 'invalid',
            ]]]])
            ->push(['data' => ['settings' => 'invalid'] + $dashboard]),
        ]);
        for ($i = 0; $i < 3; $i++) {
            $this->get('/navigators/8/dashboard')->assertStatus(503)->assertDontSee('Private notes')
                ->assertDontSee('Private workshop')->assertSessionMissing('forum.navigator_id');
        }
    }

    public function test_conflicting_layout_returns_a_private_error_and_does_not_overwrite_newer_settings(): void
    {
        $this->reader(['forum.test/api/navigators/8/dashboard' => Http::response([], 409)]);
        $this->put('/navigators/8/dashboard', ['user_id' => 5, 'revision' => 2, 'template' => 'newsroom'])
            ->assertConflict()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('latest')->assertSessionMissing('_old_input');
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r->data() === ['revision' => 2, 'template' => 'newsroom']);
    }
}
