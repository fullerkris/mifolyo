<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OnboardingBasicsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.forum.base_url' => 'http://forum.test']);
        Http::preventStrayRequests();
    }

    private function signedIn(): void
    {
        $this->withSession(['forum' => ['token' => Crypt::encryptString('server-token'), 'user' => ['id' => 3, 'username' => 'reader']]]);
    }

    private function me(): array
    {
        return ['id' => 3, 'username' => 'reader', 'email' => 'reader@example.test', 'interests' => ['science']];
    }

    public function test_registration_can_choose_or_skip_interests_and_keeps_its_reading_destination(): void
    {
        Http::fake(['forum.test/api/auth/register' => Http::response(['data' => ['user' => $this->me(), 'token' => 'server-token']], 201)]);
        $destination = '/threads/12?from=%2Fsearch%2Fexact%3Fq%3Dscience%26page%3D2&reply_to=5#comment-5';
        $input = ['name' => 'Reader', 'username' => 'reader', 'email' => 'reader@example.test', 'password' => 'test-password', 'password_confirmation' => 'test-password', 'return_to' => $destination];
        $this->post('/register', $input + ['interests' => ['science', 'technology']])->assertRedirect($destination);
        Http::assertSent(fn ($request) => $request['interests'] === ['science', 'technology']);
        $this->flushSession();
        $this->post('/register', $input)->assertRedirect($destination);
        $this->flushSession();
        $this->post('/register', $input + ['interests' => ['science', 'technology', 'writing', 'general']])->assertSessionHasErrors('interests');
        Http::assertSentCount(2);
    }

    public function test_settings_save_and_clear_use_server_credentials_and_preserve_the_return(): void
    {
        Http::fake([
            'forum.test/api/auth/me' => Http::response(['data' => $this->me()]),
            'forum.test/api/auth/interests' => Http::sequence()->push(['data' => ['interests' => ['writing']]])->push(['data' => ['interests' => []]]),
        ]);
        $this->signedIn();
        $this->get('/account')->assertOk()->assertSee('value="science" checked', false);
        $input = ['user_id' => 3, 'return_to' => '/search/exact?q=abc&page=2'];
        $this->put('/account/interests', $input + ['interests' => ['writing']])->assertRedirect('/account?return_to=%2Fsearch%2Fexact%3Fq%3Dabc%26page%3D2')->assertSessionHas('notice', 'Your interests are saved.');
        $this->put('/account/interests', $input)->assertSessionHas('notice', 'Your interests are saved.');
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['interests'] === [] && $request->hasHeader('Authorization', 'Bearer server-token'));
    }

    public function test_failed_stale_and_csrf_invalid_preference_saves_are_not_reported_as_success(): void
    {
        Http::fake([
            'forum.test/api/auth/me' => Http::response(['data' => $this->me()]),
            'forum.test/api/auth/interests' => Http::sequence()->pushFailedConnection()->push(['data' => ['interests' => ['science']]]),
        ]);
        $this->signedIn();
        $input = ['user_id' => 3, 'interests' => ['writing']];
        foreach (range(1, 2) as $_) {
            $this->put('/account/interests', $input)->assertSessionHasErrors('interests')->assertSessionHas('_old_input.interests', ['writing'])->assertSessionMissing('notice');
        }
        $this->put('/account/interests', ['user_id' => 8, 'interests' => []])->assertStatus(409)->assertSee('Your account has changed');
        $this->app['env'] = 'local';
        $this->put('/account/interests', $input)->assertStatus(419)->assertSee('Return to form');
        $this->assertCount(2, Http::recorded(fn ($request) => $request->method() === 'PUT'));
    }

    public function test_invalid_interests_return_to_settings_without_relying_on_a_referrer_or_previous_page(): void
    {
        Http::fake(['forum.test/api/auth/me' => Http::response(['data' => $this->me()])]);
        $this->signedIn();
        $this->withSession(['_previous' => ['url' => url('/search?q=unrelated')]]);
        $input = ['user_id' => 3, 'return_to' => '/search/exact?q=science&page=2',
            'interests' => ['science', 'technology', 'writing', 'general']];
        $this->put('/account/interests', $input)
            ->assertRedirect('/account?return_to=%2Fsearch%2Fexact%3Fq%3Dscience%26page%3D2')
            ->assertSessionHasErrors('interests')
            ->assertSessionHas('_old_input.interests', $input['interests']);
        $this->putJson('/account/interests', $input)->assertUnprocessable()->assertJsonValidationErrors('interests');
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    private function suggestions(array $overrides = []): array
    {
        return array_replace_recursive([
            'data' => [['id' => 12, 'title' => '<script>A source</script>', 'source_url' => 'https://example.test/source', 'community' => ['slug' => 'science'], 'author' => ['username' => 'reader']]],
            'meta' => ['topics' => ['science'], 'personalized' => true, 'total' => 13, 'current_page' => 1, 'last_page' => 2],
        ], $overrides);
    }

    public function test_topic_suggestions_render_safely_and_keep_search_context_on_thread_and_page_links(): void
    {
        Http::fake(['forum.test/api/threads/suggestions*' => Http::response($this->suggestions())]);
        $from = '/search/exact?q=science&page=2';
        $this->get('/topics?'.http_build_query(['from' => $from]))->assertOk()->assertSee('Discussions for your interests')
            ->assertSee('&lt;script&gt;A source&lt;/script&gt;', false)->assertDontSee('<script>A source</script>', false)
            ->assertSee('href="'.e(route('threads.show', ['thread' => 12, 'from' => $from])).'"', false)
            ->assertSee('page=2', false)->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_topic_unavailability_is_not_an_empty_feed_and_retry_keeps_the_topic(): void
    {
        Http::fake(['forum.test/api/threads/suggestions*' => Http::sequence()->pushFailedConnection()
            ->push($this->suggestions(['data' => [['source_url' => 'javascript:alert(1)']]]))
            ->push(['data' => [], 'meta' => ['topics' => ['science'], 'personalized' => false, 'total' => 0, 'current_page' => 1, 'last_page' => 1]])]);
        foreach (range(1, 2) as $_) {
            $this->get('/topics?topic=science')->assertStatus(503)->assertSee('Discussions are temporarily unavailable')->assertSee('topic=science', false)->assertDontSee('No discussions in these topics yet');
        }
        $this->get('/topics?topic=science')->assertOk()->assertSee('No discussions in these topics yet')->assertSee('Find a source');
    }

    public function test_guidelines_are_public_and_keep_safe_reading_returns(): void
    {
        $returnTo = '/threads/12?reply_to=5&from=%2Fimages%3Fq%3Dscience';
        $this->get('/guidelines?'.http_build_query(['return_to' => $returnTo]))->assertOk()->assertSee('Community guidelines')->assertSee('Disclose conflicts of interest.')
            ->assertSee('href="'.e($returnTo).'"', false)->assertDontSee('contact method TBD')->assertDontSee('vote-weight reduction');
        $this->get('/guidelines?return_to=//evil.test')->assertOk()->assertDontSee('evil.test');
        $this->get('/register')->assertOk()->assertSee('Your interests')->assertSee('community guidelines (opens in a new tab)');
        Http::assertNothingSent();
    }
}
