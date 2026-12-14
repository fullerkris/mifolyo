<?php

namespace Tests\Feature;

use App\Services\ForumApi;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContributorPageTest extends TestCase
{
    private const ROW = [
        'kind' => 'reply', 'id' => 6, 'post_id' => 9, 'title' => 'Garden notes',
        'date' => '2026-12-02', 'excerpt' => 'Canary <em>example</em>',
        'community' => ['slug' => 'gardening', 'name' => 'Gardening', 'is_private' => false],
    ];

    private const PAGE = [
        'username' => 'river', 'viewer_id' => null, 'current_page' => 2, 'last_page' => 2,
        'total' => 13, 'data' => [self::ROW],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.forum.base_url' => 'http://forum.test']);
        Http::preventStrayRequests();
    }

    public function test_profile_anchors_the_actual_reply_and_preserves_only_the_page_on_return(): void
    {
        Http::fake(['forum.test/api/contributors/river*' => Http::response(self::PAGE)]);
        $this->get('/contributors/river?page=2&extra=discard')->assertOk()
            ->assertSee('13 contributions visible to you')->assertSee('Page 2 of 2')
            ->assertSee('Canary <em>example</em>')->assertDontSee('<em>example</em>', false)
            ->assertSee('/threads/9?from=%2Fcontributors%2Friver%3Fpage%3D2#comment-6', false)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('/contributors/river?page=2', ForumApi::returnTo('/contributors/river?page=2&extra=discard'));
        $this->assertSame('/', ForumApi::returnTo('/contributors/river/other'));
        $this->get('/contributors/river?page=-1')->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_never_render_mismatched_viewers_profiles_totals_or_unsafe_rows(): void
    {
        $bad = [['username' => 'forest'], ['viewer_id' => 4], ['total' => 14], ['current_page' => 1]];
        foreach ([['community' => ['is_private' => true]], ['community' => ['slug' => '../other']],
            ['kind' => 'post'], ['post_id' => -1], ['is_removed' => true], ['author_deleted_at' => '2026-12-02']] as $row) {
            $bad[] = ['data' => [array_replace_recursive(self::ROW, $row)]];
        }
        $sequence = Http::sequence();
        foreach ($bad as $override) {
            $sequence->push($override + self::PAGE);
        }
        $sequence->push(['message' => 'Canary'], 404);
        Http::fake(['forum.test/api/contributors/river*' => $sequence]);
        foreach ($bad as $ignored) {
            $this->get('/contributors/river?page=2')->assertServiceUnavailable()->assertDontSee('Canary');
        }
        $this->get('/contributors/river')->assertNotFound()->assertDontSee('Canary')->assertSee('No contributions are visible');
    }
}
