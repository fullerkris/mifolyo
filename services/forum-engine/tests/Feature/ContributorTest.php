<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\Navigator;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ContributorTest extends TestCase
{
    use RefreshDatabase;

    private const PROFILE = '/api/contributors/river';

    private User $author;

    private Community $board;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = User::factory()->create(['username' => 'river', 'name' => 'Unpublished name']);
        $this->board = Community::create(['slug' => 'garden', 'name' => 'Garden']);
    }

    private function thread(string $title, array $fields = []): Post
    {
        return $this->board->posts()->create($fields + [
            'author_user_id' => $this->author->id, 'slug' => Str::slug($title),
            'title' => $title, 'published_at' => now()->subDay(),
        ]);
    }

    public function test_current_membership_filters_both_posts_and_replies_before_counting(): void
    {
        $this->board->update(['is_private' => true]);
        $post = $this->thread('Members only');
        $reply = $post->comments()->create(['author_user_id' => $this->author->id, 'body' => 'Private reply']);
        Navigator::named($this->author, 'Private research');
        $guest = $this->getJson(self::PROFILE)->assertNotFound()->assertDontSee('Members only');
        $this->getJson('/api/contributors/unknown')->assertNotFound()->assertExactJson($guest->json());

        $viewer = User::factory()->create();
        $membership = $this->board->memberships()->create(['user_id' => $viewer->id, 'role' => 'member']);
        $token = Str::random(60);
        $viewer->forceFill(['api_token' => hash('sha256', $token), 'api_token_expires_at' => now()->addHour()])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson(self::PROFILE)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('viewer_id', $viewer->id)->assertJsonPath('total', 2)->assertJsonPath('data.0.kind', 'reply')
            ->assertJsonPath('data.0.id', $reply->id)->assertJsonPath('data.0.post_id', $post->id)
            ->assertJsonPath('data.0.community.is_private', true)->assertJsonPath('data.1.kind', 'post')
            ->assertDontSee('Private research')->assertDontSee('Unpublished name')->assertDontSee($this->author->email);
        $membership->delete();
        $this->getJson(self::PROFILE)->assertNotFound()->assertExactJson($guest->json());
    }

    public function test_history_excludes_removed_deleted_future_and_sensitive_threads_and_their_replies(): void
    {
        foreach ([['is_removed' => true], ['is_nsfw' => true], ['published_at' => now()->addDay()], ['published_at' => null], ['author_deleted_at' => now()]] as $i => $fields) {
            $hidden = $this->thread('Hidden '.$i);
            $hidden->forceFill($fields)->save();
            $hidden->comments()->create(['author_user_id' => $this->author->id, 'body' => 'Hidden reply']);
        }
        $post = $this->thread('Other conversation', ['author_user_id' => User::factory()->create()->id]);
        foreach ([['is_removed' => true], ['author_deleted_at' => now()], ['created_at' => now()->addDay()]] as $fields) {
            $post->comments()->make(['author_user_id' => $this->author->id, 'body' => 'Hidden text'])->forceFill($fields)->save();
        }
        $post->comments()->create(['author_user_id' => $this->author->id, 'body' => 'Visible reply']);
        $this->getJson(self::PROFILE)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.excerpt', 'Visible reply')
            ->assertJsonPath('data.0.title', $post->title)->assertDontSee('Hidden');
        $this->board->update(['is_nsfw' => true]);
        $this->getJson(self::PROFILE)->assertNotFound();
    }

    public function test_equal_timestamps_and_overlapping_ids_keep_stable_pages(): void
    {
        $this->freezeTime();
        for ($i = 0; $i < 8; $i++) {
            $post = $this->thread('Thread '.$i, ['published_at' => now()]);
            $post->comments()->create(['author_user_id' => $this->author->id, 'body' => 'Reply '.$i]);
        }
        $keys = [];
        foreach ([1 => 12, 2 => 4] as $page => $count) {
            $rows = $this->getJson(self::PROFILE.'?page='.$page)->assertOk()->assertJsonCount($count, 'data')
                ->assertJsonPath('total', 16)->assertJsonPath('last_page', 2)->json('data');
            foreach ($rows as $row) {
                $keys[] = $row['kind'].':'.$row['id'];
            }
        }
        $this->assertCount(16, array_unique($keys));
        $this->getJson(self::PROFILE.'?page=3')->assertNotFound();
        $this->getJson(self::PROFILE.'?page=0')->assertUnprocessable();
    }
}
