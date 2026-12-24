<?php

namespace App\Nomeat;

use App\Models\Outgoing;
use App\Models\Question;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/** Optional bot that brings questions to the phone. Without a token everything here does nothing. */
class Telegram
{
    public function enabled(): bool
    {
        return (bool) config('nomeat.telegram_token');
    }

    /** One-time link that ties a Telegram account to a person. */
    public function connectLink(User $user): ?string
    {
        $bot = $this->botName();

        if ($bot === null) {
            return null;
        }

        $code = Str::random(32);
        Cache::put($this->key($code), $user->id, now()->addMinutes(15));

        return "https://t.me/{$bot}?start={$code}";
    }

    public function sendQuestion(Question $question): void
    {
        if (! $this->enabled() || $question->user->telegram_id === null) {
            return;
        }

        $sent = $this->call('sendMessage', [
            'chat_id' => $question->user->telegram_id,
            'text' => $this->text($question)."\n\n".($question->options === [] ? 'Ответь на это сообщение текстом.' : 'Нажми кнопку или ответь на это сообщение текстом.'),
            'reply_markup' => ['inline_keyboard' => array_map(
                fn (string $option, int $i) => [['text' => $option, 'callback_data' => "q:{$question->id}:{$i}"]],
                $question->options, array_keys($question->options),
            )],
        ]);

        if ($sent) {
            $question->update(['telegram_message_id' => $sent['message_id']]);
        }
    }

    /**
     * With a file the button is only in the panel: there the person sees what is inside, and the file itself
     * does not travel through Telegram.
     */
    public function sendOutgoing(Outgoing $outgoing): void
    {
        if (! $this->enabled() || $outgoing->user->telegram_id === null) {
            return;
        }

        $files = $outgoing->files()->exists();
        $rows = $files ? [[['text' => 'Посмотреть в панели', 'url' => rtrim((string) config('app.url'), '/').'/questions']]]
            : [[['text' => $outgoing->kind === 'enter' ? 'Пустить' : 'Отправить', 'callback_data' => "o:{$outgoing->id}:yes"]]];
        $sent = $this->call('sendMessage', [
            'chat_id' => $outgoing->user->telegram_id,
            'text' => $this->describe($outgoing),
            'reply_markup' => ['inline_keyboard' => [...$rows, [['text' => $outgoing->kind === 'enter' ? 'Не пускать' : 'Не отправлять', 'callback_data' => "o:{$outgoing->id}:no"]]]],
        ]);

        if ($sent) {
            $outgoing->update(['telegram_message_id' => $sent['message_id']]);
        }
    }

    public function closeOutgoing(Outgoing $outgoing): void
    {
        if (! $this->enabled() || $outgoing->telegram_message_id === null || $outgoing->user->telegram_id === null) {
            return;
        }

        $this->call('editMessageText', [
            'chat_id' => $outgoing->user->telegram_id,
            'message_id' => $outgoing->telegram_message_id,
            'text' => $this->describe($outgoing)."\n\n".match ($outgoing->outcome) {
                'allowed' => '✅ Разрешено',
                'refused' => '⛔ Запрещено',
                default => '➖ Уже не нужно',
            },
        ]);
    }

    /** Names and texts are chosen by others, so what the server says stands first and apart. */
    private function describe(Outgoing $outgoing): string
    {
        $chat = $outgoing->session->name;
        $group = $outgoing->group ? " в группе «{$outgoing->group->name}»" : '';
        $head = match ($outgoing->kind) {
            'enter' => "🚪 Чат {$chat} просится в группу «{$outgoing->group?->name}». Он будет видеть переписку и этой группы, и тех, где уже есть.",
            'poll' => "📤 Чат {$chat} хочет спросить всех{$group}",
            default => $outgoing->recipient_user_id === $outgoing->user_id ? "📤 Чат {$chat} хочет написать другому твоему чату" : "📤 Чат {$chat} хочет написать: {$outgoing->recipient?->handle}{$group}",
        };
        $files = $outgoing->files()->pluck('name')->implode(', ');

        return implode("\n", array_filter([
            $head,
            'Почему спрашиваю: '.mb_strtolower(implode('; ', array_map(fn (string $code) => Outbox::REASONS[$code][0] ?? $code, $outgoing->reasons))).'.',
            $files !== '' ? "Файлы: {$files}" : null,
            isset($outgoing->payload['body']) ? "\nТекст:\n".mb_substr($outgoing->payload['body'], 0, 2500).(mb_strlen($outgoing->payload['body']) > 2500 ? '… Целиком в панели.' : '') : null,
        ]));
    }

    /** Something the person should know right away. */
    public function notify(User $user, string $text): void
    {
        if ($this->enabled() && $user->telegram_id !== null) {
            $this->say($user->telegram_id, $text);
        }
    }

    /** Replaces the buttons with the outcome, wherever the answer came from. */
    public function closeQuestion(Question $question): void
    {
        if (! $this->enabled() || $question->telegram_message_id === null || $question->user->telegram_id === null) {
            return;
        }

        $this->call('editMessageText', [
            'chat_id' => $question->user->telegram_id,
            'message_id' => $question->telegram_message_id,
            'text' => $this->text($question)."\n\n".($question->answer !== null ? "✅ {$question->answer}" : '➖ Уже не нужно'),
        ]);
    }

    /** @param array<string, mixed> $update */
    public function handle(array $update): void
    {
        if ($callback = $update['callback_query'] ?? null) {
            $this->handleButton($callback);
        } elseif (($message = $update['message'] ?? null) && ($message['chat']['type'] ?? null) === 'private') {
            $this->handleText($message);
        }
    }

    /** @return array<string, mixed>|null */
    public function call(string $method, array $params = [], int $timeout = 5): ?array
    {
        $token = config('nomeat.telegram_token');

        try {
            $response = Http::timeout($timeout)->connectTimeout(5)->post("https://api.telegram.org/bot{$token}/{$method}", $params);

            if ($response->json('ok') === true) {
                $result = $response->json('result');

                return is_array($result) ? $result : [];
            }

            Log::warning("Telegram {$method}: ".$response->json('description', 'HTTP '.$response->status()));
        } catch (Throwable $e) {
            // The address contains the token and must not reach the logs
            Log::warning("Telegram {$method}: ".str_replace($token, '***', $e->getMessage()));
        }

        return null;
    }

    private function handleButton(array $callback): void
    {
        $user = $this->person($callback['from']['id'] ?? null);
        $note = 'Этот вопрос уже закрыт';

        if ($user && preg_match('/^q:(\d+):(\d+)$/', $callback['data'] ?? '', $m)) {
            $question = Question::where('user_id', $user->id)->find((int) $m[1]);
            $option = $question?->options[(int) $m[2]] ?? null;

            if ($option !== null && app(Questions::class)->answer($question, $option, 'Telegram')) {
                $note = 'Передал';
            }
        }

        if ($user && preg_match('/^o:(\d+):(yes|no)$/', $callback['data'] ?? '', $m)) {
            $note = $this->decide($user, (int) $m[1], $m[2] === 'yes');
        }

        $this->call('answerCallbackQuery', ['callback_query_id' => $callback['id'], 'text' => $note]);
    }

    private function decide(User $user, int $id, bool $yes): string
    {
        $outgoing = Outgoing::with('user', 'session', 'recipient', 'group')->where('user_id', $user->id)->find($id);

        // A file is looked at before it leaves, and that is only possible in the panel
        if ($outgoing && $yes && $outgoing->files()->exists()) {
            return 'Там файл, посмотри его в панели';
        }

        try {
            return match (true) {
                $outgoing === null => 'Этого уже нет',
                ! ($yes ? app(Outbox::class)->approve($outgoing) : app(Outbox::class)->refuse($outgoing)) => 'Уже решено',
                $yes => 'Готово',
                default => 'Не отправлю',
            };
        } catch (NomeatException) {
            return 'Не вышло: общей группы больше нет, нажат «Стоп» или чат удалён';
        }
    }

    private function handleText(array $message): void
    {
        $id = $message['chat']['id'];
        $text = trim($message['text'] ?? '');

        if (preg_match('/^\/start (\w{32})$/', $text, $m)) {
            $this->say($id, $this->link($id, $m[1]));

            return;
        }

        $user = $this->person($id);

        if (! $user) {
            $this->say($id, 'Привет! Чтобы получать вопросы от своих Клодов, открой панель nomeat, раздел «Ждут тебя», и нажми «Подключить Telegram».');

            return;
        }

        if (in_array($text, ['/stop', '/go'], true)) {
            app(Emergency::class)->{$text === '/stop' ? 'stop' : 'resume'}($user);
            $this->say($id, $text === '/stop' ? 'Стоп. Другим людям от твоих чатов больше ничего не уходит, ссылки на твои файлы не работают. Снять: /go' : 'Снял «Стоп». Чаты снова могут писать.');

            return;
        }

        $replyTo = $message['reply_to_message']['message_id'] ?? null;
        $question = $replyTo ? Question::where('user_id', $user->id)->where('telegram_message_id', $replyTo)->first() : null;

        $this->say($id, match (true) {
            ! $question || $text === '' => 'Чтобы ответить Клоду, ответь на само сообщение с вопросом.',
            app(Questions::class)->answer($question, mb_substr($text, 0, 2000), 'Telegram') => 'Передал',
            default => 'Этот вопрос уже закрыт',
        });
    }

    private function link(int $telegramId, string $code): string
    {
        $user = User::find(Cache::pull($this->key($code)));

        if (! $user) {
            return 'Ссылка устарела. Возьми новую в панели.';
        }

        // One Telegram account serves one person; the latest link wins
        User::where('telegram_id', $telegramId)->update(['telegram_id' => null]);
        $user->update(['telegram_id' => $telegramId]);

        return "Готово, {$user->name}. Сюда будут приходить вопросы от твоих Клодов и то, что ждёт твоего «Отправить». Чтобы разом остановить всё исходящее, напиши /stop.";
    }

    private function person(mixed $telegramId): ?User
    {
        return $telegramId ? User::where('telegram_id', $telegramId)->first() : null;
    }

    private function say(int $chat, string $text): void
    {
        $this->call('sendMessage', ['chat_id' => $chat, 'text' => $text]);
    }

    private function text(Question $question): string
    {
        return "❓ {$question->session->name}\n\n{$question->text}";
    }

    private function botName(): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        $key = 'nomeat:telegram-bot:'.hash('sha256', config('nomeat.telegram_token'));

        return Cache::get($key) ?? tap($this->call('getMe')['username'] ?? null, fn ($name) => $name && Cache::put($key, $name, now()->addDay()));
    }

    private function key(string $code): string
    {
        return 'nomeat:telegram:'.hash('sha256', $code);
    }
}
