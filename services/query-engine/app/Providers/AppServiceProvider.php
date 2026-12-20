<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $readerLimit = function (Request $request): Limit {
            $id = $request->session()->get('forum.user.id');

            return Limit::perMinute(60)->by($id ? 'reader:'.$id : 'guest:'.$request->ip());
        };
        RateLimiter::for('navigators', $readerLimit);
        RateLimiter::for('communities', $readerLimit);
    }
}
