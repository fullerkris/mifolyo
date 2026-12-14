<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Community;
use App\Models\Post;
use App\Models\User;
use App\Models\Vote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ContributionTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private Community $community;

    private Post $thread;

    private Comment $reply;

    private string $postPath;

    private string $replyPath;

    private const SOURCE = 'https://example.com/article';

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = User::factory()->create();
        $this->community = Community::query()->create(['name' => 'Science', 'slug' => 'science']);
        $this->authenticate($this->author);
        $id = $this->postJson('/api/threads', [
            'title' => 'Private original', 'body' => 'Previous text',
            'community_slug' => 'science', 'source_url' => self::SOURCE,
        ])->assertCreated()->assertJsonPath('data.content_revision', 1)->json('data.id');
        $this->postPath = '/api/posts/'.$id;
        $commentId = $this->postJson($this->postPath.'/comments', ['body' => 'Original reply'])
            ->assertCreated()->json('data.id');
        $this->replyPath = $this->postPath.'/comments/'.$commentId;
        $this->thread = Post::findOrFail($id);
        $this->reply = Comment::findOrFail($commentId);
    }

    private function authenticate(User $user): void
    {
        $token = Str::random(60);
        $user->forceFill(['api_token' => hash('sha256', $token), 'api_token_expires_at' => now()->addHour()])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token);
    }

    public function test_edits_are_revision_checked_without_invalidating_votes_or_discussion_identity(): void
    {
        $this->postJson('/api/votes', ['votable_type' => 'post', 'votable_id' => $this->thread->id, 'value' => 1])->assertOk();
        $this->patchJson($this->postPath, ['content_revision' => 1, 'title' => 'Revised', 'body' => null])
            ->assertOk()->assertJsonPath('data.content_revision', 2);
        $this->patchJson($this->postPath, ['content_revision' => 2, 'title' => 'Revised'])
            ->assertOk()->assertJsonPath('data.content_revision', 2);
        $this->patchJson($this->replyPath, ['content_revision' => 1, 'body' => 'Changed'])->assertOk();
        foreach ([$this->postPath, $this->replyPath] as $path) {
            $this->patchJson($path, ['content_revision' => 1, 'body' => 'Old tab'])->assertConflict();
            $this->deleteJson($path, ['content_revision' => 1])->assertConflict();
        }
        $this->getJson($this->postPath)->assertOk()->assertJsonPath('data.title', 'Revised')
            ->assertJsonPath('data.body', null)->assertJsonPath('data.comment_count', 1)
            ->assertJsonPath('data.viewer_vote', 1)->assertJsonPath('data.source_url', self::SOURCE)
            ->assertDontSee('private-original')->assertDontSee('Previous text');
        $this->assertNotNull($this->thread->refresh()->edited_at);
        $this->assertNotNull($this->reply->refresh()->edited_at);
        $this->assertSame('Changed', $this->reply->body);
    }

    public function test_owner_and_moderator_cannot_impersonate_authors_and_membership_is_rechecked(): void
    {
        foreach (['owner', 'moderator', 'member'] as $role) {
            $user = User::factory()->create();
            $this->community->memberships()->create(['role' => $role, 'user_id' => $user->id]);
            $this->authenticate($user);
            foreach ([$this->postPath, $this->replyPath] as $path) {
                $this->patchJson($path, ['content_revision' => 1, 'body' => 'Spoof'])->assertForbidden();
                $this->deleteJson($path, ['content_revision' => 1])->assertForbidden();
            }
        }
        $this->community->update(['is_private' => true]);
        $this->authenticate($this->author);
        $this->patchJson($this->replyPath, ['content_revision' => 1, 'body' => 'New'])->assertForbidden();
        $this->deleteJson($this->postPath, ['content_revision' => 1])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withoutToken()->deleteJson($this->postPath, ['content_revision' => 1])->assertUnauthorized();
    }

    public function test_invalid_fields_mismatched_parent_and_moderation_states_refuse_writes(): void
    {
        foreach ([[], ['title' => 'New'], ['content_revision' => 1], ['content_revision' => 1, 'title' => ' '],
            ['content_revision' => 1, 'body' => 'New', 'source_url' => 'https://other.test/'],
            ['content_revision' => 1, 'title' => 'New', 'author_user_id' => 42]] as $data) {
            $this->patchJson($this->postPath, $data)->assertUnprocessable();
        }
        $this->patchJson($this->replyPath, ['content_revision' => 1, 'body' => ' '])->assertUnprocessable();
        $other = Post::query()->create(['community_id' => $this->community->id, 'author_user_id' => $this->author->id,
            'title' => 'Other', 'slug' => 'other', 'body' => 'Required', 'content_type' => 'text']);
        $this->patchJson('/api/posts/'.$other->id, ['content_revision' => 1, 'body' => null])->assertUnprocessable();
        $this->deleteJson('/api/posts/'.$other->id.'/comments/'.$this->reply->id, ['content_revision' => 1])->assertNotFound();
        foreach (['is_locked' => 423, 'is_removed' => 404] as $flag => $status) {
            foreach ([$this->reply, $this->thread] as $item) {
                $item->update([$flag => true]);
                $this->patchJson($this->replyPath, ['content_revision' => 1, 'body' => 'Rejected'])->assertStatus($status);
                $this->deleteJson($this->replyPath, ['content_revision' => 1])->assertStatus($status);
                $item->update([$flag => false]);
            }
        }
        $this->assertSame('Original reply', $this->reply->refresh()->body);
    }

    public function test_deleting_parent_and_thread_preserves_descendants_and_votes_but_excludes_discovery(): void
    {
        $this->authenticate(User::factory()->create());
        $this->postJson($this->postPath.'/comments', ['parent_comment_id' => $this->reply->id, 'body' => 'Keep child'])->assertCreated();
        foreach (['post' => $this->thread, 'comment' => $this->reply] as $type => $item) {
            $this->postJson('/api/votes', ['votable_type' => $type, 'votable_id' => $item->id, 'value' => 1])->assertOk();
        }
        $this->authenticate($this->author);
        $this->deleteJson($this->replyPath, ['content_revision' => 1])->assertOk()->assertJsonPath('data.deleted', true);
        $this->deleteJson($this->replyPath, ['content_revision' => 1])->assertNotFound();
        $this->postJson($this->postPath.'/comments', ['parent_comment_id' => $this->reply->id, 'body' => 'Late'])->assertStatus(423);
        $this->postJson('/api/votes', ['votable_type' => 'comment', 'votable_id' => $this->reply->id, 'value' => 1])->assertStatus(423);
        $this->deleteJson($this->postPath, ['content_revision' => 1])->assertOk();
        $this->deleteJson($this->postPath, ['content_revision' => 1])->assertNotFound();
        $this->getJson($this->postPath)->assertOk()->assertJsonPath('data.title', '[Thread deleted]')
            ->assertJsonPath('data.author_user_id', null)->assertJsonPath('data.body', null)
            ->assertJsonPath('data.comment_count', 1)->assertJsonPath('data.score', 1)->assertDontSee('private-original');
        $this->getJson($this->postPath.'/comments')->assertOk()->assertJsonPath('data.0.author', null)
            ->assertJsonPath('data.0.body', '[Reply deleted]')->assertJsonPath('data.0.score', 1)
            ->assertJsonPath('data.0.children.0.body', 'Keep child')->assertDontSee('Original reply');
        $this->assertSame(2, Vote::count());
        $this->assertSame(0, $this->community->refresh()->post_count);
        $this->postJson($this->postPath.'/comments', ['body' => 'Late'])->assertStatus(423);
        $this->postJson('/api/threads/counts', ['urls' => [self::SOURCE]])->assertJsonPath('data.0.count', 0);
        foreach (['/feeds/home', '/feeds/community/science', '/threads/suggestions?topic=science',
            '/threads/by-url?url='.urlencode(self::SOURCE)] as $path) {
            $this->getJson('/api'.$path)->assertOk()->assertJsonCount(0, 'data');
        }
    }
}
