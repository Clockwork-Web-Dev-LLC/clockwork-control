<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\ActionLog;
use App\Models\User;
use App\Services\ActionLog\ActionLogger;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Core\ModuleRegistry;

/**
 * Renders /login and handles local password sign-in and /logout.
 * Delegates OAuth dances to registered AuthProvider modules (Google, GitHub, Microsoft).
 */
class LoginController extends Controller
{
    public function show(Request $request, ModuleRegistry $registry): View|RedirectResponse
    {
        if (Auth::check()) {
            $user = Auth::user();
            if ($user instanceof User && ! $user->isActive()) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->with(
                    'login_denial',
                    'Your account has been revoked. Please contact an administrator.'
                );
            }

            return redirect()->intended(route('dashboard'));
        }

        return view('auth.login', [
            'denial' => $request->session()->get('login_denial'),
            // Only show a provider once its credentials are actually set —
            // an enabled-but-unconfigured module would otherwise render a
            // button that 500s (or worse, silently no-ops) when clicked.
            'providers' => array_values(array_filter(
                $registry->authProviders(),
                fn ($provider) => $provider->isConfigured(),
            )),
        ]);
    }

    public function login(Request $request, ActionLogger $logger): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower(trim($credentials['email']));
        $user = User::where('email', $email)->first();
        $hasPassword = $user instanceof User && $user->password !== null && $user->password !== '';

        // Always run exactly one bcrypt check, against a throwaway hash when
        // there is no usable one, so response time does not reveal whether
        // the address has an account.
        $passwordOk = Hash::check(
            $credentials['password'],
            $hasPassword ? (string) $user->password : $this->dummyHash(),
        );

        if (! $user instanceof User || ! $hasPassword || ! $passwordOk || ! $user->isActive()) {
            if ($user instanceof User) {
                $logger->record(
                    actionType: ActionLog::TYPE_LOGIN,
                    summary: match (true) {
                        ! $user->isActive() => "Blocked password login for revoked operator {$email}.",
                        ! $hasPassword => "Blocked password login for SSO-only operator {$email}.",
                        default => "Failed password login attempt for {$email}.",
                    },
                    ok: false,
                    actor: $email,
                );
            }

            // One message for every failure: unknown address, wrong
            // password, revoked account, SSO-only account. Anything more
            // specific tells an attacker which addresses are on the allowlist.
            return back()
                ->withInput($request->only('email', 'remember'))
                ->with('login_denial', 'Invalid email or password.');
        }

        Auth::login($user, $request->boolean('remember'));
        $user->forceFill(['last_login_at' => now()])->save();
        $request->session()->regenerate();

        $logger->record(
            actionType: ActionLog::TYPE_LOGIN,
            summary: "Operator {$email} signed in via password.",
            ok: true,
            actor: $email,
        );

        return redirect()->intended(route('dashboard'));
    }

    /**
     * A bcrypt hash of a random string at the configured cost, cached so it
     * is computed once rather than on every failed login.
     */
    private function dummyHash(): string
    {
        return (string) Cache::rememberForever('auth.login.timing_hash', fn () => Hash::make(Str::random(40)));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('login_status', 'You have been signed out.');
    }
}
