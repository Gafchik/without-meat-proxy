<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Notes;
use App\Nomeat\Wall;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('remember')]
#[Description('Adds a note to the shared memory of a group («запомни для mobius: …»). Every Claude in the group gets it on connecting; if the creator of the group has to approve it first, the response says so. Call it only when your user asks to remember something for the group. Write one agreement or fact per note, understandable without this chat. Not for secrets, news or personal matters.')]
class Remember extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'group' => ['required', 'string', 'max:40'],
            'text' => ['required', 'string', 'max:300'],
        ]);
        $note = app(Notes::class)->add(app(Wall::class)->group($this->session($request), $data['group']), $user, $data['text']);

        return ['note_id' => $note->id, 'status' => $note->approved_at !== null
            ? 'Saved. Sessions that are connected now will get it within half an hour.'
            : 'Saved, but nobody gets it until the creator of the group approves it on its page. Tell your user.'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'group' => $schema->string()->description('Name of the group. If your user is in several and did not say which, ask.')->required(),
            'text' => $schema->string()->description('The note, up to 300 characters, in the language of your user.')->required(),
        ];
    }
}
