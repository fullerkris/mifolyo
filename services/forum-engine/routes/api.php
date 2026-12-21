<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AppearanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\CommunityController;
use App\Http\Controllers\CommunityManagementController;
use App\Http\Controllers\ContributionController;
use App\Http\Controllers\ContributorController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DiscoveryController;
use App\Http\Controllers\FeedController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\ModerationController;
use App\Http\Controllers\NavigatorController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ResearchController;
use App\Http\Controllers\ThreadController;
use App\Http\Controllers\VoteController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth.token.fresh', 'throttle:api-read'])->group(function () {
    Route::get('/health/live', [HealthController::class, 'live']);
    Route::get('/health/ready', [HealthController::class, 'ready']);
    Route::get('/feeds/home', [FeedController::class, 'home']);
    Route::get('/libraries', [LibraryController::class, 'index']);
    Route::get('/libraries/{library}', [LibraryController::class, 'show'])->whereNumber('library');
    Route::get('/feeds/community/{community:slug}', [FeedController::class, 'community']);
    Route::get('/communities', [CommunityController::class, 'index']);
    Route::get('/communities/{community:slug}', [CommunityController::class, 'show']);
    Route::get('/communities/{community:slug}/events', [CalendarController::class, 'community']);
    Route::get('/threads/by-url', [ThreadController::class, 'byUrl']);
    Route::get('/threads/suggestions', [ThreadController::class, 'suggestions']);
    Route::get('/threads/search', [DiscoveryController::class, 'search']);
    Route::get('/contributors/{username}', ContributorController::class)->where('username', '[a-z0-9_-]{3,40}');
    Route::post('/threads/counts', [ThreadController::class, 'counts']);
    Route::get('/posts/{post}/comments', [CommentController::class, 'index']);
    Route::get('/posts/{post}', [PostController::class, 'show']);
});

Route::middleware('throttle:auth')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
});

Route::middleware('throttle:account-recovery')->group(function () {
    Route::post('/auth/forgot-password', [AccountController::class, 'forgotPassword']);
    Route::post('/auth/reset-password', [AccountController::class, 'resetPassword']);
});

Route::delete('/auth/account', [AccountController::class, 'destroy'])
    ->middleware(['auth:api', 'auth.token.fresh', 'throttle:account-recovery']);

Route::middleware(['auth:api', 'auth.token.fresh', 'throttle:api-read'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::get('/communities/{community:slug}/appearance', [AppearanceController::class, 'show']);
    Route::post('/auth/refresh', [AuthController::class, 'refresh']);
    Route::get('/navigators', [NavigatorController::class, 'index']);
    Route::post('/navigators/{navigator}/citations', [ResearchController::class, 'citations'])->whereNumber('navigator');
    Route::get('/navigators/{navigator}/map', [ResearchController::class, 'map'])->whereNumber('navigator');
    Route::post('/navigators/{navigator}/sharing', [LibraryController::class, 'share'])->whereNumber('navigator');
    Route::post('/navigators/{navigator}/dashboard', [DashboardController::class, 'show'])->whereNumber('navigator');
    Route::post('/navigators/{navigator}/calendar', [CalendarController::class, 'agenda'])->whereNumber('navigator');
    Route::post('/navigators/{navigator}/watches', [DashboardController::class, 'watches'])->whereNumber('navigator');
    Route::get('/inbox', [DashboardController::class, 'inbox']);
    Route::post('/navigators/{navigator}/search', [NavigatorController::class, 'search'])->whereNumber('navigator');
    Route::get('/mod/queue', [ModerationController::class, 'queue']);
    Route::get('/mod/actions', [ModerationController::class, 'actions']);
});

Route::middleware(['auth:api', 'auth.token.fresh', 'throttle:api-write'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/onboarding', [AuthController::class, 'onboarding']);
    Route::put('/auth/interests', [AuthController::class, 'interests']);
    Route::post('/navigators', [NavigatorController::class, 'store']);
    Route::match(['put', 'delete'], '/navigators/{navigator}/sources/{source}/citation', [ResearchController::class, 'review'])
        ->whereNumber(['navigator', 'source']);
    Route::post('/navigators/{navigator}/links', [ResearchController::class, 'link'])->whereNumber('navigator');
    Route::delete('/navigators/{navigator}/links/{link}', [ResearchController::class, 'link'])->whereNumber(['navigator', 'link']);
    Route::put('/navigators/{navigator}/sharing', [LibraryController::class, 'share'])->whereNumber('navigator');
    Route::post('/libraries/{library}', [LibraryController::class, 'manage'])->whereNumber('library');
    Route::put('/navigators/{navigator}/dashboard', [DashboardController::class, 'update'])->whereNumber('navigator');
    Route::put('/navigators/{navigator}/watches', [DashboardController::class, 'changeWatch'])->whereNumber('navigator');
    Route::delete('/navigators/{navigator}/watches/{watch}', [DashboardController::class, 'changeWatch'])->whereNumber(['navigator', 'watch']);
    Route::put('/inbox/{item?}', [DashboardController::class, 'changeInbox'])->whereNumber('item');
    Route::post('/navigators/{navigator}/calendar/entries', [CalendarController::class, 'select'])->whereNumber('navigator');
    Route::match(['put', 'delete'], '/navigators/{navigator}/calendar/entries/{entry}', [CalendarController::class, 'select'])
        ->whereNumber(['navigator', 'entry']);
    Route::put('/navigators/{navigator}', [NavigatorController::class, 'rename'])->whereNumber('navigator');
    Route::delete('/navigators/{navigator}', [NavigatorController::class, 'destroy'])->whereNumber('navigator');
    Route::post('/navigator-sources', [NavigatorController::class, 'saveSource']);
    Route::match(['put', 'delete'], '/navigators/{navigator}/sources/{source}', [NavigatorController::class, 'changeSource'])
        ->whereNumber(['navigator', 'source']);
    Route::post('/navigators/{navigator}/sources/{source}/annotations', [NavigatorController::class, 'annotation'])
        ->whereNumber(['navigator', 'source']);
    Route::match(['put', 'delete'], '/navigators/{navigator}/sources/{source}/annotations/{annotation}', [NavigatorController::class, 'annotation'])
        ->whereNumber(['navigator', 'source', 'annotation']);
    Route::post('/navigator-searches', [NavigatorController::class, 'savedSearch']);
    Route::match(['put', 'delete'], '/navigators/{navigator}/searches/{search}', [NavigatorController::class, 'savedSearch'])
        ->whereNumber(['navigator', 'search']);
    Route::post('/navigator-discussions', [NavigatorController::class, 'saveDiscussion']);
    Route::delete('/navigators/{navigator}/discussions/{bookmark}', [NavigatorController::class, 'removeDiscussion'])
        ->whereNumber(['navigator', 'bookmark']);
    Route::post('/communities', [CommunityController::class, 'store']);
    Route::put('/communities/{community:slug}/appearance', [AppearanceController::class, 'update']);
    Route::post('/communities/{community:slug}/events', [CalendarController::class, 'publish']);
    Route::match(['put', 'delete'], '/communities/{community:slug}/events/{event}', [CalendarController::class, 'publish'])->whereNumber('event');
    Route::post('/communities/{community:slug}/join', [CommunityController::class, 'join']);
    Route::delete('/communities/{community:slug}/membership', [CommunityController::class, 'leave']);
    Route::delete('/communities/{community:slug}/invitation', [CommunityController::class, 'decline']);
    Route::post('/communities/{community:slug}/sub-spheres', [CommunityController::class, 'subSphere']);
    Route::put('/communities/{community:slug}', [CommunityManagementController::class, 'update']);
    Route::post('/communities/{community:slug}/members', [CommunityManagementController::class, 'member']);
    Route::post('/communities/{community:slug}/placements', [CommunityManagementController::class, 'placement']);
    Route::delete('/communities/{community:slug}/placements/{placement}', [CommunityManagementController::class, 'placement'])->whereNumber('placement');
    Route::post('/threads', [ThreadController::class, 'store']);
    Route::post('/posts', [PostController::class, 'store']);
    Route::post('/posts/{post}/comments', [CommentController::class, 'store']);
    Route::match(['patch', 'delete'], '/posts/{post}', ContributionController::class)->whereNumber('post');
    Route::match(['patch', 'delete'], '/posts/{post}/comments/{comment}', ContributionController::class)->whereNumber(['post', 'comment']);
    Route::match(['put', 'delete'], '/tag-follows', [DiscoveryController::class, 'follow']);
    Route::post('/votes', [VoteController::class, 'store']);
    Route::post('/reports', [ReportController::class, 'store']);
});

Route::middleware(['auth:api', 'auth.token.fresh', 'throttle:mod-actions'])->group(function () {
    Route::post('/mod/actions', [ModerationController::class, 'action']);
    Route::post('/mod/reports/{report}/dismiss', [ModerationController::class, 'dismiss'])->whereNumber('report');
});
