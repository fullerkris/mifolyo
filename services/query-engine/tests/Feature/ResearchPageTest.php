<?php

namespace Tests\Feature;

use App\Services\ForumApi;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ResearchPageTest extends TestCase
{
    private function reader(array $responses): void
    {
        config(['services.forum.base_url' => 'http://forum.test']);
        Http::preventStrayRequests();
        $user = ['id' => 5, 'username' => 'reader'];
        $this->withSession(['forum' => ['token' => Crypt::encryptString('test'), 'user' => $user]]);
        Http::fake($responses + [
            'forum.test/api/auth/me' => Http::response(['data' => $user]),
            'forum.test/api/navigators' => Http::response(['data' => [['id' => 8, 'name' => 'Weather', 'sources_count' => 1]]]),
        ]);
    }

    private function catalog(): array
    {
        return ['data' => ['viewer_id' => 5, 'navigator_id' => 8, 'sources' => [[
            'id' => 2, 'revision' => 3, 'collection' => 'Private folder', 'reviewed' => true,
            'reference' => ['title' => 'Weather {kit} & [[Notes]]', 'authors' => 'Smith, Ada; Jones, Sam',
                'published' => '2026-01-09', 'publisher' => 'Earth', 'accessed' => '2026-12-14',
                'doi' => '10.1234/weather', 'source_url' => 'https://example.test/b#section'],
        ]]]];
    }

    public function test_export_contains_only_selected_reviewed_references_and_safe_formatting(): void
    {
        $this->reader(['forum.test/api/navigators/8/citations' => Http::response($this->catalog())]);
        $this->get('/navigators/8/citations')->assertOk()->assertSee('Smith, A., &amp; Jones, S. (2026, January 9)', false);
        $export = ['sources' => [2], 'user_id' => 5, 'style' => 'mla'];
        foreach (['txt' => 'Smith, Ada and Sam Jones.', 'bib' => 'Weather \\{kit\\} \\&', 'md' => '\\[\\[Notes\\]\\]', 'ris' => "AU  - Smith, Ada\nAU  - Jones, Sam"] as $format => $needle) {
            $file = $this->post('/navigators/8/export', $export + ['format' => $format])->assertDownload("references.$format")
                ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertDontSee('Private folder')->assertSee($needle, false);
            if ($format === 'ris' || $format === 'md') {
                $file->assertSee('https://example.test/b#section');
            }
        }
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->data() === ['sources' => [2]]);
        $this->post('/navigators/8/export?sources[]=2&style=apa&format=md', ['user_id' => 5])->assertUnprocessable();
        $this->post('/navigators/8/export', ['format' => 'md', 'sources' => [3]] + $export)->assertStatus(503);
    }

    public function test_unsafe_library_fields_wrong_workspace_and_stale_sessions_fail_closed(): void
    {
        $foreign = $dirty = $this->catalog();
        $foreign['data']['navigator_id'] = 9;
        $dirty['data']['sources'][0]['reference']['note'] = 'Private';
        $this->reader([
            'forum.test/api/navigators/8/citations' => Http::sequence()->push($foreign)->push($dirty),
            'forum.test/api/libraries/3' => Http::response(['data' => ['id' => 3, 'title' => 'Private', 'viewer_id' => 6]]),
        ]);
        foreach (['/navigators/8/citations', '/navigators/8/citations', '/libraries/3'] as $path) {
            $this->get($path)->assertStatus(503)->assertDontSee('Weather {kit}')->assertSessionMissing('forum.navigator_id');
        }
        $this->put('/navigators/8/share', ['user_id' => 7])->assertConflict()->assertSessionMissing('_old_input');
        $this->post('/libraries/3', ['user_id' => 7, 'action' => 'delete'])->assertConflict();
        $this->assertSame('/', ForumApi::returnTo('/navigators/8/map?focus=private'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PUT' || ($r->method() === 'POST' && str_contains($r->url(), '/libraries')));
    }

    public function test_expired_library_action_returns_to_the_directory_without_replaying_the_form(): void
    {
        Http::preventStrayRequests();
        $this->post('/libraries/3', ['user_id' => 7, 'action' => 'invite', 'username' => 'private-reader'])
            ->assertRedirect('/sign-in?return_to=%2Flibraries')->assertSessionMissing('_old_input');
        Http::assertNothingSent();
    }

    public function test_unreviewed_citations_and_misdirected_sharing_previews_are_not_delivered(): void
    {
        $catalog = $this->catalog();
        $catalog['data']['sources'][0]['reviewed'] = false;
        $this->reader([
            'forum.test/api/navigators/8/citations' => Http::response($catalog),
            'forum.test/api/navigators/8/sharing' => Http::response(['data' => [
                'viewer_id' => 5, 'navigator_id' => 8, 'preview' => str_repeat('a', 64),
                'references' => [$catalog['data']['sources'][0]['reference']],
                'library' => ['title' => 'Guide', 'owner' => 'reader', 'mine' => true, 'audience' => 'community',
                    'community' => ['id' => 22, 'name' => 'Other audience', 'slug' => 'other']],
            ]]),
        ]);
        $selection = ['user_id' => 5, 'sources' => [2]];
        $this->post('/navigators/8/export', $selection + ['format' => 'ris', 'style' => 'apa'])
            ->assertUnprocessable()->assertHeaderMissing('Content-Disposition')->assertDontSee('Weather {kit}');
        $this->post('/navigators/8/share', $selection + ['title' => 'Guide', 'destination' => 'community:23'])
            ->assertServiceUnavailable()->assertDontSee('Other audience')->assertDontSee('Weather {kit}');
    }
}
