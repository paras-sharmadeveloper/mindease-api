<?php

namespace App\Providers;

use App\Services\ContentRepository;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\StripeGateway;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Stripe\StripeClient;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One instance per request (memoises decoded program + config).
        $this->app->scoped(ContentRepository::class);

        $this->app->singleton(PaymentGateway::class, fn () => new StripeGateway(
            new StripeClient(['api_key' => config('services.stripe.secret') ?: null]),
        ));
    }

    public function boot(): void
    {
        // Resources return the object itself, not { "data": ... } (matches the contract).
        JsonResource::withoutWrapping();

        $emailKey = fn (Request $request) => Str::lower((string) $request->input('email')).'|'.$request->ip();

        // Contract: rate-limit login and reset.
        // Per-email-per-hour stops a slow brute force on one account spread over many IPs.
        RateLimiter::for('auth-login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:'.$emailKey($request)),
            Limit::perMinute(30)->by('login-ip:'.$request->ip()),
            Limit::perHour(30)->by('login-email:'.Str::lower((string) $request->input('email'))),
        ]);

        // Sign-up bots. Kept loose enough for several people signing up behind one Wi-Fi or mobile network.
        RateLimiter::for('auth-register', fn (Request $request) => [
            Limit::perMinute(5)->by('register-ip:'.$request->ip()),
            Limit::perHour(20)->by('register-ip-hour:'.$request->ip()),
        ]);

        RateLimiter::for('auth-reset', fn (Request $request) => [
            Limit::perHour(5)->by('reset:'.$emailKey($request)),
            Limit::perMinute(10)->by('reset-ip:'.$request->ip()),
        ]);

        // /docs/login form: per email+IP, per IP, and per email per hour (any IP).
        RateLimiter::for('docs-login', fn (Request $request) => [
            Limit::perMinute(5)->by('docs-login:'.$emailKey($request)),
            Limit::perMinute(20)->by('docs-login-ip:'.$request->ip()),
            Limit::perHour(50)->by('docs-login-ip-hour:'.$request->ip()),
            Limit::perHour(15)->by('docs-login-email:'.Str::lower((string) $request->input('email'))),
        ]);

        // Docs pages and their JSON (they also need a sign-in): stops scraping / hammering.
        RateLimiter::for('docs', fn (Request $request) => Limit::perMinute(60)->by('docs:'.$request->ip()));

        // POST /me/bookings: each call holds a slot for hold_minutes, so a bot could block every slot.
        RateLimiter::for('bookings-create', fn (Request $request) => [
            Limit::perMinute(5)->by('booking:'.($request->user()?->id ?: $request->ip())),
            Limit::perHour(20)->by('booking-hour:'.($request->user()?->id ?: $request->ip())),
        ]);

        // PATCH /me/bookings/{id} (reschedule) and POST /me/bookings/{id}/receipt (sends an email).
        RateLimiter::for('bookings-update', fn (Request $request) => Limit::perMinute(10)->by('booking-update:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('booking-receipt', fn (Request $request) => [
            Limit::perMinute(3)->by('receipt:'.($request->user()?->id ?: $request->ip())),
            Limit::perHour(10)->by('receipt-hour:'.($request->user()?->id ?: $request->ip())),
        ]);

        // Video tokens: a join or rejoin needs one; more than this is a loop or abuse.
        RateLimiter::for('video-token', fn (Request $request) => Limit::perMinute(10)->by('video:'.($request->user()?->id ?: $request->ip())));

        RateLimiter::for('auth-general', fn (Request $request) => Limit::perMinute(30)->by('auth:'.$request->ip()));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(180)->by($request->user()?->id ?: $request->ip()));

        // OpenAPI docs at /docs/api and /docs/panel: sign-in required (EnsureDocsAccess, set in config/scramble.php).
        // Two separate documents: the mobile app (/docs/api) and the web panel (/docs/panel). Neither lists the other's routes.
        if (class_exists(Scramble::class)) {
            Scramble::afterOpenApiGenerated(function (OpenApi $openApi) {
                $openApi->secure(SecurityScheme::http('bearer'));
            });

            Scramble::configure()->routes(fn (Route $route) => Str::startsWith($route->uri, 'v1/')
                && ! Str::startsWith($route->uri, ['v1/panel', 'v1/webhooks']));

            // The panel signs in with the same /auth endpoints as the app; only those three are listed here.
            Scramble::registerApi('panel', [
                'info' => [
                    'version' => env('API_VERSION', '1.0.0'),
                    'description' => <<<'MD'
                        **Web panel (therapists and admins) only.** The React panel in `mindease-web`.

                        The mobile app has its own, separate API docs at [`/docs/api`](/docs/api). Don't use the app's `/me/*`
                        or `/therapists*` endpoints from the panel; use the `/panel/*` ones listed here.

                        - Sign in with **Auth** (same tokens as the app), then call `GET /panel/me`. App users get `403`.
                        - Roles: `admin` sees everything; `therapist` sees only their own profile, hours and sessions.
                          Programs and Questionnaire are admin only.
                        - Errors: `{ "error": { "code", "message", "field" } }`. Validation errors add `error.fields`.
                        MD,
                ],
                'ui' => ['title' => 'MindEase Web Panel API'],
            ])
                ->routes(fn (Route $route) => Str::startsWith($route->uri, ['v1/panel', 'v1/webhooks'])
                    || in_array($route->uri, ['v1/auth/login', 'v1/auth/refresh', 'v1/auth/logout'], true))
                ->expose(ui: 'docs/panel', document: 'docs/panel.json');
        }
    }
}
