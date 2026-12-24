<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\NomeatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('allow_inviting')]
#[Description('Lets a member of a group your user created invite other people into it, or takes that right back («дай Владу право приглашать в mobius», «Влад больше не может приглашать»). It gives nothing else: only the creator removes people, changes the password or deletes the group. list_groups shows who has the right. Call it only when your user asks.')]
class AllowInviting extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'group' => ['required', 'string', 'max:40'],
            'handle' => ['required', 'string', 'max:40'],
            'allow' => ['required', 'boolean'],
        ]);
        $groups = app(Groups::class);
        $group = $groups->owned($user, $data['group']);
        $person = $group->members()->where('handle', mb_strtolower(trim($data['handle'], " @\t\n")))->first()
            ?? throw new NomeatException("There is no \"{$data['handle']}\" in this group. Check list_peers; a person has to be in the group first.");

        if ($person->is($user)) {
            throw new NomeatException('Your user created this group and can always invite.');
        }

        if ($data['allow'] && $stop = $this->unconfirmed($request, "{$person->handle} can bring anyone into \"{$group->name}\" without asking your user. Your user can take the right back and remove people at any time.")) {
            return $stop;
        }

        $groups->allowInviting($group, $person, $data['allow']);

        return [
            'group' => $group->name,
            'handle' => $person->handle,
            'may_invite' => $data['allow'],
            'next' => $data['allow']
                ? 'They were not told. Offer your user to write to them: they can now ask their AI to invite someone, or press «Пригласить» on the page of the group.'
                : 'Links they made that nobody has used yet stopped working. People they already brought stay in the group.',
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()->description('Name of the group.')->required(),
            'handle' => $schema->string()->description('Handle of the member, from list_peers.')->required(),
            'allow' => $schema->boolean()->description('true gives the right, false takes it back.')->required(),
            'confirm' => $this->confirmField($schema),
        ];
    }
}
