<?php

namespace Tests\Feature;

use App\Models\Community;
use App\Models\User;
use App\Services\CommunityTheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommunityThemeTest extends TestCase
{
    use RefreshDatabase;

    private const BOARD = '/api/communities/workshop';

    private const EDIT = self::BOARD.'/appearance';

    private Community $board;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->board = Community::create(['owner_user_id' => $this->owner->id, 'slug' => 'workshop', 'name' => 'Workshop']);
        $this->board->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->asUser($this->owner);
    }

    private function asUser(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $token = Str::random(32);
        $user->forceFill(['api_token' => hash('sha256', $token), 'api_token_expires_at' => now()->addDay()])->save();
        $this->withToken($token);
    }

    public function test_draft_never_leaks_and_publish_and_restore_are_revision_checked_and_scoped(): void
    {
        $this->getJson(self::EDIT)->assertOk()->assertJsonPath('data.revision', 0)->assertJsonPath('data.draft.preset', 'forum');
        $design = ['revision' => 0, 'action' => 'save', 'html' => '<h2 class="lead">Hello {{name}}</h2>',
            'css' => '.lead { color: #104040; padding: 12px; }'] + CommunityTheme::preset('journal');
        $this->putJson(self::EDIT, $design)->assertOk()->assertJsonPath('data.revision', 1);
        $this->getJson(self::BOARD)->assertJsonPath('data.theme', null)->assertDontSee('Hello');
        $this->getJson(self::EDIT)->assertJsonPath('data.preview.panel.0.styles.color', '#104040');
        $this->putJson(self::EDIT, ['revision' => 0, 'action' => 'publish'])->assertConflict();
        $this->putJson(self::EDIT, ['revision' => 1, 'action' => 'publish', 'html' => 'Discard'])->assertOk();
        $this->getJson(self::BOARD)->assertJsonPath('data.theme.panel.1.text', 'Hello {{name}}')
            ->assertJsonMissingPath('data.theme.html')->assertJsonMissingPath('data.theme.css')->assertDontSee('Discard');
        $this->putJson(self::EDIT, ['revision' => 2, 'action' => 'preset', 'preset' => 'magazine'])->assertOk();
        $this->getJson(self::BOARD)->assertJsonPath('data.theme.preset', 'journal');
        $this->putJson(self::EDIT, ['revision' => 3, 'action' => 'publish'])->assertOk();
        $this->getJson(self::BOARD)->assertJsonPath('data.theme.preset', 'magazine');
        $this->putJson(self::EDIT, ['revision' => 4, 'action' => 'restore', 'version' => 3])->assertConflict();
        $this->putJson(self::EDIT, ['revision' => 4, 'action' => 'restore', 'version' => 2])->assertOk();
        $this->getJson(self::EDIT)->assertJsonCount(3, 'data.history')->assertJsonPath('data.revision', 5);
        $this->getJson(self::BOARD)->assertJsonPath('data.theme.preset', 'journal');
        $this->putJson(self::EDIT, ['revision' => 5, 'html' => '<p>Confidential draft</p>'] + $design)->assertOk();
        $mod = User::factory()->create();
        $this->board->memberships()->create(['user_id' => $mod->id, 'role' => 'moderator']);
        $this->asUser($mod);
        $this->getJson(self::EDIT)->assertForbidden();
        $this->putJson(self::EDIT, ['revision' => 6, 'action' => 'publish'])->assertForbidden();
        $this->getJson(self::BOARD)->assertSee('Hello')->assertDontSee('Confidential draft');
        $this->getJson('/api/communities')->assertDontSee('Confidential draft');
    }

    public function test_an_unsupported_publication_keeps_the_board_and_owner_restore_path_available(): void
    {
        $this->putJson(self::EDIT, ['revision' => 0, 'action' => 'preset', 'preset' => 'journal'])->assertOk();
        $this->putJson(self::EDIT, ['revision' => 1, 'action' => 'publish'])->assertOk();
        DB::table('community_themes')->insert([
            'community_id' => $this->board->id, 'revision' => 3, 'published' => true, 'created_at' => now(),
            'design' => json_encode(['html' => '<obsolete>Old template</obsolete>'] + CommunityTheme::preset('forum')),
        ]);
        $this->getJson(self::BOARD)->assertOk()->assertJsonPath('data.theme', null)->assertDontSee('Old template');
        $this->getJson(self::EDIT)->assertOk()->assertJsonPath('data.fallback', true)->assertJsonPath('data.revision', 3)
            ->assertJsonCount(2, 'data.history')->assertDontSee('Old template');
        $this->putJson(self::EDIT, ['revision' => 3, 'action' => 'restore', 'version' => 3])->assertConflict();
        $this->putJson(self::EDIT, ['revision' => 3, 'action' => 'restore', 'version' => 2])->assertOk();
        $this->getJson(self::BOARD)->assertJsonPath('data.theme.preset', 'journal');
    }

    public function test_panel_is_a_closed_language_and_core_navigation_widgets_are_mandatory(): void
    {
        $design = ['revision' => 0, 'action' => 'save'] + CommunityTheme::preset('forum');
        foreach ([
            ['html' => '<script>bad()</script>'], ['html' => '<img src="https://example.test/">'],
            ['html' => '<p onclick="go()">Text</p>'], ['html' => '<h2>{{email}}</h2>'], ['html' => '<p></div>'],
            ['html' => '<li>Stray item</li>'], ['html' => '<ul><p>Invalid list</p></ul>'],
            ['css' => 'body { color: #112233; }'], ['css' => 'p { position: fixed; }'], ['css' => 'p { display: none; }'],
            ['css' => 'h2 { background-color: url(https://example.test); }'], ['css' => 'h2 { color: #eeeeee; }'],
            ['css' => '.item { padding: 20px; } @import "fonts.css";'], ['css' => 'h2 { color: #441122; } </style>'],
            ['layout' => [[], [], []]], ['layout' => [['about', 'resources'], ['spheres'], ['about']]],
        ] as $bad) {
            $this->putJson(self::EDIT, $bad + $design)->assertUnprocessable();
        }
        $this->assertDatabaseCount('community_themes', 0);
        foreach (array_keys(CommunityTheme::PRESETS) as $revision => $preset) {
            $this->putJson(self::EDIT, ['revision' => $revision, 'action' => 'preset', 'preset' => $preset])->assertOk();
            $this->getJson(self::EDIT)->assertJsonPath('data.preview.preset', $preset);
        }
        $this->assertDatabaseCount('community_themes', 1);
    }
}
