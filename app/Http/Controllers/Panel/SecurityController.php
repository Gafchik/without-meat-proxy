<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Key;
use App\Models\KeyPlace;
use App\Models\SecurityEvent;
use App\Nomeat\Emergency;
use App\Nomeat\Erasure;
use App\Nomeat\Journal;
use App\Nomeat\Keys;
use App\Nomeat\PanelAccess;
use App\Nomeat\Places;
use App\Nomeat\SecondFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The person's own account: keys, ways to come in, and what happened to it. */
class SecurityController extends Controller
{
    private const NEW_SECRET = 'nomeat.second_factor';

    public function __construct(private Keys $keys, private SecondFactor $second, private Journal $journal, private Places $places) {}

    public function index(Request $request): Response
    {
        $me = $request->user();

        return Inertia::render('Security', [
            'keys' => fn () => $this->keys->of($me)->map(fn (Key $key) => [
                'id' => $key->id,
                'name' => $key->name,
                'ip' => $key->ip,
                'agent' => $key->agent,
                'groups' => $key->group_ids === null ? null : $me->groups()->whereKey($key->group_ids)->orderBy('name')->pluck('name'),
                'used' => $key->last_used_at?->diffForHumans(),
                'made' => $key->created_at->diffForHumans(),
            ]),
            'places' => fn () => $this->places->waiting($me)->get()->map(fn (KeyPlace $place) => [
                'id' => $place->id, 'key_id' => $place->key_id, 'key' => $place->key->name, 'ip' => $place->ip, 'agent' => $place->agent, 'when' => $place->created_at->diffForHumans(),
            ]),
            'my_groups' => fn () => Group::where('owner_id', $me->id)->orderBy('name')->pluck('name'),
            'stopped' => fn () => $me->stopped_at !== null,
            'hidden' => fn () => $me->hide_presence,
            'idle_days' => config('nomeat.key_idle_days'),
            'second_factor' => fn () => $this->second->enabled($me),
            'codes_left' => fn () => count($me->recovery_codes ?? []),
            'events' => fn () => $this->journal->of($me)->map(fn (SecurityEvent $event) => [
                'id' => $event->id,
                'text' => $this->journal->line($event),
                'when' => $event->created_at->diffForHumans(),
            ]),
        ]);
    }

    public function stop(Request $request, Emergency $emergency): RedirectResponse
    {
        $emergency->stop($request->user());

        return back();
    }

    public function resume(Request $request, Emergency $emergency): RedirectResponse
    {
        $emergency->resume($request->user());

        return back();
    }

    public function presence(Request $request): RedirectResponse
    {
        $request->user()->update(['hide_presence' => $request->boolean('hide')]);

        return back();
    }

    public function openKey(Request $request, int $id): RedirectResponse
    {
        abort_unless($this->keys->openAll($request->user(), $id), 404);

        return back();
    }

    /** «Это я»: the key may be used from there too. */
    public function allowPlace(Request $request, int $id): RedirectResponse
    {
        abort_unless($this->places->allow($request->user(), $id), 404);

        return back();
    }

    public function revokeKey(Request $request, int $id): RedirectResponse
    {
        abort_if($this->keys->revoke($request->user(), [$id]) === 0, 404);

        return back();
    }

    public function revokeKeys(Request $request): RedirectResponse
    {
        $this->keys->revoke($request->user());

        return back();
    }

    public function changePassword(Request $request, PanelAccess $access): RedirectResponse
    {
        $this->confirmPassword($request);
        $password = $request->validate(['password' => AuthController::PASSWORD], AuthController::PASSWORD_MESSAGES)['password'];
        $access->change($request->user(), $password);
        $this->stayHere($request);
        Inertia::flash('notice', 'Пароль сменён, на других устройствах ты вышел из панели. Если старый пароль мог узнать кто-то ещё, отзови и ключи компьютеров.');

        return back();
    }

    /** Ends the other sessions of the panel; keys of computers are a separate matter. */
    public function signOutElsewhere(Request $request): RedirectResponse
    {
        $this->confirmPassword($request);
        Auth::logoutOtherDevices($request->input('current_password'));
        $request->user()->setRememberToken(str()->random(60));
        $request->user()->save();
        $this->stayHere($request);
        $this->journal->add($request->user(), 'signed_out_everywhere');
        Inertia::flash('notice', 'Готово: на всех других устройствах вход в панель закончился.');

        return back();
    }

    /** Also for a new phone: the old secret works until the new one is confirmed. The secret waits in the session until a code proves that the app has it. */
    public function startSecondFactor(Request $request): RedirectResponse
    {
        $this->confirmPassword($request);
        $secret = $this->second->newSecret();
        $request->session()->put(self::NEW_SECRET, encrypt($secret));
        Inertia::flash('second_factor', ['secret' => $secret, 'address' => $this->second->address($request->user(), $secret)]);

        return back();
    }

    public function enableSecondFactor(Request $request): RedirectResponse
    {
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:20']], ['code.*' => 'Введи код из приложения.'])['code'];
        $secret = $request->session()->get(self::NEW_SECRET);
        abort_if($secret === null, 422);
        $secret = decrypt($secret);

        if (! $this->second->matches($request->user(), $secret, $code)) {
            throw ValidationException::withMessages(['code' => 'Код не подошёл. Проверь, что время на телефоне верное, и введи следующий.']);
        }

        $request->session()->forget(self::NEW_SECRET);
        $this->second->set($request->user(), $secret);

        if (($request->user()->recovery_codes ?? []) === []) {
            $this->showCodes($request);
        }

        return back();
    }

    public function disableSecondFactor(Request $request): RedirectResponse
    {
        $this->confirmPassword($request);

        if (config('nomeat.owners_second_check') && Group::where('owner_id', $request->user()->id)->exists()) {
            throw ValidationException::withMessages(['current_password' => 'У тебя есть свои группы, поэтому выключить нельзя. Сменил телефон? Нажми «Другой телефон».']);
        }

        $this->second->set($request->user(), null);

        return back();
    }

    public function newCodes(Request $request): RedirectResponse
    {
        $this->confirmPassword($request);
        $this->showCodes($request);

        return back();
    }

    /** Gone for good, with the groups the person created. */
    public function deleteAccount(Request $request, Erasure $erasure): RedirectResponse
    {
        $this->confirmPassword($request);
        $user = $request->user();
        Auth::logout();
        $erasure->account($user);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    private function showCodes(Request $request): void
    {
        Inertia::flash('secret', ['kind' => 'codes', 'codes' => $this->second->newCodes($request->user())]);
    }

    /** An open panel on somebody else's screen must not be enough to take the account. */
    private function confirmPassword(Request $request): void
    {
        if (RateLimiter::hit("nomeat:confirm-password:{$request->user()->id}", 600) > 10) {
            throw ValidationException::withMessages(['current_password' => 'Слишком много попыток. Подожди 10 минут.']);
        }

        $request->validate(['current_password' => ['required', 'string', 'current_password']], ['current_password.*' => 'Пароль не подходит.']);
        RateLimiter::clear("nomeat:confirm-password:{$request->user()->id}");
    }

    private function stayHere(Request $request): void
    {
        Auth::login($request->user(), remember: true);
        $request->session()->regenerate();
    }
}
