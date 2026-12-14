<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\Sphere;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommunityEndpointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These journeys switch bearer tokens within a single PHP process.
        $this->app->rebinding('request', fn ($app) => $app['auth']->forgetGuards());
    }

    public function test_only_distinct_signed_in_active_days_unlock_creation_and_progress_is_private(): void
    {
        $user = User::factory()->create(['created_at' => now()->subYear()]);
        $headers = $this->headersForUser($user);
        $this->getJson('/api/auth/me', $headers)->assertOk()->assertJsonMissingPath('data.community_active_days');
        $this->getJson('/api/posts/999', $headers)->assertNotFound();
        $this->assertSame(0, $user->refresh()->community_active_days);
        for ($day = 1; $day <= 29; $day++) {
            $this->travel(2)->days();
            $headers = $this->headersForUser($user);
            $this->getJson('/api/feeds/home', $headers)->assertOk();
            $this->getJson('/api/communities', $headers)->assertJsonPath('eligibility.days', $day);
        }
        $this->postJson('/api/communities', ['name' => 'Too early', 'community_active_days' => 30], $headers)->assertForbidden();
        $this->travel(1)->day();
        $headers = $this->headersForUser($user);
        $this->getJson('/api/communities', $headers)->assertJsonPath('eligibility.eligible', true);

        $response = $this->postJson('/api/communities', [
            'name' => 'MiFolyo Builders',
            'description' => 'Build notes and updates.',
            'spheres' => ['technology', 'electronics'],
            'is_private' => false,
        ], $headers);

        $response
            ->assertCreated()
            ->assertJsonPath('data.name', 'MiFolyo Builders')
            ->assertJsonPath('data.slug', 'mifolyo-builders')->assertJsonCount(2, 'data.placements');

        $this->assertDatabaseHas('communities', [
            'name' => 'MiFolyo Builders',
            'owner_user_id' => $user->id,
            'member_count' => 1,
        ]);

        $this->assertDatabaseHas('community_memberships', [
            'community_id' => $response->json('data.id'),
            'user_id' => $user->id,
            'role' => 'owner',
        ]);
    }

    public function test_placements_share_membership_posts_and_feed_identity_and_promote_in_place(): void
    {
        $owner = User::factory()->create(['community_active_days' => 30]);
        $headers = $this->headersForUser($owner);
        $board = $this->postJson('/api/communities', ['name' => 'Rust', 'spheres' => ['technology', 'education']], $headers)
            ->assertCreated()->json('data');
        $this->postJson('/api/communities/rust/sub-spheres', ['name' => 'Embedded Rust'], $headers)->assertCreated();
        $sphere = Sphere::where('slug', 'embedded-rust')->firstOrFail();
        $this->postJson('/api/communities/rust/placements', ['sphere' => $sphere->slug], $headers)->assertNotFound();
        $this->deleteJson('/api/communities/rust/membership', [], $headers)->assertConflict();
        $this->putJson('/api/communities/rust', ['resources' => [['label' => 'Guide', 'url' => 'javascript:alert(1)']]], $headers)
            ->assertUnprocessable();
        $reader = $this->headersForUser(User::factory()->create());
        $this->postJson('/api/communities/rust/join', [], $reader)->assertOk();
        $this->postJson('/api/communities/embedded-rust/join', [], $reader)->assertOk();
        $this->deleteJson('/api/communities/rust/placements/'.$board['placements'][0]['id'], [], $reader)->assertForbidden();
        foreach (['technology', 'education'] as $slug) {
            $this->getJson('/api/communities?sphere='.$slug, $reader)->assertJsonPath('data.0.id', $board['id'])
                ->assertJsonPath('data.0.viewer_role', 'member')->assertJsonPath('data.0.member_count', 2);
        }
        foreach (['rust', 'embedded-rust'] as $slug) {
            $post = $this->postJson('/api/posts', ['community_slug' => $slug, 'title' => 'Project', 'body' => 'Notes'], $reader)
                ->assertCreated()->json('data.id');
        }
        $this->getJson('/api/feeds/home?spheres[]=education&spheres[]=technology', $reader)
            ->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.author.email');
        $this->getJson('/api/communities/rust', $reader)->assertJsonPath('data.sub_sphere_posts.0.id', $post);
        $this->artisan('spheres:promote embedded-rust')->assertSuccessful();
        $this->artisan('spheres:promote embedded-rust')->assertFailed();
        $this->getJson('/api/communities?sphere=embedded-rust', $reader)->assertJsonPath('sphere.id', $sphere->id)
            ->assertJsonPath('sphere.parent_community.slug', 'rust')->assertJsonPath('data.0.viewer_role', 'member');
        $this->getJson('/api/feeds/community/embedded-rust', $reader)->assertJsonPath('data.0.id', $post);
        $this->postJson('/api/communities/rust/placements', ['sphere' => $sphere->slug], $headers)->assertOk();
        $this->deleteJson('/api/communities/rust/membership', [], $reader)->assertOk();
        $this->getJson('/api/communities/embedded-rust', $reader)->assertJsonPath('data.viewer_role', 'member');
    }

    public function test_private_invitations_require_acceptance_and_revocation_removes_discovery_and_moderation(): void
    {
        $owner = $this->headersForUser(User::factory()->create(['community_active_days' => 30]));
        $user = User::factory()->create(['username' => 'guest_1']);
        $reader = $this->headersForUser($user);
        $this->postJson('/api/communities', ['name' => 'Club', 'is_private' => true], $owner)->assertCreated();
        $this->postJson('/api/communities/club/sub-spheres', ['name' => 'Exposure'], $owner)->assertForbidden();
        $this->postJson('/api/communities/club/join', [], $reader)->assertForbidden();
        $manage = fn ($operation) => $this->postJson('/api/communities/club/members', ['operation' => $operation, 'username' => 'guest_1'], $owner);
        $manage('invite')->assertOk();
        $this->getJson('/api/communities/club', $reader)->assertNotFound();
        $this->getJson('/api/communities', $reader)->assertJsonCount(0, 'data')->assertJsonPath('invitations.0.slug', 'club');
        $this->deleteJson('/api/communities/club/invitation', [], $reader)->assertOk();
        $this->postJson('/api/communities/club/join', [], $reader)->assertForbidden();
        $manage('invite')->assertOk();
        $this->postJson('/api/communities/club/join', [], $reader)->assertOk();
        $this->deleteJson('/api/communities/club/invitation', [], $reader)->assertConflict();
        $this->getJson('/api/communities?mine=1', $reader)->assertJsonPath('data.0.name', 'Club');
        $manage('moderator')->assertOk();
        $this->getJson('/api/mod/queue', $reader)->assertOk();
        $this->putJson('/api/communities/club', ['rules' => 'New rules'], $reader)->assertForbidden();
        $manage('remove')->assertOk();
        $this->getJson('/api/mod/queue', $reader)->assertForbidden();
        $this->getJson('/api/communities?sphere=general', $reader)->assertJsonCount(0, 'data')->assertJsonCount(0, 'invitations');
        $this->getJson('/api/communities/club', $reader)->assertNotFound();
        $this->postJson('/api/communities/club/join', [], $reader)->assertForbidden();
    }

    public function test_public_communities_are_listed(): void
    {
        Community::query()->create([
            'name' => 'Public Forum',
            'slug' => 'public-forum',
            'is_private' => false,
        ]);

        Community::query()->create([
            'name' => 'Private Forum',
            'slug' => 'private-forum',
            'is_private' => true,
        ]);

        $response = $this->getJson('/api/communities');

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('public-forum', $response->json('data.0.slug'));
    }

    public function test_join_is_idempotent_for_membership_creation(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();

        $community = Community::query()->create([
            'owner_user_id' => $owner->id,
            'name' => 'General',
            'slug' => 'general',
            'is_private' => false,
            'member_count' => 0,
        ]);

        $headers = $this->headersForUser($member);

        $this->postJson('/api/communities/general/join', [], $headers)
            ->assertOk()
            ->assertJsonPath('data.joined', true);

        $this->postJson('/api/communities/general/join', [], $headers)
            ->assertOk()
            ->assertJsonPath('data.joined', false);

        $this->assertDatabaseCount('community_memberships', 1);
        $this->assertDatabaseHas('communities', [
            'id' => $community->id,
            'member_count' => 1,
        ]);
    }

    private function headersForUser(User $user): array
    {
        $token = Str::random(60);

        $user->forceFill([
            'api_token' => hash('sha256', $token),
            'api_token_expires_at' => now()->addHour(),
        ])->save();

        return [
            'Authorization' => 'Bearer '.$token,
        ];
    }
}
