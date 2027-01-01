<?php

namespace App\Providers;

use App\Auth\ProtectedUserProvider;
use App\Export\ExportRegistry;
use App\Http\Middleware\EnsureInstanceAdmin;
use App\Http\Middleware\RequireSecondFactor;
use App\Http\Middleware\RequireSecondFactorForEveryone;
use App\Support\InstanceKeys;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use App\Support\Logos\DnsHostResolver;
use App\Support\Logos\ResolvesHosts;
use App\Support\MailConfiguration;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(InstanceKeys::class);
        $this->app->singleton(KeyRing::class);
        $this->app->singleton(KeyCustody::class);
        $this->app->scoped(PlatformSettings::class);
        $this->app->singleton(MailConfiguration::class);
        $this->app->scoped(ExportRegistry::class);
        $this->app->bind(ResolvesHosts::class, DnsHostResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureProtectedUsers();

        // An Invite link can be opened by anyone who holds it, so guessing at links is slowed down.
        RateLimiter::for('invites', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Signing in through the provider starts a round trip to another site, so each address gets a few a minute.
        RateLimiter::for('oidc', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));

        // A reset link can be opened by anyone who holds it, so guessing at links is slowed down.
        RateLimiter::for('reset-link', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // An export reads and decrypts a whole Household, so each User gets a few a minute.
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(20)->by($request->user()?->getAuthIdentifier() ?: $request->ip()));

        // Setting a logo decodes a picture, and fetching a website icon makes a request to another site, so each User gets a few a minute.
        RateLimiter::for('logos', fn (Request $request) => Limit::perMinute(20)->by($request->user()?->getAuthIdentifier() ?: $request->ip()));

        // A page of the Instance Admin section stays open in a browser, and every action on it is a request of its own.
        // Livewire re-applies only the route middleware it is told to, so the doors of the section are named here.
        // The second factor asked of everyone (ADR 0028) is one of them: what a page does after the requirement was switched on stops too.
        Livewire::addPersistentMiddleware([EnsureInstanceAdmin::class, RequireSecondFactor::class, RequireSecondFactorForEveryone::class]);

        // Email settings an Instance Admin saved in the app win over .env.
        $this->app->make(MailConfiguration::class)->apply();
    }

    /**
     * Look users up by the blind index of their encrypted email, and keep plain emails out of reset tokens.
     */
    protected function configureProtectedUsers(): void
    {
        Auth::provider('protected', fn ($app, array $config) => new ProtectedUserProvider($app['hash'], $config['model']));

        ResetPassword::createUrlUsing(fn ($notifiable, string $token) => url(route('password.reset', [
            'token' => $token,
            'email' => $notifiable->email,
        ], false)));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
