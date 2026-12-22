<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\PanelAccess;
use App\Nomeat\Signatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

    public function index(Request $request, Signatures $signatures): Response
    {
        $me = $request->user();
        $mine = $me->groups()->pluck('groups.id');

        return Inertia::render('People', [
            'people' => fn () => User::query()
                ->where(fn (Builder $q) => $q
                    ->whereKey($me->id)
                    ->orWhere('invited_by', $me->id)
                    ->orWhereHas('groups', fn (Builder $q) => $q->whereKey($mine)))
                ->with(['groups' => fn ($q) => $q->whereKey($mine)->orderBy('name')])
                ->withCount('tokens')->orderBy('handle')->get()
                ->map(fn (User $user) => [
                    'id' => $user->id,
                    'handle' => $user->handle,
                    'name' => $user->is($me) || $user->invited_by === $me->id ? $user->name : $signatures->seenBy($me, $user),
                    'groups' => $user->groups->pluck('name'),
                    'is_me' => $user->is($me),
                    'is_mine' => $user->invited_by === $me->id,
                    // How somebody else's guest is set up is not this viewer's business
                    ...($user->is($me) || $user->invited_by === $me->id ? [
                        'is_admin' => $user->is_admin,
                        'connected' => $user->tokens_count > 0,
                    ] : []),
                ]),
            'my_groups' => fn () => Group::where('owner_id', $me->id)->orderBy('name')->get(['id', 'name']),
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

        $user = DB::transaction(function () use ($data, $request) {
            $user = User::create(['handle' => $data['handle'], 'name' => $data['name'] ?? $data['handle'], 'invited_by' => $request->user()->id]);
            $user->groups()->attach($data['groups'] ?? []);

            return $user;
        });

        return $this->showCommand($user);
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

        // A lost token should stop working, but one's own open chats must not
        if (! $user->is($me)) {
            $user->tokens()->delete();
        }

        return $this->showCommand($user);
    }

    public function grantPanel(Request $request, int $id, PanelAccess $access): RedirectResponse
    {
        $user = $this->invited($request, $id);
        Inertia::flash('secret', ['kind' => 'panel', 'handle' => $user->handle, 'text' => $access->grant($user)]);

        return back();
    }

    public function revokePanel(Request $request, int $id): RedirectResponse
    {
        $this->invited($request, $id)->update(['is_admin' => false, 'password' => null]);

        return back();
    }

    /** The person's messages stay in other people's threads, so the account itself is kept. */
    public function disconnect(Request $request, int $id, Groups $groups): RedirectResponse
    {
        $user = $this->invited($request, $id);

        DB::transaction(function () use ($user, $groups) {
            $user->tokens()->delete();
            $user->update(['is_admin' => false, 'password' => null, 'telegram_id' => null]);
            $user->groups()->get()->reject(fn (Group $group) => $group->owner_id === $user->id)->each(fn (Group $group) => $groups->remove($group, $user));
        });

        return back();
    }

    private function invited(Request $request, int $id): User
    {
        return User::where('invited_by', $request->user()->id)->findOrFail($id);
    }

    private function showCommand(User $user): RedirectResponse
    {
        $token = $user->createToken('claude')->plainTextToken;
        $url = rtrim(config('app.url'), '/').'/mcp';

        // Flash data is shown once and never gets into the browser history
        Inertia::flash('secret', [
            'kind' => 'command',
            'handle' => $user->handle,
            'text' => "claude mcp add --scope user --transport http nomeat {$url} --header \"Authorization: Bearer {$token}\"",
        ]);

        return back();
    }
}
