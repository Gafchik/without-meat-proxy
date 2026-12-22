<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Nomeat\PanelAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('Login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(
            ['handle' => ['required', 'string', 'max:40'], 'password' => ['required', 'string', 'max:200']],
            ['handle.*' => 'Введи имя.', 'password.*' => 'Введи пароль.'],
        );
        $handle = mb_strtolower(trim($data['handle']));
        $key = 'panel-login:'.$handle.'|'.$request->ip();

        if (RateLimiter::hit($key, 60) > 5) {
            throw ValidationException::withMessages(['password' => 'Слишком много попыток. Подожди минуту.']);
        }

        if (! Auth::attempt(['handle' => $handle, 'password' => $data['password'], 'is_admin' => true], remember: true)) {
            throw ValidationException::withMessages(['password' => 'Имя или пароль не подходят.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        return redirect()->intended('/groups');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    public function setup(string $token, PanelAccess $access): Response
    {
        return Inertia::render('Setup', ['token' => $token, 'handle' => $access->owner($token)?->handle]);
    }

    public function savePassword(Request $request, string $token, PanelAccess $access): RedirectResponse
    {
        $data = $request->validate(
            ['password' => ['required', 'string', 'min:10', 'max:200', 'confirmed']],
            ['password.min' => 'Минимум 10 символов.', 'password.confirmed' => 'Пароли не совпадают.', 'password.*' => 'Введи пароль.'],
        );
        $user = $access->setPassword($token, $data['password']);

        if ($user === null) {
            throw ValidationException::withMessages(['password' => 'Ссылка уже использована или устарела. Попроси новую.']);
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect('/groups');
    }
}
