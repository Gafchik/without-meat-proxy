<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Nomeat\Network;
use App\Nomeat\PanelAccess;
use App\Nomeat\People;
use App\Nomeat\SecondFactor;
use App\Nomeat\SignIn;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public const PASSWORD = ['required', 'string', 'min:10', 'max:200', 'confirmed'];

    private const TAKEN = 'Такое или очень похожее имя уже занято. Если это ты и подключался через чат, попроси его: «дай ссылку на панель nomeat».';

    public const PASSWORD_MESSAGES = ['password.min' => 'Минимум 10 символов.', 'password.confirmed' => 'Пароли не совпадают.', 'password.*' => 'Введи пароль.'];

    public function __construct(private SignIn $signIn, private People $people) {}

    public function show(): Response
    {
        return Inertia::render('Login', ['registration' => config('nomeat.registration')]);
    }

    public function registration(): Response
    {
        abort_unless(config('nomeat.registration'), 404);

        return Inertia::render('Register');
    }

    public function register(Request $request, SecondFactor $second): RedirectResponse
    {
        abort_unless(config('nomeat.registration'), 404);

        $request->merge(['handle' => mb_strtolower(trim((string) $request->input('handle')))]);
        $data = $request->validate([
            'handle' => ['required', 'string', $this->handleRule(...)],
            'password' => self::PASSWORD,
        ], [
            'handle.required' => 'Придумай имя.',
            ...self::PASSWORD_MESSAGES,
        ]);

        // Counted only for a finished form, so typos do not use the attempts up
        if (RateLimiter::hit('panel-register:'.Network::current(), 3600) > config('nomeat.registrations_per_address')
            || RateLimiter::hit('panel-register', 86400) > config('nomeat.registrations_per_day')) {
            throw ValidationException::withMessages(['handle' => 'Слишком много регистраций. Попробуй позже.']);
        }

        try {
            $user = User::create([...$data, 'name' => $data['handle'], 'is_admin' => true, 'claimed_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['handle' => self::TAKEN]);
        }

        $this->signIn->enter($user);

        // Somebody who came from an invitation goes back to it, and there is no place for the codes there
        if (redirect()->getIntendedUrl() === null) {
            Inertia::flash('secret', ['kind' => 'codes', 'codes' => $second->newCodes($user)]);
        }

        return redirect()->intended('/groups');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(
            ['handle' => ['required', 'string', 'max:40'], 'password' => ['required', 'string', 'max:200'], 'code' => ['nullable', 'string', 'max:20']],
            ['handle.*' => 'Введи имя.', 'password.*' => 'Введи пароль.', 'code.*' => 'Введи код.'],
        );

        $result = $this->signIn->attempt(mb_strtolower(trim($data['handle'])), $data['password'], $data['code'] ?? null);

        if (is_string($result)) {
            throw ValidationException::withMessages(match ($result) {
                'often' => ['password' => 'Слишком много попыток. Подожди и попробуй позже.'],
                'wrong' => ['password' => 'Имя или пароль не подходят.'],
                'code' => ['code' => 'Введи код из приложения или один из запасных.'],
                'wrong_code' => ['code' => 'Код не подошёл.'],
            });
        }

        return redirect()->intended('/groups');
    }

    public function recovery(): Response
    {
        return Inertia::render('Recover');
    }

    public function recover(Request $request): RedirectResponse
    {
        $data = $request->validate(
            ['handle' => ['required', 'string', 'max:40'], 'code' => ['required', 'string', 'max:40'], 'password' => self::PASSWORD],
            ['handle.*' => 'Введи имя.', 'code.*' => 'Введи запасной код.', ...self::PASSWORD_MESSAGES],
        );

        if (! $this->signIn->recover(mb_strtolower(trim($data['handle'])), $data['code'], $data['password'])) {
            throw ValidationException::withMessages(['code' => 'Имя или код не подходят, либо было слишком много попыток. Каждый код работает один раз.']);
        }

        Inertia::flash('notice', 'Новый пароль сохранён, на других устройствах вход закончился. Если старый мог узнать кто-то ещё, отзови здесь и ключи компьютеров.');

        return redirect('/security');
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

        // Known from earlier: somebody who only forgot the password should look at the keys as well
        if ($user->tokens()->exists()) {
            Inertia::flash('notice', 'Пароль сохранён. Если к твоим чатам мог подключиться кто-то ещё, проверь ключи в разделе «Безопасность».');
        }

        $this->signIn->enter($user);

        return redirect('/groups');
    }

    private function handleRule(string $attribute, mixed $value, Closure $fail): void
    {
        if ($problem = $this->people->handleProblem((string) $value)) {
            $fail($problem === 'taken' ? self::TAKEN : PersonController::HANDLE_PROBLEMS[$problem]);
        }
    }
}
