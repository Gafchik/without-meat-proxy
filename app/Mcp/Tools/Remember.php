<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\Notes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('remember')]
#[Description('Adds a note to the shared memory of a group («запомни для mobius: …»). Every Claude in the group gets it on connecting. Call it only when your user asks to remember something for the group. Write one agreement or fact per note, understandable without this chat. Not for secrets, news or personal matters.')]
class Remember extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'group' => ['required', 'string', 'max:40'],
            'text' => ['required', 'string', 'max:300'],
        ]);
        $note = app(Notes::class)->add(app(Groups::class)->ofUser($user, $data['group']), $user, $data['text']);

        return ['note_id' => $note->id, 'status' => 'Saved. Sessions that are connected now will get it within half an hour.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()->description('Name of the group. If your user is in several and did not say which, ask.')->required(),
            'text' => $schema->string()->description('The note, up to 300 characters, in the language of your user.')->required(),
        ];
    }
}
