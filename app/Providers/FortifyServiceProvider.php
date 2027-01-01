<?php

namespace App\Providers;

use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use App\Actions\Fortify\ResetUserPassword;
use App\Auth\FailedSignIns;
use App\Auth\SignedOutMessage;
use App\Auth\SignInAttemptCounter;
use App\Auth\SignInVersion;
use App\Auth\StrongSignIn;
use App\Http\CheckRouteIds;
use App\Http\Requests\Settings\PasskeyRegistrationRequest;
use App\Http\Responses\FailedPasswordConfirmResponse;
use App\Http\Responses\FailedTwoFactorSignInResponse;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\PasswordResetFailedResponse;
use App\Http\Responses\PasswordResetLinkRequestedResponse;
use App\Http\VisitorAddress;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;
use Laravel\Fortify\Contracts\FailedPasswordConfirmationResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;
use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest as PackagePasskeyRegistrationRequest;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponse::class, PasswordResetLinkRequestedResponse::class);
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, PasswordResetLinkRequestedResponse::class);
        $this->app->bind(FailedPasswordResetResponse::class, PasswordResetFailedResponse::class);
        $this->app->bind(LogoutResponseContract::class, LogoutResponse::class);
        // Plain words for the messages Fortify and the passkeys package write themselves.
        $this->app->bind(FailedTwoFactorLoginResponse::class, FailedTwoFactorSignInResponse::class);
        $this->app->bind(FailedPasswordConfirmationResponse::class, FailedPasswordConfirmResponse::class);
        $this->app->bind(FortifyConfirmTwoFactorAuthentication::class, ConfirmTwoFactorAuthentication::class);
        $this->app->bind(PackagePasskeyRegistrationRequest::class, PasskeyRegistrationRequest::class);
        $this->app->bind(LoginRateLimiter::class, SignInAttemptCounter::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        StrongSignIn::listen();
        SignInVersion::listen();
        SignedOutMessage::listen();
        $this->findOnlyOwnPasskeys();
    }

    /**
     * The passkeys package looks up {passkey} itself, which skips CheckRouteIds (an id the database can't
     * hold was an error), and it answered someone else's passkey with "forbidden", which told which ids
     * exist. Here a passkey is found only among the signed-in person's own; anything else is "not found".
     * Booted after the package, so this lookup replaces its own.
     */
    private function findOnlyOwnPasskeys(): void
    {
        Route::bind('passkey', function (string $value): Passkey {
            $model = Passkeys::passkeyModel();
            $passkey = CheckRouteIds::fitsAnId($value)
                ? $model::query()->whereKey($value)->where('user_id', Auth::guard(Config::string('passkeys.guard'))->id())->first()
                : null;

            return $passkey instanceof Passkey ? $passkey : throw (new ModelNotFoundException)->setModel($model, [$value]);
        });
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::authenticateUsing($this->authenticate(...));
    }

    /**
     * Fortify's own password check takes at least 0.2 seconds, but checking a real password takes
     * longer, so an unknown address answered faster and told who has an account. A failed check
     * here always takes auth.timebox_duration; a correct password answers at once.
     *
     * Each failed check holds a server worker that long, so failures are also limited per visitor
     * (FailedSignIns). RefuseVisitorsWithTooManyFailedSignIns counts the attempt before Fortify's
     * timebox starts; counting here does nothing then, and only matters if another route ever uses
     * this check without that middleware.
     */
    private function authenticate(Request $request): ?User
    {
        FailedSignIns::countOrRefuse($request);

        $user = $this->checkPassword($request->input(Fortify::username()), $request->input('password'));

        if ($user !== null) {
            FailedSignIns::forgive($request);
        }

        return $user;
    }

    private function checkPassword(mixed $email, mixed $password): ?User
    {
        return (new Timebox)->call(function (Timebox $timebox) use ($email, $password): ?User {
            $provider = Auth::guard('web')->getProvider();
            $user = is_string($email) && is_string($password)
                ? $provider->retrieveByCredentials([Fortify::username() => $email])
                : null;

            if (! $user instanceof User || ! $provider->validateCredentials($user, ['password' => $password])) {
                return null;
            }

            $provider->rehashPasswordIfRequired($user, ['password' => $password]);
            $timebox->returnEarly();

            return $user;
        }, (int) config('auth.timebox_duration'));
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        // Per account, and also per hour: five a minute alone would allow thousands of guesses a day.
        RateLimiter::for('two-factor', function (Request $request) {
            $account = (string) $request->session()->get('login.id');

            return [
                Limit::perMinute(5)->by('minute|'.$account),
                Limit::perHour(20)->by('hour|'.$account),
            ];
        });

        RateLimiter::for('login', function (Request $request) {
            $email = $request->input(Fortify::username());
            $throttleKey = Str::transliterate(Str::lower(is_string($email) ? $email : '').'|'.VisitorAddress::forLimits($request));

            return Limit::perMinute(5)->by($throttleKey);
        });

        // Per person (the account, or before sign-in the session), and a far higher limit per visitor
        // address: a visitor can start new sessions at will, but a whole office shares one address.
        RateLimiter::for('passkeys', function (Request $request) {
            $person = $request->user()?->getAuthIdentifier() ?? $request->session()->getId();

            return [
                Limit::perMinute(10)->by('person|'.$person),
                Limit::perMinute(100)->by('address|'.VisitorAddress::forLimits($request)),
            ];
        });
    }
}
