<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use App\Modules\Identity\Http\Controllers\GoogleSignInController;
use App\Modules\Identity\Support\DeviceLabel;
use App\Modules\Identity\Support\LoginLockout;
use App\Modules\Identity\Support\OwnerSecurityAlerts;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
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
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        // Suspended and deactivated accounts get the same generic failure as a
        // wrong password, so account status is not disclosed.
        Fortify::authenticateUsing(function (Request $request): ?User {
            // The one sign-in field takes an email or, for accounts added
            // without one, a username (which never contains "@").
            $user = User::findForSignIn((string) $request->input(Fortify::username()));

            if ($user !== null) {
                LoginLockout::assertOpen($user, app(OwnerSecurityAlerts::class), $request->ip(), DeviceLabel::from($request->userAgent()));
            }

            if ($user === null || ! Hash::check((string) $request->input('password'), $user->password)) {
                return null;
            }

            if ($user->status !== 'active') {
                return null;
            }

            // Only said to someone who knows the temporary password.
            if ($user->mustChangePassword() && $user->temporary_password_expires_at?->isPast()) {
                throw ValidationException::withMessages([
                    Fortify::username() => __('This temporary password has expired. Ask the administrator who added you for a new one.'),
                ]);
            }

            return $user;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('central/auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'canSignInWithGoogle' => GoogleSignInController::configured(),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('central/auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('central/auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('central/auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('central/auth/register', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'canSignInWithGoogle' => GoogleSignInController::configured(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('central/auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('central/auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        // Mail-sending guest routes (ThrottlePublicMail): per IP, and per address so one victim can't be flooded from many IPs.
        RateLimiter::for('public-mail', fn (Request $request) => [
            Limit::perHour(20)->by('ip:'.$request->ip()),
            Limit::perHour(3)->by('email:'.Str::lower((string) $request->input('email'))),
        ]);

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
