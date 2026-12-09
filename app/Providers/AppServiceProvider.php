<?php
namespace App\Providers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Services\InPersonStripeGateway::class, \App\Services\StripeInPersonGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Date::use(CarbonImmutable::class);

        // the customer finder's index follows the customer list: a saved / deleted customer or order makes the next match re-check it
        $forget = fn () => app()->forgetInstance('customer-finder.at');
        User::saved($forget); User::deleted($forget);
        \App\Models\Order::saved($forget); \App\Models\Order::deleted($forget);
        
        ResetPassword::createUrlUsing(function (User $user, string $token) {
            return config('app.spa_url').'/reset-password?token='.$token;
        });
    }
}