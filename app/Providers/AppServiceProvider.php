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

        // a phone number is never changed silently: every change, from anywhere, keeps the old number (PhoneChange). Who and where come
        // from the request when there is one (ProfileController::updatePhone marks the AI chat's).
        User::updated(function (User $user) {
            if (! $user->wasChanged('phone')) return;
            $req = app()->bound('request') ? request() : null;
            \App\Models\PhoneChange::create([
                'user_id'         => $user->id,
                'old_phone'       => $user->getOriginal('phone'),
                'new_phone'       => $user->phone,
                'source'          => $req?->attributes->get('phone_change_source') ?? ($req?->is('admin/*') ? 'admin' : 'profile'),
                'changed_by'      => $req?->user()?->id,
                'conversation_id' => $req?->attributes->get('phone_change_conversation'),
            ]);
        });
        
        ResetPassword::createUrlUsing(function (User $user, string $token) {
            return config('app.spa_url').'/reset-password?token='.$token;
        });
    }
}