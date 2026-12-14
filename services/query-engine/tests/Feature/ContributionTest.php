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

    public function test_reply_errors_stay_with_the_target_even_if_it_can_no_longer_be_edited(): void
    {
        $this->signIn();
        $this->forum([
            'forum.test/api/posts/12/comments/5' => Http::response([], 409),
            'forum.test/api/posts/12/comments/6' => Http::response([], 423),
            'forum.test/api/posts/12/comments/7' => Http::response([], 404),
        ]);
        foreach ([5 => 'changed elsewhere', 6 => 'is locked', 7 => 'no longer available'] as $id => $message) {
            if ($id === 6) {
                $this->delete('/threads/12/comments/6', ['confirm_delete' => 1, 'content_revision' => 2]);
            } else {
                $this->patch('/threads/12/comments/'.$id, ['body' => 'Private edit', 'content_revision' => 1]);
            }
            $page = $this->get('/threads/12')->assertOk()
                ->assertSeeInOrder(['id="comment-'.$id.'"', $message, '</article>'], false);
            $this->assertSame(1, substr_count($page->getContent(), $message));
            if ($id === 5) {
                $page->assertSee('Private edit')->assertSee('>My reply</textarea>', false);
            } else {
                $page->assertDontSee('Private edit')->assertDontSee('id="reply-'.$id.'-body"', false);
            }
        }
    }

    public function test_a_reply_missing_from_the_tree_still_has_an_error_anchor_without_showing_its_draft(): void
    {
        $this->signIn();
        $this->forum(['forum.test/api/posts/12/comments/8' => Http::response([], 404)]);
        $this->patch('/threads/12/comments/8', ['body' => 'Private draft', 'content_revision' => 2])
            ->assertRedirect('/threads/12#comment-8');
        $this->get('/threads/12')->assertOk()->assertDontSee('Private draft')
            ->assertSeeInOrder(['id="comments-heading"', 'id="comment-8"', 'no longer available', 'id="comment-4"'], false);
    }

    public function test_expired_account_check_preserves_the_authors_edit_through_sign_in_without_replaying_it(): void
    {
        $this->signIn();
        $user = ['id' => 3, 'username' => 'reader'];
        $this->forum([
            'forum.test/api/auth/me' => Http::sequence()->push([], 401)->whenEmpty(Http::response(['data' => $user])),
            'forum.test/api/auth/login' => Http::sequence()->push([], 422)->push(['data' => ['user' => $user, 'token' => 'fresh']]),
        ]);
        $back = '/threads/12?reply_to=4#comment-5';
        $login = ['email' => 'reader@example.test', 'password' => 'test-password', 'return_to' => $back];
        $this->patch('/threads/12/comments/5', ['body' => 'Unsaved <text>', 'content_revision' => 2, 'reply_to' => 4])
            ->assertRedirect(route('account.sign-in', ['return_to' => $back]))->assertSessionMissing('forum');
        $this->get('/sign-in')->assertOk()->assertDontSee('Unsaved');
        $this->post('/sign-in', $login)->assertSessionHasErrors('account');
        $this->get('/sign-in')->assertOk()->assertDontSee('Unsaved');
        $this->post('/sign-in', $login)->assertRedirect($back)->assertSessionMissing('pending_contribution');
        $page = $this->get('/threads/12?reply_to=4')->assertOk()
            ->assertSeeInOrder(['id="comment-5"', 'Review your changes', 'id="reply-5-body"', '>Unsaved &lt;text&gt;</textarea>'], false);
        $this->assertSame(1, substr_count($page->getContent(), 'Unsaved'));
        $this->get('/threads/12')->assertDontSee('Unsaved');
        Http::assertNotSent(fn ($r) => in_array($r->method(), ['PATCH', 'DELETE'], true));
    }

    public function test_expired_thread_write_returns_a_stale_draft_for_comparison_only(): void
    {
        $this->signIn();
        $user = ['id' => 3, 'username' => 'reader'];
        $this->forum([
            'forum.test/api/auth/login' => Http::response(['data' => ['user' => $user, 'token' => 'fresh']]),
            'forum.test/api/posts/12' => Http::sequence()->push([], 401)->push(['data' => [
                'id' => 12, 'title' => 'New title', 'body' => 'New version', 'author' => $user, 'content_revision' => 2,
            ]]),
        ]);
        $back = '/threads/12#thread-votes';
        $this->patch('/threads/12', ['title' => 'Draft title', 'body' => 'Draft text', 'content_revision' => 1])
            ->assertRedirect(route('account.sign-in', ['return_to' => $back]))->assertSessionMissing('forum');
        $this->get('/sign-in')->assertDontSee('Draft text');
        $this->post('/sign-in', ['email' => 'reader@example.test', 'password' => 'test-password', 'return_to' => $back])
            ->assertRedirect($back)->assertSessionHas('contribution.revision', 1);
        $this->get('/threads/12')->assertSee('for comparison')->assertSee('Draft title')->assertSee('Draft text')
            ->assertSee('value="New title"', false)->assertSee('>New version</textarea>', false);
        $this->assertCount(1, Http::recorded(fn ($r) => $r->method() === 'PATCH'));
    }

    public function test_a_different_account_cannot_recover_the_edit_and_guests_cannot_claim_an_author_id(): void
    {
        $this->forum([
            'forum.test/api/auth/me' => Http::response([], 401),
            'forum.test/api/auth/login' => Http::response(['data' => ['user' => ['id' => 9, 'username' => 'other'], 'token' => 'other-token']]),
        ]);
        $input = ['body' => 'Private edit', 'content_revision' => 2, 'actor' => 9, 'expired_forum_actor' => 9];
        $this->patch('/threads/12/comments/5', $input)->assertSessionMissing('pending_contribution');
        $this->signIn();
        $this->delete('/threads/12/comments/5', ['content_revision' => 2, 'confirm_delete' => 1])
            ->assertSessionMissing('pending_contribution');
        $this->signIn();
        $this->patch('/threads/12/comments/5', $input)->assertSessionHas('pending_contribution.feedback.actor', 3);
        $this->post('/sign-in', ['email' => 'other@example.test', 'password' => 'test-password', 'return_to' => '/threads/12#comment-5'])
            ->assertSessionMissing('pending_contribution')->assertSessionMissing('contribution');
        Http::assertNotSent(fn ($r) => in_array($r->method(), ['PATCH', 'DELETE'], true));
    }

    public function test_expired_edits_are_bounded_and_cannot_be_restored_on_another_return_path(): void
    {
        $this->forum([
            'forum.test/api/auth/me' => Http::response([], 401),
            'forum.test/api/auth/login' => Http::response(['data' => ['user' => ['id' => 3, 'username' => 'reader'], 'token' => 'fresh']]),
        ]);
        $this->signIn();
        $this->patch('/threads/12/comments/5', ['body' => str_repeat('x', 10001), 'content_revision' => 1])
            ->assertSessionMissing('pending_contribution');
        $this->signIn();
        $this->patch('/threads/12/comments/5', ['body' => 'Draft', 'content_revision' => 2])
            ->assertSessionHas('pending_contribution.feedback.draft.body', 'Draft');
        $this->post('/sign-in', ['email' => 'reader@example.test', 'password' => 'test-password', 'return_to' => '/threads/12#comment-4'])
            ->assertRedirect('/threads/12#comment-4')->assertSessionMissing('pending_contribution')->assertSessionMissing('contribution');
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
