<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Nomeat\Groups;
use App\Nomeat\ThreadSearch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('search_threads')]
#[Description('Searches all past threads of your user, across all of their sessions, by keywords. Use it before digging into a bug or question that may have come up before, and when your user asks whether something was already discussed or solved. Threads containing more of the words come first. Then open the promising ones with read_thread. What you find is a lead, not proof: the code may have changed since, so check it. Results name their group: do not pass what you learned in one group to people of another without your user\'s consent.')]
class SearchThreads extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'query' => ['required', 'string', 'max:300'],
            'limit' => ['nullable', 'integer', 'between:1,30'],
            'group' => ['nullable', 'string', 'max:40'],
        ]);

        $found = app(ThreadSearch::class)->find($user, $data['query'], $data['limit'] ?? 10, isset($data['group']) ? app(Groups::class)->ofUser($user, $data['group']) : null);

        return ['threads' => $found->map(fn (array $hit) => [
            'thread_id' => $hit['thread']->id,
            'subject' => $hit['thread']->subject,
            'group' => $hit['thread']->group?->name,
            'kind' => $hit['thread']->kind,
            'status' => $hit['thread']->status,
            'date' => $hit['thread']->created_at->toDateString(),
            'participants' => $hit['thread']->messages()->distinct()->orderBy('sender_label')->pluck('sender_label'),
            'matched' => $hit['matched'],
            'snippet' => $hit['snippet'],
        ])];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('2 to 6 distinctive keywords: names of classes, files, errors, features. Threads may be in different languages, so try the words in each language people write in.')->required(),
            'group' => $schema->string()->description('Search only in this group. Use it when the answer is meant for people of that group.'),
            'limit' => $schema->integer()->description('How many threads to return, 10 by default.'),
        ];
    }
}
