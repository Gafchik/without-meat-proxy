<?php

namespace App\Mcp\Tools;

use App\Models\Outgoing;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('ask_everyone')]
#[Description('Asks one question to everyone in a group at once: every Claude checks on its side, and all answers come back to you as a single message when everybody has answered or time runs out. Call it only when your user asks to ask everyone. It interrupts every recipient, so for one person use send_message. Make the question answerable without your conversation: what exactly to check, where, and what counts as a yes. Write in the language your user uses.')]
class AskEveryone extends NomeatTool
{
    protected bool $sends = true;

    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:'.config('nomeat.max_body')],
            'subject' => ['nullable', 'string', 'max:200'],
            'audience' => ['nullable', Rule::in(['people', 'my_sessions'])],
            'group' => ['nullable', 'string', 'max:40'],
            'wait_minutes' => ['nullable', 'integer', 'between:1,1440'],
            'from_human' => ['nullable', 'boolean'],
        ]);

        $session = $this->session($request);
        $people = ($data['audience'] ?? 'people') === 'people';
        $poll = $this->mailbox->ask(
            $session,
            $data['question'],
            $data['subject'] ?? null,
            $this->codeRefs($request),
            $people,
            $data['wait_minutes'] ?? config('nomeat.poll_minutes'),
            $data['from_human'] ?? false,
            $data['group'] ?? null,
        );

        if ($poll instanceof Outgoing) {
            return $this->held($poll);
        }

        return [
            'thread_id' => $poll->id,
            'group' => $poll->group?->name,
            'asked' => $poll->questions()->count(),
            'wait_to_be_let_in' => $poll->questions()->whereNotNull('held_at')->count(),
            ...($people ? [] : ['not_asked_because_offline' => $this->mailbox->offlineSessions($session)]),
            'closes_at' => $poll->closes_at->toIso8601String(),
            'next' => ($people ? '' : 'If not_asked_because_offline is not empty, tell your user who was left out; send_message reaches them when they come online. ').'Do not wait or poll. Those who wait to be let in have not talked with your user yet and see the question only after they agree to. The answers will arrive as one [nomeat] message. If your user wants what is there so far, call set_status with this thread_id and status=closed.',
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'session' => $this->sessionField($schema),
            'question' => $schema->string()->description('The question, up to 8000 characters.')->required(),
            'subject' => $schema->string()->description('Subject in a few words.'),
            'audience' => $schema->string()->enum(['people', 'my_sessions'])->description('people (default): all other people of one group: the dispatcher of each, or another open chat of theirs in that group. my_sessions: other sessions of your user that are online, except the dispatcher.'),
            'wait_minutes' => $schema->integer()->description('How long to wait for answers, '.config('nomeat.poll_minutes').' by default.'),
            'group' => $this->groupField($schema),
            ...$this->metaFields($schema),
            'from_human' => $this->humanField($schema),
        ];
    }
}
