<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContributionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.forum.base_url' => 'http://forum.test']);
        Http::preventStrayRequests();
    }

    private function signIn(): void
    {
        $this->withSession(['forum' => ['user' => ['id' => 3, 'username' => 'reader'], 'token' => Crypt::encryptString('server-token')]]);
    }

    private function forum(array $responses = []): void
    {
        $own = ['author' => ['username' => 'reader', 'id' => 3], 'content_revision' => 2];
        Http::fake($responses + [
            'forum.test/api/auth/me' => Http::response(['data' => $own['author']]),
            'forum.test/api/posts/12' => Http::response(['data' => [
                'id' => 12, 'title' => 'Current title', 'body' => 'Latest version', 'edited_at' => '2026-12-13',
            ] + $own]),
            'forum.test/api/posts/12/comments' => Http::response(['data' => [
                ['id' => 4, 'body' => 'Someone else', 'author' => ['id' => 4], 'content_revision' => 1, 'children' => [
                    ['id' => 5, 'body' => 'My reply'] + $own,
                ]],
                ['id' => 6, 'body' => 'Locked', 'is_locked' => true] + $own,
                ['id' => 7, 'body' => 'Removed', 'is_removed' => true] + $own,
            ]]),
        ]);
    }

    public function test_only_visible_author_contributions_render_confirmable_forms(): void
    {
        $this->forum();
        $this->get('/threads/12')->assertOk()->assertDontSee('Edit thread')->assertDontSee('Delete reply');
        $this->signIn();
        $this->get('/threads/12')->assertOk()->assertSee('Edit thread')->assertSee('Delete reply')
            ->assertSee('Edited')->assertSee('name="confirm_delete"', false)->assertSee('id="reply-5-body"', false)
            ->assertDontSee('id="reply-4-body"', false)->assertDontSee('id="reply-6-body"', false)
            ->assertDontSee('id="reply-7-body"', false)->assertDontSee('server-token');
    }

    public function test_reply_edit_and_delete_only_send_route_bound_content_and_session_credentials(): void
    {
        $this->signIn();
        $item = ['id' => 5, 'post_id' => 12, 'type' => 'comment'];
        $this->forum(['forum.test/api/posts/12/comments/5' => Http::sequence()
            ->push(['data' => $item + ['content_revision' => 3, 'deleted' => false]])
            ->push(['data' => $item + ['content_revision' => 4, 'deleted' => true]])]);
        $path = '/threads/12/comments/5';
        $this->post($path, ['_method' => 'PATCH', 'body' => 'New', 'content_revision' => '2',
            'author_user_id' => 7, 'post_id' => 9, 'reply_to' => 4, 'from' => '/images?q=art'])
            ->assertRedirect('/threads/12?from=%2Fimages%3Fq%3Dart&reply_to=4#comment-5')->assertSessionHas('notice', 'Reply saved.');
        $this->post($path, ['_method' => 'DELETE', 'content_revision' => '3', 'confirm_delete' => '1'])
            ->assertRedirect('/threads/12#comment-5')->assertSessionHas('notice', 'Reply deleted.');
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r->hasHeader('Authorization', 'Bearer server-token')
            && $r->data() === ['content_revision' => 2, 'body' => 'New']);
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && $r->data() === ['content_revision' => 3]);
    }

    public function test_conflict_displays_escaped_draft_separately_from_current_form_and_reply_composer(): void
    {
        $this->signIn();
        $this->forum(['forum.test/api/posts/12' => Http::sequence()
            ->push(['message' => 'Internal detail'], 409)
            ->push(['data' => ['id' => 12, 'author' => ['id' => 3], 'content_revision' => 2, 'title' => 'Current title', 'body' => 'Latest version']])]);
        $this->patch('/threads/12', ['content_revision' => 1, 'title' => 'Old tab', 'body' => '<script>draft</script>'])
            ->assertRedirect('/threads/12#thread-votes');
        $this->get('/threads/12')->assertOk()->assertSee('changed elsewhere')->assertSee('Old tab')
            ->assertSee('&lt;script&gt;draft&lt;/script&gt;', false)->assertDontSee('Internal detail')
            ->assertSee('value="Current title"', false)->assertSee('>Latest version</textarea>', false)
            ->assertDontSee('value="Old tab"', false)->assertDontSee('<script>draft</script>', false);
    }

    public function test_local_validation_recovers_only_the_matching_revision_without_writing(): void
    {
        $this->signIn();
        $this->forum();
        foreach ([2, 1] as $revision) {
            $this->patch('/threads/12', ['content_revision' => $revision, 'title' => ' ', 'body' => 'Keep my changes'])
                ->assertSessionHas('contribution.error');
            $page = $this->get('/threads/12')->assertOk()->assertSee('Keep my changes');
            if ($revision === 2) {
                $page->assertSee('>Keep my changes</textarea>', false)->assertDontSee('for comparison');
            } else {
                $page->assertSee('for comparison')->assertSee('>Latest version</textarea>', false);
            }
        }
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_guest_unconfirmed_deletion_and_missing_csrf_never_reach_write_endpoint(): void
    {
        $this->delete('/threads/12', ['content_revision' => 1])->assertRedirect(route('account.sign-in', ['return_to' => '/threads/12#thread-votes']));
        $this->signIn();
        $this->forum();
        $this->delete('/threads/12', ['content_revision' => 1])->assertSessionHas('contribution.error', 'Confirm deletion before continuing.');
        $this->app['env'] = 'local';
        $this->post('/threads/12', ['_method' => 'DELETE', 'content_revision' => 1, 'confirm_delete' => 1])->assertStatus(419);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_uncertain_deletion_does_not_replay_or_claim_success(): void
    {
        $this->signIn();
        $this->forum(['forum.test/api/posts/12' => Http::failedConnection()]);
        $this->delete('/threads/12', ['content_revision' => 1, 'confirm_delete' => 1])
            ->assertSessionMissing('notice')->assertSessionHas('contribution.error', fn ($value) => str_contains($value, 'Could not confirm'));
    }
}
