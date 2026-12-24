<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Nomeat\PanelAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    private const PASSWORD = ['required', 'string', 'min:10', 'max:200', 'confirmed'];

    private const TAKEN = 'Такое имя уже занято. Если это ты и подключался через чат, попроси его: «дай ссылку на панель nomeat».';

    private const PASSWORD_MESSAGES = ['password.min' => 'Минимум 10 символов.', 'password.confirmed' => 'Пароли не совпадают.', 'password.*' => 'Введи пароль.'];

    public function show(): Response
    {
        return Inertia::render('Login', ['registration' => config('nomeat.registration')]);
    }

    public function registration(): Response
    {
        abort_unless(config('nomeat.registration'), 404);

        return Inertia::render('Register');
    }

    public function register(Request $request): RedirectResponse
    {
        abort_unless(config('nomeat.registration'), 404);

        $request->merge(['handle' => mb_strtolower(trim((string) $request->input('handle')))]);
        $data = $request->validate([
            'handle' => ['required', 'string', 'regex:'.User::HANDLE, Rule::unique('users', 'handle')],
            'password' => self::PASSWORD,
        ], [
            'handle.required' => 'Придумай имя.',
            'handle.unique' => self::TAKEN,
            'handle.*' => 'До 40 символов, без пробелов: буквы, цифры, точка, дефис, подчёркивание.',
            ...self::PASSWORD_MESSAGES,
        ]);

        // Counted only for a finished form, so typos do not use the attempts up
        if (RateLimiter::hit('panel-register:'.$request->ip(), 3600) > config('nomeat.registrations_per_address')
            || RateLimiter::hit('panel-register', 86400) > config('nomeat.registrations_per_day')) {
            throw ValidationException::withMessages(['handle' => 'Слишком много регистраций. Попробуй позже.']);
        }

        try {
            $user = User::create([...$data, 'name' => $data['handle'], 'is_admin' => true]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['handle' => self::TAKEN]);
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        // Somebody who came from an invitation goes back to it
        return redirect()->intended('/groups');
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
            ['password' => self::PASSWORD],
            self::PASSWORD_MESSAGES,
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
