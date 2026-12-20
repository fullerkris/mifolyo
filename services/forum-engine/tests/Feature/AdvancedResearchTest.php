<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdvancedResearchTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $reader;

    private int $nav;

    private int $source;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->reader = User::factory()->create();
        $this->loginAs($this->owner);
        $saved = $this->postJson('/api/navigator-sources', [
            'name' => 'Unpublished notebook', 'title' => 'Personal heading 978-0-306-40615-7', 'note' => 'Secret note',
            'passage' => 'Secret quote', 'collection' => 'Private collection', 'source_url' => 'https://doi.org/10.1000/abc#test',
        ])->assertCreated()->json('data');
        $this->nav = $saved['navigator_id'];
        $this->source = $saved['id'];
        $this->base = '/api/navigators/'.$this->nav;
    }

    private function loginAs(?User $user): void
    {
        $this->app['auth']->forgetGuards();
        if (! $user) {
            $this->withoutToken();

            return;
        }
        $token = Str::random(32);
        $user->forceFill(['api_token' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        $this->withToken($token);
    }

    private function review(): void
    {
        $this->putJson("$this->base/sources/$this->source/citation", [
            'title' => 'Published title', 'authors' => 'Smith, Ada', 'published' => '2024', 'revision' => 1,
            'isbn' => '978-0-306-40615-7', 'doi' => 'https://doi.org/10.1000/abc', 'note' => 'Secret note',
        ])->assertOk()->assertJsonPath('data.revision', 2);
    }

    private function share(string $audience, array $extra = []): int
    {
        $input = ['sources' => [$this->source], 'title' => 'Weather collection', 'audience' => $audience] + $extra;
        $preview = $this->postJson("$this->base/sharing", $input)->assertOk()
            ->assertDontSee('Secret')->assertDontSee('Private collection')->assertDontSee('Personal heading')->json('data.preview');

        return $this->putJson("$this->base/sharing", $input + ['preview' => $preview])->assertOk()->json('data.id');
    }

    public function test_identifiers_require_review_and_stale_or_foreign_edits_cannot_replace_metadata(): void
    {
        $this->postJson("$this->base/citations")->assertJsonPath('data.sources.0.reviewed', false)
            ->assertJsonPath('data.sources.0.reference.doi', '10.1000/abc')->assertJsonPath('data.sources.0.reference.isbn', '9780306406157');
        $this->postJson("$this->base/sharing", ['title' => 'Lab', 'audience' => 'public', 'sources' => [$this->source]])->assertUnprocessable();
        $path = "$this->base/sources/$this->source/citation";
        $fields = ['revision' => 1, 'title' => 'Updated'];
        foreach ([['isbn' => '9780306406151'], ['published' => '2026-02-29'], ['authors' => "Name\nER  -"], ['doi' => 'unverified']] as $bad) {
            $this->putJson($path, $bad + $fields)->assertUnprocessable();
        }
        $this->review();
        $this->putJson($path, $fields)->assertConflict();
        $this->deleteJson("$this->base/sources/$this->source", ['revision' => 1])->assertConflict();
        $this->postJson("$this->base/citations", ['collection' => 'Private collection'])->assertOk()
            ->assertJsonPath('data.sources.0.reviewed', true)->assertJsonPath('data.sources.0.reference.isbn', '9780306406157')
            ->assertJsonPath('data.sources.0.reference.doi', '10.1000/abc')->assertDontSee('Secret');
        $this->postJson("$this->base/citations", ['sources' => [$this->source, 999]])->assertNotFound();
        $this->loginAs($this->reader);
        $this->postJson("$this->base/citations")->assertNotFound();
        $this->putJson($path, $fields)->assertNotFound();
        $this->getJson("$this->base/map")->assertNotFound();
    }

    public function test_multiline_bookmarks_remain_private_and_have_an_editable_single_line_suggestion(): void
    {
        $title = "Field notes\nJanuary\u{2028}draft";
        $this->putJson("$this->base/sources/$this->source", ['revision' => 1, 'title' => $title])->assertOk();
        $this->postJson("$this->base/citations")->assertOk()->assertJsonPath('data.sources.0.reviewed', false)
            ->assertJsonPath('data.sources.0.reference.title', 'Field notes January draft');
        $this->assertDatabaseHas('navigator_sources', ['id' => $this->source, 'title' => $title, 'citation' => null]);
        $this->putJson("$this->base/sources/$this->source/citation", ['revision' => 2, 'title' => $title])->assertUnprocessable();
    }

    public function test_map_connections_follow_live_nodes_and_cannot_bridge_workspaces_or_leak_hidden_titles(): void
    {
        $other = $this->postJson('/api/navigator-sources', ['name' => 'Other', 'source_url' => 'https://example.test', 'title' => 'Other'])->json('data.id');
        $board = Community::create(['name' => 'Team', 'slug' => 'team', 'owner_user_id' => $this->reader->id, 'is_private' => true]);
        $board->memberships()->create(['user_id' => $this->owner->id, 'role' => 'member']);
        $post = $this->postJson('/api/threads', ['title' => 'Private workshop', 'community_slug' => 'team', 'source_url' => 'https://example.test/a'])
            ->assertCreated()->json('data.id');
        $bookmark = $this->postJson('/api/navigator-discussions', ['navigator_id' => $this->nav, 'post_id' => $post])
            ->assertCreated()->json('data.id');
        $annotation = $this->postJson("$this->base/sources/$this->source/annotations", ['question' => 'How?', 'commentary' => 'Test',
            'accessed_on' => '2026-12-14', 'revision' => 1])->assertCreated()->json('data.id');
        $edge = ['origin' => "question:$annotation", 'target' => "discussion:$bookmark", 'relation' => 'related', 'reason' => 'Hidden context'];
        $this->postJson("$this->base/links", ['target' => "source:$other"] + $edge)->assertNotFound();
        $this->postJson("$this->base/links", $edge)->assertOk();
        $this->postJson("$this->base/links", $edge)->assertConflict();
        $this->postJson("$this->base/links", ['origin' => "note:$this->source", 'target' => "question:$annotation", 'relation' => 'answers'])->assertOk();
        $this->getJson("$this->base/map")->assertJsonCount(2, 'data.links')->assertSee('Private workshop');
        $board->memberships()->where('user_id', $this->owner->id)->delete();
        $this->getJson("$this->base/map")->assertJsonCount(1, 'data.links')->assertDontSee('Private workshop')->assertDontSee('Hidden context');
        $this->deleteJson("$this->base/sources/$this->source/annotations/$annotation", ['revision' => 2])->assertOk();
        $this->assertDatabaseCount('research_links', 0);
    }

    public function test_public_copy_is_a_reviewed_snapshot_and_the_preview_cannot_be_retargeted(): void
    {
        $this->review();
        $input = ['sources' => [$this->source], 'title' => 'Guide', 'audience' => 'invite'];
        $preview = $this->postJson("$this->base/sharing", $input)->assertOk()->json('data.preview');
        $this->putJson("$this->base/sharing", ['audience' => 'public', 'preview' => $preview] + $input)->assertConflict();
        $id = $this->share('public');
        $path = "/api/libraries/$id";
        $this->putJson("$this->base/sources/$this->source/citation", ['revision' => 2, 'title' => 'Later draft'])->assertOk();
        $this->putJson("$this->base/sharing", ['preview' => $preview] + $input)->assertConflict();
        $this->loginAs(null);
        $this->getJson($path)->assertOk()->assertSee('Published title')->assertDontSee('Secret')->assertDontSee('Personal heading')
            ->assertDontSee('Private collection')->assertDontSee('Later draft')->assertDontSee('navigator_id')->assertDontSee('Unpublished');
        $this->loginAs($this->reader);
        $copy = $this->postJson($path, ['action' => 'copy', 'name' => 'My copy'])->assertOk()->json('data.navigator_id');
        $this->postJson("/api/navigators/$copy/search")->assertJsonPath('data.sources.0.note', null)->assertJsonCount(0, 'data.sources.0.annotations')
            ->assertJsonPath('data.sources.0.source_url', 'https://doi.org/10.1000/abc#test')->assertJsonPath('data.sources.0.watch_id', null);
        $this->postJson($path, ['action' => 'delete'])->assertForbidden();
        $this->loginAs($this->owner);
        $this->postJson($path, ['action' => 'delete'])->assertOk();
        $this->getJson($path)->assertNotFound();
        $this->assertDatabaseHas('navigator_sources', ['navigator_id' => $copy, 'title' => 'Published title']);
    }

    public function test_invited_reader_can_propose_only_after_acceptance_and_loses_access_on_revocation(): void
    {
        $this->review();
        $id = $this->share('invite');
        $path = "/api/libraries/$id";
        $this->postJson($path, ['action' => 'invite', 'username' => $this->reader->username])->assertOk();
        $this->loginAs($this->reader);
        $this->getJson('/api/libraries')->assertJsonCount(1, 'data.invitations')->assertJsonCount(0, 'data.libraries');
        $this->getJson($path)->assertNotFound();
        $this->postJson($path, ['action' => 'accept'])->assertOk();
        $this->getJson($path)->assertOk()->assertDontSee('Secret');
        $this->postJson($path, ['action' => 'copy', 'name' => 'No'])->assertForbidden();
        $item = $this->postJson('/api/navigator-sources', ['name' => 'Work', 'source_url' => 'https://example.test/b', 'title' => 'B'])->json('data');
        $base = '/api/navigators/'.$item['navigator_id'];
        $this->putJson($base.'/sources/'.$item['id'].'/citation', ['revision' => 1, 'title' => 'Suggested reference'])->assertOk();
        $data = ['library_id' => $id, 'sources' => [$item['id']]];
        $token = $this->postJson("$base/sharing", $data)->assertOk()->json('data.preview');
        $this->putJson("$base/sharing", $data + ['preview' => $token])->assertOk()->assertJsonPath('data.submitted', true);
        $this->getJson($path)->assertDontSee('Suggested reference');
        $this->loginAs($this->owner);
        $pending = $this->getJson($path)->assertJsonPath('data.references.1.approved', false)->json('data.references.1.id');
        $this->postJson($path, ['action' => 'approve', 'item' => $pending])->assertOk();
        $this->postJson($path, ['action' => 'revoke', 'username' => $this->reader->username])->assertOk();
        $this->loginAs($this->reader);
        $this->getJson($path)->assertNotFound();
        $this->putJson("$base/sharing", $data + ['preview' => $token])->assertNotFound();
    }

    public function test_community_library_checks_current_membership_on_every_read(): void
    {
        $this->review();
        $board = Community::create(['name' => 'Team', 'slug' => 'team', 'owner_user_id' => $this->owner->id]);
        $board->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $id = $this->share('community', ['community_id' => $board->id]);
        $this->loginAs($this->reader);
        $this->getJson('/api/communities/team')->assertDontSee('Weather collection');
        $this->getJson("/api/libraries/$id")->assertNotFound();
        $this->postJson('/api/communities/team/join')->assertOk();
        $this->getJson('/api/communities/team')->assertSee('Weather collection');
        $this->getJson("/api/libraries/$id")->assertOk();
        $this->deleteJson('/api/communities/team/membership')->assertOk();
        $this->getJson('/api/libraries')->assertDontSee('Weather collection');
        $this->getJson("/api/libraries/$id")->assertNotFound();
    }

    public function test_community_preview_cannot_change_boards_or_approve_a_former_members_suggestion(): void
    {
        $this->review();
        foreach (['team', 'club'] as $slug) {
            $board = Community::create(['name' => ucfirst($slug), 'slug' => $slug, 'owner_user_id' => $this->owner->id]);
            $board->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
            $ids[$slug] = $board->id;
        }
        $input = ['title' => 'Guide', 'audience' => 'community', 'community_id' => $ids['team'], 'sources' => [$this->source]];
        $preview = $this->postJson("$this->base/sharing", $input)->assertOk()
            ->assertJsonPath('data.library.community.id', $ids['team'])->json('data.preview');
        $this->putJson("$this->base/sharing", ['community_id' => $ids['club'], 'preview' => $preview] + $input)->assertConflict();
        $id = $this->putJson("$this->base/sharing", ['preview' => $preview] + $input)->assertOk()->json('data.id');
        $path = "/api/libraries/$id";

        $this->loginAs($this->reader);
        $this->postJson('/api/communities/team/join')->assertOk();
        $item = $this->postJson('/api/navigator-sources', ['name' => 'Notes', 'source_url' => 'https://example.test/article', 'title' => 'Draft'])
            ->assertCreated()->json('data');
        $base = '/api/navigators/'.$item['navigator_id'];
        $this->putJson($base.'/sources/'.$item['id'].'/citation', ['revision' => 1, 'title' => 'Suggested article'])->assertOk();
        $selection = ['library_id' => $id, 'sources' => [$item['id']]];
        $token = $this->postJson("$base/sharing", $selection)->assertOk()->json('data.preview');
        $this->putJson("$base/sharing", ['preview' => $token] + $selection)->assertOk()->assertJsonPath('data.submitted', true);
        $this->deleteJson('/api/communities/team/membership')->assertOk();
        $this->putJson("$base/sharing", ['preview' => $token] + $selection)->assertNotFound();

        $this->loginAs($this->owner);
        $pending = $this->getJson($path)->assertJsonPath('data.references.1.approved', false)->json('data.references.1.id');
        $this->postJson($path, ['action' => 'approve', 'item' => $pending])->assertConflict();
        $this->getJson($path)->assertJsonPath('data.references.1.approved', false);
        $this->postJson($path, ['action' => 'remove', 'item' => $pending])->assertOk();
    }
}
