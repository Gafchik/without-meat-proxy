<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Claim;
use App\Models\Group;
use App\Models\LinkSession;
use App\Models\Note;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Invites;
use App\Nomeat\Keys;
use App\Nomeat\Limits;
use App\Nomeat\MeatCounter;
use App\Nomeat\NomeatException;
use App\Nomeat\Notes;
use App\Nomeat\People;
use App\Nomeat\Presence;
use App\Nomeat\Signatures;
use App\Nomeat\Work;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** People see only their own groups here, and only the creator manages one; inviting can be shared. */
class GroupController extends Controller
{
    private const NEEDS_PASSWORD = 'На этом сервере группе нужен пароль. Можно нажать «Придумать», а людей приглашать ссылкой.';

    public function __construct(private Groups $groups, private Presence $presence) {}

    public function index(Request $request, MeatCounter $counter): Response
    {
        return Inertia::render('Groups', [
            'meat' => function () use ($request, $counter) {
                $week = $counter->week($request->user());

                return ['total' => $week['total'], 'levels' => (object) $week['groups']->map(fn (array $meat) => $meat['level'])->all()];
            },
            'keep_days' => config('nomeat.keep_days'),
            'may_create' => fn () => $this->groups->mayCreate($request->user()),
            'connected' => fn () => $request->user()->tokens()->exists(),
            'joinable' => fn () => $this->groups->joinable($request->user())
                ->map(fn (Group $group) => ['name' => $group->name, 'has_password' => $group->password !== null]),
            'groups' => fn () => $request->user()->groups()->withCount('members')->orderBy('name')->get()
                ->map(fn (Group $group) => [
                    ...$this->summary($group, $request->user()),
                    'people' => $group->members_count,
                    'online' => $this->groups->sessionsIn($group)->filter(fn (LinkSession $session) => $this->presence->shown($session, $request->user()))->count(),
                ]),
        ]);
    }

    public function show(Request $request, int $id, MeatCounter $counter, Signatures $signatures): Response
    {
        $group = $this->visible($request, $id);

        return Inertia::render('Group', [
            'group' => fn () => $this->summary($group, $request->user()),
            'meat' => fn () => $counter->week($request->user())['groups'][$group->id],
            'work' => fn () => app(Work::class)->activeIn($group)->get()->map(fn (Claim $claim) => [
                'id' => $claim->id,
                'who' => $claim->session->label(),
                'model' => $claim->session->model,
                'online' => $this->presence->shown($claim->session, $request->user()),
                'about' => $claim->about,
                'repo' => $claim->repo,
                'branch' => $claim->branch,
                'paths' => $claim->paths,
            ]),
            'notes' => function () use ($group, $request, $signatures) {
                $names = $signatures->in($group);

                return app(Notes::class)->onPage($group, $request->user())->map(fn (Note $note) => [
                    'id' => $note->id,
                    'text' => $note->text,
                    'by' => $note->author ? $names[$note->user_id] ?? $note->author->handle : null,
                    'waiting' => $note->approved_at === null,
                    'can_remove' => in_array($request->user()->id, [$note->user_id, $group->owner_id], true),
                ]);
            },
            'banned' => fn () => $group->owner_id === $request->user()->id ? $group->banned()->orderBy('handle')->get(['users.id', 'handle']) : [],
            'members' => function () use ($group, $request) {
                $sessions = $this->groups->sessionsIn($group)->groupBy('user_id');
                $about = $this->groups->descriptions($group);
                $viewer = $request->user();

                return $group->members()->orderBy('handle')->get()->map(fn (User $user) => [
                    'id' => $user->id,
                    'handle' => $user->handle,
                    'name' => $user->pivot->signature ?? $user->name,
                    'signature' => $user->is($request->user()) ? $user->pivot->signature : null,
                    'is_me' => $user->is($request->user()),
                    'is_owner' => $user->id === $group->owner_id,
                    'can_invite' => (bool) $user->pivot->can_invite,
                    'sessions' => $sessions->get($user->id, collect())->map(fn (LinkSession $session) => [
                        'name' => $session->name,
                        'model' => $session->model,
                        'about' => $about->get($session->id),
                        'hidden' => ! $this->presence->visible($session, $viewer),
                        'online' => $this->presence->shown($session, $viewer),
                        'last_seen' => $this->presence->visible($session, $viewer) ? $session->last_seen_at?->diffForHumans() : null,
                    ])->values(),
                ]);
            },
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['name' => mb_strtolower(trim((string) $request->input('name')))]);

        try {
            app(Limits::class)->naming($request->user());
        } catch (NomeatException) {
            return back()->withErrors(['name' => 'Слишком много попыток за день. Продолжи завтра.']);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'regex:'.Groups::NAME, Rule::unique('groups', 'name')],
            ...$this->accessRules(),
        ], [
            'name.required' => 'Придумай название.',
            'name.unique' => 'Такое название уже занято.',
            'name.*' => 'До 40 символов: буквы, цифры, пробел, точка, дефис, подчёркивание.',
            ...$this->accessMessages(),
        ]);

        try {
            $group = $this->groups->create($request->user(), $data['name'], $data['password'] ?? null, $request->boolean('listed'));
        } catch (NomeatException) {
            if (! $this->groups->mayCreate($request->user())) {
                return back()->withErrors(['name' => 'Сначала включи вторую проверку в разделе «Безопасность».']);
            }

            if (! isset($data['password']) && ! config('nomeat.open_groups')) {
                return back()->withErrors(['password' => self::NEEDS_PASSWORD]);
            }

            return back()->withErrors(['name' => 'У тебя уже '.config('nomeat.max_groups').' групп, больше нельзя. Удали ненужную.']);
        }

        return redirect("/groups/{$group->id}");
    }

    public function join(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40'], 'password' => ['nullable', 'string', 'max:200']], ['name.*' => 'Напиши название группы.', 'password.*' => 'Пароль слишком длинный.']);

        try {
            $group = $this->groups->enter($request->user(), $data['name'], $data['password'] ?? null);
        } catch (NomeatException) {
            // One text for every reason, so hidden groups cannot be discovered
            return back()->withErrors(['password' => 'Не вышло: такой группы нет или пароль не подходит. После нескольких ошибок вход закрывается на 10 минут.']);
        }

        app(Keys::class)->shut($request->user(), $group) && Inertia::flash('notice', self::shutNotice($group));

        return redirect("/groups/{$group->id}");
    }

    public function leave(Request $request, int $id): RedirectResponse
    {
        $group = $this->visible($request, $id);
        abort_if($group->owner_id === $request->user()->id, 422);
        $this->groups->remove($group, $request->user());

        return redirect('/groups');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $group = $this->managed($request, $id);
        $data = $request->validate($this->accessRules(), $this->accessMessages());

        try {
            $this->groups->setAccess($group, $data['password'] ?? null, $request->boolean('listed'));
        } catch (NomeatException) {
            return back()->withErrors(['password' => self::NEEDS_PASSWORD]);
        }

        return back();
    }

    /** Changes only the visibility and keeps the current password. */
    public function visibility(Request $request, int $id): RedirectResponse
    {
        $group = $this->managed($request, $id);
        $group->update(['listed' => $request->boolean('listed') || $group->password === null]);

        return back();
    }

    public function invite(Request $request, int $id, Invites $invites): RedirectResponse
    {
        $group = $this->visible($request, $id);
        abort_unless($this->groups->mayInvite($group, $request->user()), 404);
        try {
            Inertia::flash('secret', ['kind' => 'connect', 'invite' => true, 'group' => $group->name, 'text' => $invites->create($request->user(), $group)]);
        } catch (NomeatException) {
            Inertia::flash('notice', 'На сегодня приглашений хватит, продолжи завтра.');
        }

        return back();
    }

    public function allowInviting(Request $request, int $id, int $userId): RedirectResponse
    {
        $group = $this->managed($request, $id);
        abort_if($userId === $group->owner_id, 422);
        $allow = $request->validate(['allow' => ['required', 'boolean']])['allow'];
        $this->groups->allowInviting($group, $group->members()->findOrFail($userId), (bool) $allow);

        return back();
    }

    public function removeMember(Request $request, int $id, int $userId): RedirectResponse
    {
        $group = $this->managed($request, $id);
        abort_if($userId === $group->owner_id, 422);
        $this->groups->{$request->boolean('ban') ? 'ban' : 'expel'}($group, $group->members()->findOrFail($userId));

        return back();
    }

    public function unban(Request $request, int $id, int $userId): RedirectResponse
    {
        $this->managed($request, $id)->banned()->detach($userId);

        return back();
    }

    public function retention(Request $request, int $id): RedirectResponse
    {
        $days = $request->validate(['keep_days' => ['nullable', 'integer', Rule::in([7, 30, 90, 365])]])['keep_days'] ?? null;
        $this->managed($request, $id)->update(['keep_days' => $days]);

        return back();
    }

    public function approveNote(Request $request, int $noteId, Notes $notes): RedirectResponse
    {
        $notes->approve($request->user(), $noteId);

        return back();
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $this->managed($request, $id)->delete();

        return redirect('/groups');
    }

    public function sign(Request $request, int $id, Signatures $signatures): RedirectResponse
    {
        $group = $this->visible($request, $id);
        $text = trim((string) $request->validate(['signature' => ['nullable', 'string']])['signature']) ?: null;

        if ($text !== null && $problem = $signatures->problem($request->user(), $group, $text)) {
            return back()->withErrors(['signature' => PersonController::NAME_PROBLEMS[$problem]]);
        }

        $signatures->set($request->user(), $group, $text);

        return back();
    }

    public function addNote(Request $request, int $id, Notes $notes): RedirectResponse
    {
        $group = $this->visible($request, $id);
        $data = $request->validate(['text' => ['required', 'string', 'max:300']], ['text.*' => 'Напиши заметку, до 300 символов.']);

        try {
            $notes->add($group, $request->user(), $data['text']);
        } catch (NomeatException) {
            return back()->withErrors(['text' => 'Не сохранилось: похоже, в заметке есть пароль или ключ, либо заметок уже слишком много: до '.config('nomeat.max_notes').' на группу и до '.config('nomeat.max_notes_member').' от одного участника.']);
        }

        return back();
    }

    public function removeNote(Request $request, int $noteId, Notes $notes): RedirectResponse
    {
        try {
            $notes->remove($request->user(), $noteId);
        } catch (NomeatException) {
            abort(404);
        }

        return back();
    }

    /** @return array<string, mixed> */
    private function summary(Group $group, User $viewer): array
    {
        return [
            'id' => $group->id,
            'name' => $group->name,
            'has_password' => $group->password !== null,
            'listed' => $group->listed,
            'is_mine' => $group->owner_id === $viewer->id,
            'can_invite' => $this->groups->mayInvite($group, $viewer),
            'keep_days' => $group->keep_days,
        ];
    }

    // 404 rather than 403: outsiders should not learn that a group exists
    /** The way for one's own chats: connects nomeat if needed and leads straight into this group. */
    public function connect(Request $request, int $id, People $people): RedirectResponse
    {
        $group = $this->visible($request, $id);
        Inertia::flash('secret', [
            'kind' => 'connect',
            'own' => true,
            'only' => ! $request->boolean('all'),
            'handle' => $request->user()->handle,
            'group' => $group->name,
            'text' => $people->newLink($request->user(), $request->user(), $group, $request->boolean('all')),
        ]);

        return back();
    }

    public static function shutNotice(Group $group): string
    {
        return "Чаты на твоих компьютерах эту группу пока не видят. Скажи чату «зайди в {$group->name}» и разреши, когда он спросит.";
    }

    private function visible(Request $request, int $id): Group
    {
        return $request->user()->groups()->findOrFail($id);
    }

    private function managed(Request $request, int $id): Group
    {
        return Group::where('owner_id', $request->user()->id)->findOrFail($id);
    }

    private function accessRules(): array
    {
        return ['password' => ['nullable', 'string', 'min:'.config('nomeat.min_group_password'), 'max:200'], 'listed' => ['boolean']];
    }

    private function accessMessages(): array
    {
        return ['password.*' => 'Пароль: от '.config('nomeat.min_group_password').' до 200 символов. Можно нажать «Придумать».'];
    }
}
