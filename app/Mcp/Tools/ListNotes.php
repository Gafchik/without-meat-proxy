<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Notes;
use App\Nomeat\Wall;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_notes')]
#[Description('Shows the shared memory of a group with note ids and authors. Use it when your user asks what the group agreed on, or when you no longer have the notes from connect.')]
class ListNotes extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['group' => ['required', 'string', 'max:40']]);
        $notes = app(Notes::class)->of(app(Wall::class)->group($this->session($request), $data['group']));

        return ['notes' => $notes->map($this->presentNote(...))];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['session' => $this->sessionField($schema), 'group' => $schema->string()->description('Name of the group.')->required()];
    }
}
