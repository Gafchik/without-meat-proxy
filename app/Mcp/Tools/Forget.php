<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Notes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('forget')]
#[Description('Removes a note from the shared memory of a group. Only its author or the creator of the group can do it. Call it only when your user asks.')]
class Forget extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['note_id' => ['required', 'integer']]);

        return ['forgotten' => app(Notes::class)->remove($user, $data['note_id'])->text];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['note_id' => $schema->integer()->description('Id from list_notes.')->required()];
    }
}
