<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\Post;
use App\Models\User;
use App\Support\SourceUrlNormalizer;
use Database\Seeders\TopicCommunitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InterestsTest extends TestCase
{
    use RefreshDatabase;

    private function register(array $extra = [])
    {
        return $this->postJson('/api/auth/register', $extra + [
            'name' => 'Topic reader', 'username' => 'topic_reader', 'email' => 'topics@example.test',
            'password' => 'test-password', 'password_confirmation' => 'test-password',
        ]);
    }

    private function headers(string $token): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_interests_are_optional_validated_and_not_mass_assignable(): void
    {
        foreach ([['other'], ['science', 'science'], array_slice(array_keys(config('topics')), 0, 4), ['x' => 'science'], 'science', null] as $invalid) {
            $this->register(['interests' => $invalid])->assertUnprocessable();
        }
        $this->assertDatabaseCount('users', 0);
        $this->register()->assertCreated()->assertJsonPath('data.user.interests', []);
        $user = User::firstOrFail();
        $this->assertFalse($user->isFillable('interests'));
        $this->assertArrayNotHasKey('interests', $user->toArray());
        $this->assertDatabaseCount('community_memberships', 0);
    }

    public function test_preferences_persist_through_login_can_be_changed_and_cleared_and_are_account_scoped(): void
    {
        $response = $this->register(['interests' => ['technology', 'science']])->assertCreated();
        $headers = $this->headers($response->json('data.token'));
        $other = User::factory()->create();
        $this->getJson('/api/auth/me', $headers)->assertJsonPath('data.interests', ['technology', 'science']);
        $this->putJson('/api/auth/interests', ['interests' => ['writing'], 'user_id' => $other->id], $headers)
            ->assertOk()->assertJsonPath('data.interests', ['writing'])->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNull($other->fresh()->interests);
        $this->postJson('/api/auth/logout', [], $headers)->assertOk();
        $login = $this->postJson('/api/auth/login', ['email' => 'topics@example.test', 'password' => 'test-password'])->assertOk()
            ->assertJsonPath('data.user.interests', ['writing']);
        $this->putJson('/api/auth/interests', ['interests' => ['science']], $this->headers($response->json('data.token')))->assertUnauthorized();
        $headers = $this->headers($login->json('data.token'));
        $this->putJson('/api/auth/interests', ['interests' => ['writing', 'writing']], $headers)->assertUnprocessable();
        $this->putJson('/api/auth/interests', [], $headers)->assertUnprocessable();
        $this->putJson('/api/auth/interests', ['interests' => []], $headers)->assertOk();
        $this->getJson('/api/auth/me', $this->headers($login->json('data.token')))->assertJsonPath('data.interests', []);
    }

    private function thread(string $topic, array $extra = []): Post
    {
        return Post::create($extra + [
            'community_id' => Community::where('slug', $topic)->firstOrFail()->id,
            'title' => 'A useful '.$topic.' source', 'slug' => uniqid('topic-'), 'content_type' => 'link',
            'published_at' => now(), 'comment_count' => 0,
        ] + SourceUrlNormalizer::normalizeV1('https://example.test/'.$topic));
    }

    public function test_suggestions_use_saved_topics_and_only_promote_public_published_source_discussions(): void
    {
        $this->seed(TopicCommunitySeeder::class);
        $response = $this->register(['interests' => ['science', 'technology']])->assertCreated();
        $science = $this->thread('science', ['comment_count' => 5]);
        $tech = $this->thread('technology', ['comment_count' => 1, 'author_user_id' => $response->json('data.user.id')]);
        $writing = $this->thread('writing', ['comment_count' => 100]);
        $this->thread('science', ['is_removed' => true, 'comment_count' => 100]);
        $this->thread('science', ['is_nsfw' => true, 'comment_count' => 100]);
        $this->thread('science', ['source_url' => null, 'comment_count' => 100]);
        $this->thread('science', ['published_at' => now()->addDay(), 'comment_count' => 100]);
        $this->thread('science', ['source_url_canonicalization_version' => 99, 'comment_count' => 100]);
        $headers = $this->headers($response->json('data.token'));
        $this->getJson('/api/threads/suggestions', $headers)->assertOk()->assertJsonPath('meta.personalized', true)
            ->assertJsonPath('meta.topics', ['science', 'technology'])->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $science->id)->assertJsonPath('data.1.id', $tech->id);
        $this->getJson('/api/threads/suggestions?topic=writing', $headers)->assertOk()->assertJsonPath('meta.personalized', false)
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $writing->id);
        $feed = $this->getJson('/api/feeds/home', $headers)->assertOk();
        $authored = collect($feed->json('data'))->firstWhere('id', $tech->id);
        $this->assertIsArray($authored['author']);
        $this->assertArrayNotHasKey('interests', $authored['author']);
        Community::where('slug', 'technology')->update(['is_private' => true]);
        $this->getJson('/api/threads/suggestions', $headers)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/threads/suggestions?topic=photography', $headers)->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
        $this->getJson('/api/threads/suggestions?topic=unknown', $headers)->assertUnprocessable();
        User::where('email', 'topics@example.test')->update(['api_token_expires_at' => now()->subSecond()]);
        $this->getJson('/api/threads/suggestions', $this->headers($response->json('data.token')))->assertUnauthorized();
    }

    public function test_guest_suggestions_are_paginated_deterministically_and_seeding_preserves_existing_communities(): void
    {
        $general = Community::create(['slug' => 'general', 'name' => 'Existing general', 'is_private' => true]);
        $this->seed(TopicCommunitySeeder::class);
        $this->seed(TopicCommunitySeeder::class);
        $this->assertDatabaseCount('communities', 8);
        $this->assertSame('Existing general', $general->fresh()->name);
        $this->assertTrue($general->fresh()->is_private);
        $this->travelTo(now()->startOfSecond());
        $ids = [];
        foreach (range(1, 13) as $_) {
            $ids[] = $this->thread('science')->id;
        }
        $first = $this->getJson('/api/threads/suggestions?topic=science')->assertOk()->assertJsonCount(12, 'data')
            ->assertJsonPath('meta.personalized', false)->assertJsonPath('meta.last_page', 2);
        $this->assertSame(array_slice(array_reverse($ids), 0, 12), array_column($first->json('data'), 'id'));
        $this->getJson('/api/threads/suggestions?topic=science&page=2')->assertJsonPath('data.0.id', $ids[0]);
        $this->getJson('/api/threads/suggestions?topic=science&page=3')->assertJsonPath('data', [])->assertJsonPath('meta.total', 13);
    }
}
