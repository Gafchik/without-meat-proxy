<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\User;
use App\Nomeat\Contacts;
use App\Nomeat\Limits;
use App\Nomeat\NomeatException;
use App\Nomeat\PanelAccess;
use App\Nomeat\People;
use App\Nomeat\Signatures;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Admins see people they share a group with, and manage only those they added who have not come in yet. */
class PersonController extends Controller
{
    public const NAME_PROBLEMS = [
        'format' => 'До 60 символов: буквы, цифры, пробел, запятая, точка, дефис, + и &.',
        'mixed' => 'В одном слове буквы разных алфавитов. Напиши его на одном языке.',
        'reserved' => 'Так можно принять тебя за сам nomeat. Придумай другое.',
        'taken' => 'Так уже называется кто-то другой.',
    ];

    public const HANDLE_PROBLEMS = [
        'format' => 'До 40 символов, без пробелов: буквы, цифры, точка, дефис, подчёркивание.',
        'mixed' => 'В одном слове буквы разных алфавитов. Напиши его на одном языке.',
        'reserved' => 'Так можно принять человека за сам nomeat. Придумай другое.',
        'taken' => 'Такое или очень похожее имя уже занято.',
    ];

    public function __construct(private People $people) {}

    public function index(Request $request): Response
    {
        return Inertia::render('People', [
            'people' => fn () => $this->people->visibleTo($request->user()),
            'my_groups' => fn () => Group::where('owner_id', $request->user()->id)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['handle' => mb_strtolower(trim((string) $request->input('handle')))]);

        try {
            app(Limits::class)->naming($request->user());
        } catch (NomeatException) {
            return back()->withErrors(['handle' => 'Слишком много попыток за день. Продолжи завтра.']);
        }

        $data = $request->validate([
            'handle' => ['required', 'string', $this->handleRule(...)],
            'name' => ['nullable', 'string', 'max:100'],
            'groups' => ['array'],
            'groups.*' => [Rule::exists('groups', 'id')->where('owner_id', $request->user()->id)],
        ], [
            'handle.required' => 'Нужно короткое имя.',
        ]);

        try {
            $user = $this->people->add($request->user(), $data['handle'], $data['name'] ?? null, $data['groups'] ?? []);
        } catch (NomeatException) {
            if (($data['name'] ?? '') !== '' && $problem = app(Signatures::class)->shape(trim($data['name']))) {
                return back()->withErrors(['name' => self::NAME_PROBLEMS[$problem]]);
            }

            return back()->withErrors(['handle' => 'Больше людей сегодня добавить нельзя: ты дошёл до предела или на сервере слишком много новых. Человек может зарегистрироваться сам.']);
        }

        return $this->showLink($user);
    }

    public function rename(Request $request, Signatures $signatures): RedirectResponse
    {
        $name = trim($request->validate(['name' => ['required', 'string']], ['name.*' => 'Напиши имя.'])['name']);

        if ($problem = $signatures->problem($request->user(), null, $name)) {
            return back()->withErrors(['name' => self::NAME_PROBLEMS[$problem]]);
        }

        $signatures->set($request->user(), null, $name);

        return back();
    }

    /** Trust is given only here: an AI could be talked into it. */
    public function trust(Request $request, int $id, Contacts $contacts): RedirectResponse
    {
        $level = $request->validate(['level' => ['required', Rule::in(Contacts::LEVELS)]])['level'];
        $contacts->setTrust($request->user(), $this->known($request, $id), $level);

        return back();
    }

    public function block(Request $request, int $id, Contacts $contacts): RedirectResponse
    {
        $contacts->block($request->user(), $this->known($request, $id), $request->boolean('block'));

        return back();
    }

    private function known(Request $request, int $id): User
    {
        $person = $this->people->visibleTo($request->user())->firstWhere('id', $id);
        abort_if($person === null || $person['is_me'], 404);

        return User::findOrFail($id);
    }

    public function command(Request $request, int $id): RedirectResponse
    {
        $me = $request->user();
        $user = $id === $me->id ? $me : $this->invited($request, $id);

        return $this->showLink($user);
    }

    public function grantPanel(Request $request, int $id, PanelAccess $access): RedirectResponse
    {
        $user = $this->invited($request, $id);
        Inertia::flash('secret', ['kind' => 'panel', 'handle' => $user->handle, 'text' => $access->grant($user)]);

        return back();
    }

    public function revokePanel(Request $request, int $id): RedirectResponse
    {
        $this->people->revokePanel($this->invited($request, $id));

        return back();
    }

    public function disconnect(Request $request, int $id): RedirectResponse
    {
        $this->people->disconnect($this->invited($request, $id));

        return back();
    }

    private function handleRule(string $attribute, mixed $value, Closure $fail): void
    {
        if ($problem = $this->people->handleProblem((string) $value)) {
            $fail(self::HANDLE_PROBLEMS[$problem]);
        }
    }

    private function invited(Request $request, int $id): User
    {
        return User::where('invited_by', $request->user()->id)->whereNull('claimed_at')->findOrFail($id);
    }

    private function showLink(User $user): RedirectResponse
    {
        // Flash data is shown once and never gets into the browser history
        Inertia::flash('secret', [
            'kind' => 'connect',
            'handle' => $user->handle,
            'text' => $this->people->newLink(request()->user(), $user),
        ]);

        return back();
    }
}
