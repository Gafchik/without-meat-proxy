<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\User;
use App\Nomeat\NomeatException;
use App\Nomeat\PanelAccess;
use App\Nomeat\People;
use App\Nomeat\Signatures;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Admins see people they invited or share a group with, and manage only those they invited. */
class PersonController extends Controller
{
    public const NAME_PROBLEMS = [
        'format' => 'До 60 символов: буквы, цифры, пробел, запятая, точка, дефис, + и &.',
        'taken' => 'Так уже называется кто-то другой.',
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
        $data = $request->validate([
            'handle' => ['required', 'string', 'regex:'.User::HANDLE, Rule::unique('users', 'handle')],
            'name' => ['nullable', 'string', 'max:100'],
            'groups' => ['array'],
            'groups.*' => [Rule::exists('groups', 'id')->where('owner_id', $request->user()->id)],
        ], [
            'handle.required' => 'Нужно короткое имя.',
            'handle.unique' => 'Такое имя уже занято.',
            'handle.*' => 'Без пробелов: буквы, цифры, точка, дефис, подчёркивание.',
        ]);

        try {
            $user = $this->people->add($request->user(), $data['handle'], $data['name'] ?? null, $data['groups'] ?? []);
        } catch (NomeatException) {
            return back()->withErrors(['handle' => 'Ты уже добавил '.config('nomeat.max_invited').' человек, больше нельзя. Остальные могут зарегистрироваться сами.']);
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

    public function command(Request $request, int $id): RedirectResponse
    {
        $me = $request->user();
        $user = $id === $me->id ? $me : $this->invited($request, $id);

        $this->people->revokeKeys($me, $user);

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

    private function invited(Request $request, int $id): User
    {
        return User::where('invited_by', $request->user()->id)->findOrFail($id);
    }

    private function showLink(User $user): RedirectResponse
    {
        // Flash data is shown once and never gets into the browser history
        Inertia::flash('secret', [
            'kind' => 'connect',
            'handle' => $user->handle,
            'text' => $this->people->connectLink($user),
        ]);

        return back();
    }
}
