<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Rules\PasswordBytes;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class AuthController extends Controller
{
    public function loginPage()
    {
        return Inertia::render('Auth/Login');
    }

    public function login(Request $request)
    {
        $input = $request->validate(['email' => ['required', 'email', 'max:254'], 'password' => ['required', 'string', new PasswordBytes], 'remember' => ['sometimes', 'boolean']]);
        if (! Auth::attempt(['email' => Str::lower($input['email']), 'password' => $input['password'], 'is_active' => true], (bool) ($input['remember'] ?? false))) {
            throw ValidationException::withMessages(['email' => 'The email or password is incorrect, or your account is inactive.']);
        }
        $request->session()->regenerate();
        Inertia::clearHistory();

        return redirect()->intended(route('directory'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect()->route('login');
    }

    public function forgotPage()
    {
        return Inertia::render('Auth/ForgotPassword');
    }

    public function forgot(Request $request)
    {
        $input = $request->validate(['email' => ['required', 'email', 'max:254']]);
        Password::sendResetLink(['email' => Str::lower($input['email']), 'is_active' => true]);

        return back()->with('success', 'If this email belongs to an active account, a password reset link will be sent.');
    }

    public function resetPage(Request $request, string $token)
    {
        return Inertia::render('Auth/ResetPassword', [
            'token' => $token,
            'email' => $request->string('email')->substr(0, 254)->value(),
        ]);
    }

    public function reset(Request $request)
    {
        $input = $request->validate([
            'token' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', new PasswordBytes, 'confirmed', PasswordRule::min(12)],
        ]);
        $status = Password::reset([...$input, 'email' => Str::lower($input['email']), 'is_active' => true],
            function (User $user, string $password) {
                $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
                if (config('session.driver') === 'database') {
                    DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
                }
                event(new PasswordReset($user));
            });
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'The reset link is invalid or has expired. Request a new link.']);
        }

        return redirect()->route('login')->with('success', 'Your password was changed. Sign in with your new password.');
    }
}
