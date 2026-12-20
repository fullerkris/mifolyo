<?php

use App\Http\Controllers\AccountSettingsController;
use App\Http\Controllers\AppearancePageController;
use App\Http\Controllers\BrowserForumController;
use App\Http\Controllers\CalendarPageController;
use App\Http\Controllers\CommunityPageController;
use App\Http\Controllers\ContributionController;
use App\Http\Controllers\ContributorPageController;
use App\Http\Controllers\DashboardPageController;
use App\Http\Controllers\DiscoveryPageController;
use App\Http\Controllers\ForumAccountController;
use App\Http\Controllers\LibraryPageController;
use App\Http\Controllers\ModerationPageController;
use App\Http\Controllers\NavigatorController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\PasswordRecoveryController;
use App\Http\Controllers\QuerySearchController;
use App\Http\Controllers\ResearchPageController;
use App\Http\Controllers\ThreadPageController;
use App\Http\Controllers\ThreadVoteController;
use App\Http\Controllers\TopicPageController;
use App\Http\Middleware\FuzzySearch;
use App\Http\Middleware\RequireForumAccount;
use App\Http\Middleware\StoreSearchTerm;
use App\Services\ForumApi;
use App\Support\PostTags;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

Route::get('/', function () {
    return view('home');
})->name('home');

Route::get('/guidelines', function (Request $request) {
    return view('guidelines', ['returnTo' => ForumApi::returnTo($request->query('return_to'))]);
})->name('guidelines');
Route::get('/topics', [TopicPageController::class, 'index'])->middleware('throttle:60,1,topic-read')->name('topics');

Route::get('/sign-in', [ForumAccountController::class, 'form'])->name('account.sign-in');
Route::post('/sign-in', [ForumAccountController::class, 'authenticate'])->middleware('throttle:10,1,forum-auth')->name('account.sign-in.submit');
Route::get('/register', [ForumAccountController::class, 'form'])->name('account.register');
Route::post('/register', [ForumAccountController::class, 'authenticate'])->middleware('throttle:10,1,forum-auth')->name('account.register.submit');
Route::post('/sign-out', [ForumAccountController::class, 'logout'])->name('account.sign-out');
Route::get('/onboarding', [OnboardingController::class, 'show'])->middleware('throttle:60,1,onboarding-read')->name('onboarding.show');
Route::post('/onboarding', [OnboardingController::class, 'update'])->middleware('throttle:30,1,onboarding-write')->name('onboarding.update');
Route::get('/forgot-password', [PasswordRecoveryController::class, 'requestForm'])->name('account.password.request');
Route::post('/forgot-password', [PasswordRecoveryController::class, 'send'])->middleware('throttle:5,1,account-recovery')->name('account.password.email');
Route::get('/reset-password', [PasswordRecoveryController::class, 'form'])->name('account.password.reset');
Route::post('/reset-password', [PasswordRecoveryController::class, 'reset'])->middleware('throttle:5,1,account-reset')->name('account.password.update');
Route::get('/account', [AccountSettingsController::class, 'show'])->name('account.show');
Route::put('/account/interests', [AccountSettingsController::class, 'interests'])->middleware('throttle:10,1,account-interests')->name('account.interests');
Route::delete('/account', [AccountSettingsController::class, 'destroy'])->middleware('throttle:5,1,account-delete')->name('account.destroy');
Route::middleware([RequireForumAccount::class, 'throttle:navigators'])->group(function () {
    Route::post('/libraries/{library}', [LibraryPageController::class, 'manage'])->whereNumber('library')->name('libraries.manage');
    Route::get('/inbox', [DashboardPageController::class, 'inbox'])->name('inbox.index');
    Route::put('/inbox/{item?}', [DashboardPageController::class, 'changeInbox'])->whereNumber('item')->name('inbox.update');
});
Route::get('/libraries', [LibraryPageController::class, 'index'])->middleware('throttle:navigators')->name('libraries.index');
Route::get('/libraries/{library}', [LibraryPageController::class, 'show'])->whereNumber('library')->middleware('throttle:navigators')->name('libraries.show');
Route::prefix('navigators')->name('navigators.')->middleware([RequireForumAccount::class, 'throttle:navigators'])->group(function () {
    Route::get('/', [NavigatorController::class, 'show'])->name('index');
    Route::match(['get', 'post'], '/{navigator}', [NavigatorController::class, 'show'])->whereNumber('navigator')->name('show');
    Route::post('/', [NavigatorController::class, 'store'])->name('store');
    foreach (['citations', 'map', 'sharing'] as $tab) {
        Route::match(['get', 'post'], '/{navigator}/'.$tab, [ResearchPageController::class, 'show'])->whereNumber('navigator')->name($tab);
    }
    Route::match(['put', 'delete'], '/{navigator}/sources/{source}/citation', [ResearchPageController::class, 'review'])
        ->whereNumber(['navigator', 'source'])->name('citation');
    Route::post('/{navigator}/export', [ResearchPageController::class, 'export'])->whereNumber('navigator')->name('export');
    Route::post('/{navigator}/links', [ResearchPageController::class, 'link'])->whereNumber('navigator')->name('links.store');
    Route::delete('/{navigator}/links/{link}', [ResearchPageController::class, 'link'])->whereNumber(['navigator', 'link'])->name('links.remove');
    Route::match(['post', 'put'], '/{navigator}/share', [LibraryPageController::class, 'share'])->whereNumber('navigator')->name('share');
    Route::match(['get', 'post'], '/{navigator}/dashboard', [DashboardPageController::class, 'show'])->whereNumber('navigator')->name('dashboard');
    Route::get('/{navigator}/customize', [DashboardPageController::class, 'show'])->whereNumber('navigator')->name('customize');
    Route::put('/{navigator}/dashboard', [DashboardPageController::class, 'update'])->whereNumber('navigator')->name('layout');
    Route::match(['get', 'post'], '/{navigator}/calendar', [DashboardPageController::class, 'show'])->whereNumber('navigator')->name('calendar');
    Route::post('/calendar', [DashboardPageController::class, 'select'])->name('calendar.add');
    Route::match(['put', 'delete'], '/{navigator}/calendar/{entry}', [DashboardPageController::class, 'select'])
        ->whereNumber(['navigator', 'entry'])->name('calendar.change');
    Route::match(['get', 'post'], '/{navigator}/watches', [DashboardPageController::class, 'show'])->whereNumber('navigator')->name('watches');
    Route::put('/{navigator}/watches', [DashboardPageController::class, 'changeWatch'])->whereNumber('navigator')->name('watch');
    Route::delete('/{navigator}/watches/{watch}', [DashboardPageController::class, 'changeWatch'])->whereNumber(['navigator', 'watch'])->name('unwatch');
    Route::match(['put', 'delete'], '/{navigator}', [NavigatorController::class, 'manage'])->whereNumber('navigator')->name('manage');
    Route::post('/prepare', [NavigatorController::class, 'prepare'])->name('prepare');
    Route::post('/sources', [NavigatorController::class, 'save'])->name('save');
    Route::match(['put', 'delete'], '/{navigator}/sources/{source}', [NavigatorController::class, 'changeSource'])
        ->whereNumber(['navigator', 'source'])->name('sources');
    Route::post('/{navigator}/sources/{source}/annotations', [NavigatorController::class, 'annotation'])
        ->whereNumber(['navigator', 'source'])->name('annotations.store');
    Route::match(['put', 'delete'], '/{navigator}/sources/{source}/annotations/{annotation}', [NavigatorController::class, 'annotation'])
        ->whereNumber(['navigator', 'source', 'annotation'])->name('annotations.manage');
    Route::post('/prepare-bookmark', [NavigatorController::class, 'prepareBookmark'])->name('prepare-bookmark');
    Route::post('/searches', [NavigatorController::class, 'bookmark'])->name('searches.store');
    Route::post('/discussions', [NavigatorController::class, 'bookmark'])->name('discussions.store');
    Route::match(['put', 'delete'], '/{navigator}/searches/{item}', [NavigatorController::class, 'manageBookmark'])
        ->whereNumber(['navigator', 'item'])->name('searches.manage');
    Route::delete('/{navigator}/discussions/{item}', [NavigatorController::class, 'manageBookmark'])
        ->whereNumber(['navigator', 'item'])->name('discussions.manage');
});
Route::middleware('throttle:communities')->group(function () {
    Route::pattern('slug', '[a-z0-9_-]{1,140}');
    Route::get('/forum', [DiscoveryPageController::class, 'index'])->name('forum.search');
    Route::get('/contributors/{username}', ContributorPageController::class)
        ->where('username', '[a-z0-9_-]{3,40}')->name('contributors.show');
    Route::get('/tags/{tag}', [DiscoveryPageController::class, 'index'])->name('tags.show');
    Route::match(['put', 'delete'], '/tags/{tag}', [DiscoveryPageController::class, 'follow'])
        ->middleware(RequireForumAccount::class)->name('tags.follow');
    Route::get('/communities', [CommunityPageController::class, 'index'])->name('communities.index');
    Route::get('/spheres/{sphere}', [CommunityPageController::class, 'index'])->where('sphere', '[a-z0-9_-]{1,140}')->name('spheres.show');
    Route::get('/communities/{slug}', [CommunityPageController::class, 'show'])->name('communities.show');
    Route::get('/communities/{slug}/calendar', [CalendarPageController::class, 'show'])->name('communities.calendar');
    Route::middleware(RequireForumAccount::class)->group(function () {
        Route::get('/communities/{slug}/appearance', [AppearancePageController::class, 'show'])->name('communities.appearance');
        Route::get('/communities/{slug}/appearance/preview', [CommunityPageController::class, 'show'])->name('communities.appearance.preview');
        Route::put('/communities/{slug}/appearance', [AppearancePageController::class, 'update'])->name('communities.appearance.update');
        Route::post('/communities', [CommunityPageController::class, 'create'])->name('communities.create');
        Route::post('/communities/compose', [CommunityPageController::class, 'discuss'])->name('communities.compose');
        Route::post('/communities/{slug}/calendar', [CalendarPageController::class, 'publish'])->name('communities.events.store');
        Route::match(['put', 'delete'], '/communities/{slug}/calendar/{event}', [CalendarPageController::class, 'publish'])
            ->whereNumber('event')->name('communities.events.change');
        Route::post('/communities/{slug}/sub-spheres', [CommunityPageController::class, 'create'])->name('communities.sub');
        Route::post('/communities/{slug}/membership', [CommunityPageController::class, 'membership'])->name('communities.membership');
        Route::post('/communities/{slug}/manage', [CommunityPageController::class, 'manage'])->name('communities.manage');
        Route::post('/communities/{slug}/discussions', [CommunityPageController::class, 'discuss'])->name('communities.discuss');
        Route::post('/communities/{slug}/posts', [CommunityPageController::class, 'discuss'])->name('communities.publish');
        Route::post('/reports', [ModerationPageController::class, 'report'])->name('reports.store');
        Route::get('/moderation', [ModerationPageController::class, 'index'])->name('moderation.index');
        Route::post('/moderation/{report}', [ModerationPageController::class, 'review'])->whereNumber('report')->name('moderation.review');
    });
});
Route::get('/threads/{thread}', [ThreadPageController::class, 'show'])->whereNumber('thread')->name('threads.show');
Route::middleware('throttle:30,1,forum-write')->group(function () {
    Route::match(['patch', 'delete'], '/threads/{thread}', ContributionController::class)
        ->whereNumber('thread')->name('threads.change');
    Route::match(['patch', 'delete'], '/threads/{thread}/comments/{comment}', ContributionController::class)
        ->whereNumber(['thread', 'comment'])->name('threads.comments.change');
});
Route::post('/threads/{thread}/comments', [ThreadPageController::class, 'comment'])->whereNumber('thread')->middleware('throttle:30,1,forum-write')->name('threads.comment');
Route::post('/threads/{thread}/votes', [ThreadVoteController::class, 'store'])->whereNumber('thread')->middleware('throttle:60,1,forum-vote')->name('threads.vote');
Route::get('/community/threads', [BrowserForumController::class, 'index'])->middleware('throttle:90,1,forum-read')->name('community.threads');
Route::post('/community/thread-counts', [BrowserForumController::class, 'counts'])->middleware('throttle:90,1,forum-read')->name('community.counts');
Route::post('/community/threads', [BrowserForumController::class, 'create'])->middleware('throttle:30,1,forum-write')->name('community.create');

Route::get('/search', [QuerySearchController::class, 'search'])
    ->middleware(['throttle:30,1', FuzzySearch::class, StoreSearchTerm::class])->name('search');
Route::get('/search/exact', [QuerySearchController::class, 'search'])
    ->middleware('throttle:30,1')->name('search.exact');
Route::get('/images', [QuerySearchController::class, 'search_images'])
    ->middleware('throttle:15,1,image-search')->name('search.images');
Route::get('/page-links', [QuerySearchController::class, 'get_page_connections'])
    ->middleware('throttle:20,1,page-links')->name('page.links');

Route::get('/explore', function (Request $request) {
    $mode = $request->query('mode', 'search');
    $query = $request->query('q', '');
    $input = [
        'mode' => $mode,
        'q' => is_string($query) ? trim($query) : $query,
    ];
    $isCommunityMode = $input['mode'] === 'community';

    $validator = Validator::make($input, [
        'mode' => ['bail', 'required', 'string', Rule::in(['search', 'community'])],
        'q' => $isCommunityMode
            ? ['bail', 'required', 'string', 'url:http,https', 'max:2048']
            : ['bail', 'required', 'string', 'max:500'],
    ], [
        'mode.in' => 'Choose Search or Community mode.',
        'q.required' => $isCommunityMode
            ? 'Enter a page URL to view its discussions.'
            : 'Enter something to search for.',
        'q.url' => 'Enter a valid HTTP or HTTPS page URL.',
    ]);

    if ($validator->fails()) {
        return redirect()->route('home')->withErrors($validator)->withInput([
            'mode' => is_string($input['mode']) ? $input['mode'] : 'search',
            'q' => is_string($input['q']) ? $input['q'] : '',
        ]);
    }

    $validated = $validator->validated();

    if ($isCommunityMode) {
        return redirect()->route('discussions', ['url' => $validated['q']]);
    }
    if (str_starts_with($validated['q'], '#')) {
        $tag = mb_strtolower(substr($validated['q'], 1));
        if (preg_match(PostTags::PATTERN, $tag)) {
            return redirect()->route('tags.show', $tag);
        }

        return redirect()->route('forum.search', ['q' => $validated['q']]);
    }

    return redirect('/search?'.http_build_query(
        ['q' => $validated['q']],
        '',
        '&',
        PHP_QUERY_RFC3986,
    ));
})->name('home.explore');

Route::get('/discussions', function (Request $request) {
    $validated = $request->validate([
        'url' => ['required', 'url:http,https', 'max:2048'],
        'title' => ['nullable', 'string', 'max:300'],
    ]);

    return view('discussions', [
        'sourceUrl' => $validated['url'],
        'sourceTitle' => $validated['title'] ?? null,
    ]);
})->name('discussions');
