<?php

namespace App\Providers;

use App\Http\Controllers\OrangeMoneyController;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/back-office/departs';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));

            // legacy callback routes that ware used in payment providers (WAVE and OM) and SMS delivery services
            Route::prefix('go_travel_v5')
                ->group(base_path('routes/legacy_callback_routes.php'));

            // Orange Money still has the v4 URL registered as the merchant callback.
            Route::post('go_travel_v4/public/api/mobile/payment/om/success', [OrangeMoneyController::class, 'orangeMoneyPaymentSuccessCallBack']);
        });
    }
}
