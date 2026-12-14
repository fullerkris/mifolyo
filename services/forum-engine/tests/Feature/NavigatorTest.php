<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NavigatorTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = [
        'source_url' => 'https://EXAMPLE.test:443/benchmarks?a=1&b=2#results',
        'title' => 'Power measurements',
        'collection' => 'Hardware',
        'note' => 'Compare wall power at 80% load.',
    ];

    private function reader(): User
    {
        return User::factory()->create([
            'api_token' => hash('sha256', Str::random(32)),
            'api_token_expires_at' => now()->addDay(),
        ]);
    }

    private function signIn(User $reader): void
    {
        $token = Str::random(32);
        $reader->forceFill(['api_token' => hash('sha256', $token)])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token);
    }

    public function test_same_source_has_independent_notes_and_canonical_repeats_do_not_overwrite_them(): void
    {
        $this->signIn($this->reader());
        $one = $this->postJson('/api/navigator-sources', ['name' => 'Research'] + self::SOURCE)
            ->assertCreated()->assertJsonPath('data.created', true)->json('data');
        $two = $this->postJson('/api/navigators', ['name' => 'Work'])->assertCreated()->json('data.id');
        $this->postJson('/api/navigator-sources', ['navigator_id' => $two, 'note' => 'Procurement'] + self::SOURCE)
            ->assertCreated();
        $id = $one['navigator_id'];
        $this->postJson('/api/navigator-sources', [
            'navigator_id' => $id, 'source_url' => 'https://example.test/benchmarks?a=1&b=2#different', 'note' => 'replacement',
        ] + self::SOURCE)->assertOk()->assertJsonPath('data.created', false)->assertJsonPath('data.id', $one['id']);
        $this->getJson('/api/navigators')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.0.sources_count', 1)->assertJsonPath('data.1.sources_count', 1)
            ->assertDontSee('Procurement')->assertDontSee('wall power');
        $this->postJson("/api/navigators/$id/search", ['scope' => 'notes', 'q' => 'WALL POWER'])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.sources.0.source_url', self::SOURCE['source_url'])
            ->assertJsonPath('data.sources.0.note', self::SOURCE['note']);
        foreach ([
            [$two, 'all', 'wall power'], [$id, 'notes', 'Procurement'], [$id, 'sources', 'wall power'],
            [$id, 'notes', 'measurements'], [$two, 'all', '%'], [$two, 'all', '_'],
        ] as [$workspace, $scope, $q]) {
            $this->postJson("/api/navigators/$workspace/search", compact('scope', 'q'))
                ->assertOk()->assertJsonPath('data.total', 0);
        }
        $this->postJson("/api/navigators/$id/search", ['scope' => 'sources', 'q' => 'Hardware'])
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->assertDatabaseCount('posts', 0);
        $this->assertDatabaseCount('community_memberships', 0);
    }

    public function test_pagination_and_empty_note_filters_are_local_to_each_navigator(): void
    {
        $this->signIn($this->reader());
        $id = $this->postJson('/api/navigators', ['name' => 'Library'])->assertCreated()->json('data.id');
        foreach (range(1, 13) as $number) {
            $this->postJson('/api/navigator-sources', [
                'navigator_id' => $id, 'source_url' => "https://example.test/books/$number",
                'title' => "Book $number", 'note' => $number === 1 ? 'First book' : null,
            ])->assertCreated();
        }
        $this->postJson('/api/navigator-sources', ['name' => 'Separate project', 'title' => 'Book 14'] + self::SOURCE)
            ->assertCreated();
        $path = "/api/navigators/$id/search";
        $this->postJson($path, ['q' => 'Book'])->assertOk()->assertJsonPath('data.total', 13)
            ->assertJsonPath('data.last_page', 2)->assertJsonCount(12, 'data.sources')->assertJsonPath('data.sources.0.title', 'Book 13');
        $this->postJson($path, ['q' => 'Book', 'page' => 2])->assertJsonCount(1, 'data.sources')
            ->assertJsonPath('data.sources.0.title', 'Book 1');
        $this->postJson($path, ['scope' => 'notes'])->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.sources.0.note', 'First book');
    }

    public function test_access_is_scoped_to_owner_and_parent_and_revoked_with_the_account(): void
    {
        $this->getJson('/api/navigators')->assertUnauthorized();
        $owner = $this->reader();
        $this->signIn($owner);
        $item = $this->postJson('/api/navigator-sources', ['name' => 'Research'] + self::SOURCE)->assertCreated()->json('data');
        $id = $item['navigator_id'];
        $url = "/api/navigators/$id";
        $other = $this->reader();
        $this->signIn($other);
        $this->getJson('/api/navigators')->assertJsonCount(0, 'data');
        $this->postJson("$url/search", ['q' => 'wall power'])->assertNotFound();
        $this->postJson('/api/navigator-sources', ['navigator_id' => $id] + self::SOURCE)->assertNotFound();
        $this->putJson($url, ['name' => 'Other'])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $own = $this->postJson('/api/navigators', ['name' => 'Research'])->assertCreated()->json('data.id');
        foreach ([$id, $own] as $parent) {
            $path = "/api/navigators/$parent/sources/".$item['id'];
            $this->putJson($path, ['revision' => 1, 'title' => 'Changed'])->assertNotFound();
            $this->deleteJson($path, ['revision' => 1])->assertNotFound();
        }
        $this->assertDatabaseCount('navigator_sources', 1);
        $this->signIn($owner);
        $this->deleteJson('/api/auth/account', ['password' => 'password', 'confirmation' => true])->assertOk();
        $this->assertDatabaseCount('navigator_sources', 0);
        $this->assertDatabaseCount('navigators', 1);
        $this->assertDatabaseHas('navigators', ['id' => $own, 'user_id' => $other->id]);
        $this->signIn($other);
        $this->travel(2)->days();
        $this->postJson("/api/navigators/$own/search")->assertUnauthorized();
    }

    public function test_invalid_saves_do_not_create_workspaces_and_names_are_unique_per_owner(): void
    {
        $this->signIn($this->reader());
        foreach ([
            ['name' => 'Bad', 'source_url' => 'javascript:alert(1)'], ['name' => 'Bad', 'note' => str_repeat('A', 5001)],
            ['name' => 'Bad', 'source_url' => 'https://secret@example.test'], [], ['name' => 'Bad', 'navigator_id' => 1],
        ] as $invalid) {
            $this->postJson('/api/navigator-sources', $invalid + self::SOURCE)->assertUnprocessable();
        }
        $this->assertDatabaseCount('navigators', 0);
        $id = $this->postJson('/api/navigators', ['name' => 'Tech   research'])->assertCreated()
            ->assertJsonPath('data.name', 'Tech research')->json('data.id');
        $this->postJson('/api/navigators', ['name' => 'TECH Research'])->assertUnprocessable();
        $this->putJson("/api/navigators/$id", ['name' => 'ARM'])->assertOk()->assertJsonPath('data.name', 'ARM');
        $this->postJson("/api/navigators/$id/search", ['scope' => 'web'])->assertUnprocessable();
    }

    public function test_stale_edits_and_deletes_cannot_replace_newer_research(): void
    {
        $this->signIn($this->reader());
        $item = $this->postJson('/api/navigator-sources', ['name' => 'Research'] + self::SOURCE)->assertCreated()->json('data');
        $workspace = '/api/navigators/'.$item['navigator_id'];
        $url = $workspace.'/sources/'.$item['id'];
        $this->deleteJson($workspace)->assertConflict();
        $this->putJson($url, ['revision' => 1, 'title' => 'Updated', 'note' => 'My revision', 'collection' => null])
            ->assertOk()->assertJsonPath('data.revision', 2);
        $this->putJson($url, ['revision' => 1, 'title' => 'Lost update'])->assertConflict();
        $this->deleteJson($url, ['revision' => 1])->assertConflict();
        $this->postJson("$workspace/search")->assertJsonPath('data.sources.0.note', 'My revision')
            ->assertJsonPath('data.sources.0.collection', null);
        $this->deleteJson($url, ['revision' => 2])->assertOk();
        $this->deleteJson($workspace)->assertOk();
        $this->getJson('/api/navigators')->assertJsonCount(0, 'data');
    }

    public function test_highlights_questions_and_review_filters_are_searchable_only_in_their_own_project(): void
    {
        $reader = $this->reader();
        $this->signIn($reader);
        $one = $this->postJson('/api/navigator-sources', [
            'name' => 'ARM', 'review_status' => 'needs_verification', 'passage' => 'Idle draw: 5 watts',
            'accessed_on' => '2026-12-08',
        ] + self::SOURCE)->assertCreated()->json('data');
        $two = $this->postJson('/api/navigator-sources', ['name' => 'Work', 'collection' => 'Business'] + self::SOURCE)
            ->assertCreated()->json('data');
        $this->getJson('/api/navigators')->assertJsonPath('data.0.collections', ['Hardware'])->assertJsonPath('data.1.collections', ['Business']);
        $workspace = '/api/navigators/'.$one['navigator_id'];
        $other = '/api/navigators/'.$two['navigator_id'];
        $source = $workspace.'/sources/'.$one['id'];
        $entry = ['revision' => 1, 'accessed_on' => '2026-12-10', 'passage' => 'Load: 12 watts',
            'commentary' => 'Inconsistent hardware', 'question' => 'Which adapter?'];
        $this->postJson("$source/annotations", ['revision' => 1, 'accessed_on' => '2026-12-10'])->assertUnprocessable();
        $id = $this->postJson("$source/annotations", $entry)->assertCreated()->assertJsonPath('data.revision', 2)->json('data.id');
        $this->deleteJson($source, ['revision' => 1])->assertConflict();
        $this->postJson("$workspace/search", ['scope' => 'highlights', 'q' => 'IDLE', 'collection' => 'Hardware', 'review_status' => 'needs_verification'])
            ->assertJsonPath('data.total', 1)->assertJsonCount(1, 'data.sources.0.annotations')
            ->assertJsonPath('data.sources.0.annotations.0.accessed_on', '2026-12-08');
        $this->postJson("$workspace/search", ['scope' => 'highlights'])->assertJsonCount(2, 'data.sources.0.annotations')
            ->assertJsonPath('data.sources.0.annotations.0.accessed_on', '2026-12-10');
        foreach ([
            ['scope' => 'questions', 'q' => 'adapter'], ['scope' => 'notes', 'q' => 'inconsistent'],
            ['scope' => 'all', 'q' => '12 watts'], ['scope' => 'highlights', 'q' => 'watts'],
        ] as $filters) {
            $this->postJson("$workspace/search", $filters)->assertJsonPath('data.total', 1);
            $this->postJson("$other/search", $filters)->assertJsonPath('data.total', 0);
        }
        foreach ([['review_status' => 'reviewing'], ['collection' => 'Business'], ['scope' => 'sources']] as $filter) {
            $this->postJson("$workspace/search", $filter + ['q' => 'watts'])->assertJsonPath('data.total', 0);
        }
        $this->putJson("$source/annotations/$id", ['resolved' => true, 'revision' => 2] + $entry)->assertOk();
        $this->postJson("$workspace/search", ['scope' => 'questions'])->assertJsonPath('data.total', 0);
        $this->deleteJson("$other/sources/{$two['id']}/annotations/$id", ['revision' => 1])->assertNotFound();
        $this->signIn($this->reader());
        $this->postJson("$source/annotations", $entry)->assertNotFound();
        $this->deleteJson("$source/annotations/$id", ['revision' => 3])->assertNotFound();
        $this->signIn($reader);
        $this->deleteJson("$source/annotations/$id", ['revision' => 2])->assertConflict();
        $this->deleteJson("$source/annotations/$id", ['revision' => 3])->assertOk();
        $this->assertDatabaseCount('navigator_annotations', 1);
        $this->deleteJson($source, ['revision' => 4])->assertOk();
        $this->assertDatabaseCount('navigator_annotations', 0);
    }

    public function test_open_questions_exclude_resolved_siblings_and_review_changes_do_not_affect_other_copies(): void
    {
        $this->signIn($this->reader());
        $first = $this->postJson('/api/navigator-sources', ['name' => 'ARM'] + self::SOURCE)->assertCreated()->json('data');
        $second = $this->postJson('/api/navigator-sources', ['name' => 'Work'] + self::SOURCE)->assertCreated()->json('data');
        $workspace = '/api/navigators/'.$first['navigator_id'];
        $source = $workspace.'/sources/'.$first['id'];
        $this->postJson("$source/annotations", ['revision' => 1, 'question' => 'What load?', 'resolved' => true, 'accessed_on' => '2026-12-01'])
            ->assertCreated();
        $this->postJson("$source/annotations", ['revision' => 2, 'question' => 'Which firmware?', 'accessed_on' => '2026-12-02'])
            ->assertCreated();
        $this->putJson($source, ['revision' => 3, 'title' => 'Benchmarks', 'review_status' => 'conflicting'])->assertOk();
        $this->postJson("$workspace/search", ['scope' => 'questions', 'review_status' => 'conflicting'])
            ->assertJsonCount(1, 'data.sources.0.annotations')->assertSee('Which firmware?')->assertDontSee('What load?');
        $this->postJson("$workspace/search", ['scope' => 'all'])->assertJsonCount(2, 'data.sources.0.annotations');
        $this->postJson('/api/navigators/'.$second['navigator_id'].'/search')->assertJsonPath('data.sources.0.review_status', 'unread')
            ->assertJsonCount(0, 'data.sources.0.annotations');
    }

    public function test_saved_queries_retain_scope_and_filters_and_cannot_be_moved_across_accounts(): void
    {
        $owner = $this->reader();
        $this->signIn($owner);
        $filters = ['q' => 'wall power', 'scope' => 'notes', 'collection' => 'Hardware', 'review_status' => 'relevant'];
        $result = $this->postJson('/api/navigator-searches', ['name' => 'ARM', 'label' => 'Power'] + $filters)
            ->assertCreated()->json('data');
        $workspace = '/api/navigators/'.$result['navigator_id'];
        $target = ['navigator_id' => $result['navigator_id']];
        $path = $workspace.'/searches/'.$result['id'];
        $this->postJson('/api/navigator-searches', $target + ['label' => 'POWER'] + $filters)->assertUnprocessable();
        $this->postJson('/api/navigator-searches', $target + ['label' => 'Web', 'scope' => 'exact'] + $filters)->assertUnprocessable();
        $this->postJson('/api/navigator-searches', $target + ['label' => 'Web', 'scope' => 'web', 'q' => 'ARM'])->assertCreated();
        $this->putJson($path, ['label' => 'Wall power', 'scope' => 'web'])->assertOk();
        $this->postJson("$workspace/search")->assertJsonCount(2, 'data.searches')->assertJsonPath('data.searches.1.label', 'Wall power')
            ->assertJsonFragment($filters);
        $this->deleteJson($workspace)->assertConflict();
        $this->signIn($this->reader());
        $this->putJson($path, ['label' => 'Other'])->assertNotFound();
        $this->deleteJson($path)->assertNotFound();
        $this->signIn($owner);
        $this->deleteJson($path)->assertOk();
        $this->deleteJson('/api/auth/account', ['password' => 'password', 'confirmation' => true])->assertOk();
        $this->assertDatabaseCount('navigator_searches', 0);
    }

    public function test_bookmarks_recheck_discussion_access_and_can_be_removed_after_membership_ends(): void
    {
        $owner = $this->reader();
        $reader = $this->reader();
        $this->signIn($reader);
        $community = Community::create(['owner_user_id' => $owner->id, 'slug' => 'research', 'name' => 'Research', 'is_private' => true]);
        $post = Post::create(['community_id' => $community->id, 'author_user_id' => $owner->id, 'title' => 'Private thread',
            'slug' => 'private-thread', 'body' => 'Not copied', 'content_type' => 'text', 'published_at' => now()]);
        $target = ['name' => 'Library', 'post_id' => $post->id];
        $this->postJson('/api/navigator-discussions', $target)->assertNotFound();
        $this->assertDatabaseCount('navigators', 0);
        $member = $community->memberships()->create(['user_id' => $reader->id, 'role' => 'member']);
        $bookmark = $this->postJson('/api/navigator-discussions', $target)->assertCreated()->json('data');
        $workspace = '/api/navigators/'.$bookmark['navigator_id'];
        $this->postJson('/api/navigator-discussions', ['post_id' => $post->id, 'navigator_id' => $bookmark['navigator_id']])
            ->assertOk()->assertJsonPath('data.created', false);
        $this->postJson("$workspace/search")->assertJsonCount(1, 'data.discussions')
            ->assertJsonPath('data.discussions.0.title', 'Private thread')->assertDontSee('Not copied');
        $member->delete();
        $this->postJson("$workspace/search")->assertJsonPath('data.discussions.0.post_id', null)->assertDontSee('Private thread');
        $this->deleteJson($workspace)->assertConflict();
        $this->deleteJson($workspace.'/discussions/'.$bookmark['id'])->assertOk();
        $this->deleteJson($workspace)->assertOk();
    }
}
