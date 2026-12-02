<?php
namespace App\Providers;

use App\Models\HaulHubUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class HaulHubIdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config(['auth.providers.users.model' => HaulHubUser::class, 'session.table' => 'haulhub_sessions']);
    }
    public function boot(): void
    {
        RateLimiter::for('haulhub-identity', function (Request $request) {
            $route = $request->route()?->getName() ?? 'identity';
            $email = $request->input('email');
            $email = is_string($email) ? strtolower(trim(substr($email, 0, 254))) : '';
            $key = hash('sha256', $route.'|'.$request->ip());
            return [Limit::perMinute(20)->by('ip:'.$key), Limit::perMinute(5)->by('pair:'.$key.':'.hash('sha256', $email))];
        });
    }
}
