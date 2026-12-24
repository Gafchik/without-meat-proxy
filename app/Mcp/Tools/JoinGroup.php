<?php

namespace App\Mcp\Tools;

use App\Models\Outgoing;
use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Notes;
use App\Nomeat\Signatures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('join_group')]
#[Description('Lets a session into a group («зайди в mobius, пароль …»). Call it only when your user asks: people of the group will see the name and description of this session and can write to it. The password is needed once per person; after that the server remembers your user, and any of their sessions enters without it. Do not save the password to files or memory. A session that is already in a group enters one more only after your user presses a button in the panel or Telegram, because it will then see both; a separate chat for each group is better. The dispatcher is in all groups of your user automatically.')]
class JoinGroup extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'group' => ['required', 'string', 'max:40'],
            'password' => ['nullable', 'string', 'max:200'],
            'about' => ['nullable', 'string', 'max:200'],
        ]);
        $session = $this->session($request);
        $groups = app(Groups::class);
        $group = $groups->join($session, $data['group'], $data['password'] ?? null, $data['about'] ?? null);

        if ($group instanceof Outgoing) {
            return $this->held($group);
        }

        return [
            'joined' => $group->name,
            'session' => $session->name,
            'your_user_is_called' => app(Signatures::class)->in($group)[$user->id],
            'group_notes' => app(Notes::class)->onJoining($session, $group)->map($this->presentNote(...)),
            'session_groups' => $groups->ofSession($session)->pluck('name'),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'group' => $schema->string()->description('Name of the group. If your user says it differently («мобиус» for "mobius"), take the spelling from list_groups.')->required(),
            'about' => $schema->string()->description('What this session does for this group, in one phrase; only its people see it. Name nothing from other groups.'),
            'password' => $schema->string()->description('Join code of the group, exactly as your user gave it in this conversation. It is shared by the group and is not anyone\'s account password. Leave it out for open groups and groups your user is already in.'),
        ];
    }
}
