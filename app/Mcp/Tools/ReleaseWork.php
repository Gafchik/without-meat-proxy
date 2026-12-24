<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Work;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('release_work')]
#[Description('Takes back the announcement made with claim_work. Call it when the work is finished, merged or dropped. Announcements also expire on their own.')]
class ReleaseWork extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate(['repo' => ['nullable', 'string', 'max:200']]);

        return ['released' => app(Work::class)->release($this->session($request), $data['repo'] ?? null)];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'repo' => $schema->string()->description('Only this repository. All announcements of the session by default.'),
        ];
    }
}
