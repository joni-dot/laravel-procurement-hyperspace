<?php

use App\Auth\SignedOutMessage;
use App\Http\Middleware\AddContentSecurityPolicy;
use App\Http\Middleware\AddRequestContext;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\Api\LogApiRequest;
use App\Http\Middleware\Api\LogTokenRequestsOverLimit;
use App\Http\Middleware\Api\RequireApiScope;
use App\Http\Middleware\EndOutdatedSessions;
use App\Http\Middleware\EndSessionsWithOldPassword;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnterCompany;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HideConfirmedTwoFactorSecret;
use App\Http\Middleware\KeepCredentialsText;
use App\Http\Middleware\LimitPasswordConfirmations;
use App\Http\Middleware\LimitPasswordResetAttempts;
use App\Http\Middleware\RefuseInvalidText;
use App\Http\Middleware\RefuseVisitorsWithTooManyFailedSignIns;
use App\Http\Middleware\RequireSecondFactorForSignInChanges;
use App\Http\Responses\ErrorAnswers;
use App\Monitoring\SecurityEvents;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // The health check for uptime monitors; registered apart so it gets no web middleware.
        then: fn () => Route::group([], __DIR__.'/../routes/health.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // After TrustProxies, so the logged address is the caller's, and before anything of the app refuses a call.
        $middleware->append(LogApiRequest::class);
        $middleware->append([AddSecurityHeaders::class, AddContentSecurityPolicy::class, RefuseInvalidText::class]);
        // After TrustProxies, so the logged address is the visitor's (docs/monitoring.md).
        $middleware->append(AddRequestContext::class);

        // The health check reports on the parts, maintenance or not (docs/monitoring.md). It must also
        // answer when Redis, where production keeps the maintenance flag, is down.
        $middleware->preventRequestsDuringMaintenance(except: ['health']);

        // Links in emails are built from the request's host name, so only APP_URL's own host may
        // reach the app. Laravel skips this check locally and in tests.
        $middleware->trustHosts(at: fn (): array => array_filter([
            ($host = parse_url((string) config('app.url'), PHP_URL_HOST)) ? '^'.preg_quote($host).'$' : null,
        ]), subdomains: false);

        // Whoever ends up on the sign-in page (session expired, signed out by a password change
        // elsewhere) may not be the person who used this browser, so the kept pages are forgotten.
        // The dashboard lives inside a company, so signed-in people start at / which opens one.
        $middleware->redirectUsersTo('/');

        $middleware->redirectGuestsTo(function (Request $request): string {
            Inertia::clearHistory();
            SignedOutMessage::keepForSignInPage($request);

            return route('login');
        });

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // alias() replaces earlier aliases, so every alias goes in this one call.
        $middleware->alias(['company' => EnterCompany::class, 'platform' => EnsurePlatformAdmin::class]);
        // Records in the address are looked up inside the company, so the company is opened first.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnterCompany::class);
        // Outsiders are turned away from the platform pages before any company is looked up.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsurePlatformAdmin::class);
        // A session to be signed out (deactivated account, new ways to sign in) is signed out before any company
        // or record is looked up, so its "not found" never shows the account (ErrorAnswers). In this order:
        // EnsureUserIsActive marks the request as checked (SessionChecks).
        $middleware->prependToPriorityList(before: EnterCompany::class, prepend: EndOutdatedSessions::class);
        $middleware->prependToPriorityList(before: EnterCompany::class, prepend: EnsureUserIsActive::class);
        // The scope is checked before the record is looked up, or a client without it could tell which records exist.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: RequireApiScope::class);
        // Around the limit, or it would never see what the limit refuses.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: LogTokenRequestsOverLimit::class);

        $middleware->web(append: [
            // Signs out every other session once the password changes.
            EndSessionsWithOldPassword::class,
            // Signs out every other session once two-factor sign-in or a passkey changes.
            EndOutdatedSessions::class,
            EnsureUserIsActive::class,
            KeepCredentialsText::class,
            LimitPasswordResetAttempts::class,
            RefuseVisitorsWithTooManyFailedSignIns::class,
            LimitPasswordConfirmations::class,
            HideConfirmedTwoFactorSecret::class,
            RequireSecondFactorForSignInChanges::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Error reports go to Sentry or GlitchTip only when SENTRY_LARAVEL_DSN is set (docs/monitoring.md).
        // Checked at report time, so nothing is sent without a DSN, whatever else is configured.
        $exceptions->reportable(function (Throwable $e): void {
            if (filled(config('sentry.dsn'))) {
                Integration::captureUnhandledException($e);
            }
        });

        // Refused requests go to the security event log; the usual answer still goes out.
        $exceptions->render(SecurityEvents::recordRefusedRequest(...));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Laravel's message for a missing record names the model class ("No query results for model
        // [App\...]"), which tells outsiders how the code is built and changes when a class moves.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => 'Not found.'], 404);
            }
        });

        // The only respond callback (there can be one): 303 after a change, and the app's own answer instead of
        // Laravel's bare error page.
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request): Response => app(ErrorAnswers::class)($response, $e, $request));
    })->create();
