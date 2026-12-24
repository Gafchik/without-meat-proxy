<?php

namespace App\Nomeat;

use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Support\Collection;

/** What happened to an account, for its person only: who came in, which keys were made, what left. No texts of messages. */
class Journal
{
    /** Kinds and how they are called in the panel and in Telegram. */
    public const KINDS = [
        'login' => 'Вход в панель',
        'login_new_place' => 'Вход в панель с нового места',
        'password_changed' => 'Пароль сменили',
        'recovery_code_used' => 'Использован запасной код',
        'recovery_codes_made' => 'Созданы новые запасные коды',
        'second_factor_on' => 'Включена вторая проверка при входе',
        'second_factor_off' => 'Вторая проверка при входе выключена',
        'signed_out_everywhere' => 'Выход на всех устройствах',
        'key_created' => 'Подключён новый компьютер или программа',
        'key_new_place' => 'Ключом пользуются из нового места. Там он не работает, пока не нажмёшь «Это я»',
        'key_opened' => 'Ты открыл ключу все группы',
        'key_place_allowed' => 'Ты разрешил ключу работать в новом месте',
        'key_moved' => 'Ключом пользуются из нового места',
        'key_revoked' => 'Ключ отозван',
        'link_created' => 'Создана ссылка для подключения',
        'invite_created' => 'Создано приглашение в группу',
        'file_sent' => 'Отправлен файл',
        'message_approved' => 'Ты разрешил отправку',
        'message_released' => 'Чат перепроверил сообщение и отправил сам',
        'message_refused' => 'Ты запретил отправку',
        'message_recalled' => 'Сообщение отозвано',
        'group_opened' => 'Ты пустил чат в группу',
        'group_entered' => 'Чат зашёл ещё в одну группу',
        'trust_changed' => 'Изменено доверие',
        'let_in' => 'Ты разрешил человеку писать твоим чатам',
        'blocked' => 'Человек заблокирован',
        'unblocked' => 'Человек разблокирован',
        'stopped' => 'Нажат «Стоп»',
        'resumed' => '«Стоп» снят',
        'removed_from_group' => 'Тебя убрали из группы',
        'person_removed' => 'Ты убрал человека из группы',
    ];

    /** Worth a message in Telegram: this is how a stranger in the account gets noticed. */
    private const LOUD = ['login_new_place', 'password_changed', 'recovery_code_used', 'second_factor_off', 'key_created', 'stopped'];

    public function __construct(private Telegram $telegram, private Authors $authors) {}

    /** @param array<string, string|int> $detail */
    public function add(User $user, string $kind, array $detail = []): void
    {
        // The console has neither an address nor a program
        $place = app()->runningInConsole() && ! app()->runningUnitTests() ? ['program' => 'сервер'] : [
            'ip' => request()->ip(),
            'program' => $this->authors->program(request()->userAgent()) ?? 'браузер или другая программа',
        ];
        $event = SecurityEvent::create(['user_id' => $user->id, 'kind' => $kind, 'detail' => [...$detail, ...array_filter($place)]]);

        if (in_array($kind, self::LOUD, true)) {
            $this->telegram->notify($user, '🔔 '.$this->line($event)."\n\nЕсли это не ты, открой в панели «Безопасность» и отзови ключи.");
        }
    }

    /** @return Collection<int, SecurityEvent> */
    public function of(User $user, int $limit = 100): Collection
    {
        return SecurityEvent::where('user_id', $user->id)->latest('id')->limit($limit)->get();
    }

    public function line(SecurityEvent $event): string
    {
        // Postgres keeps the fields in an order of its own
        $detail = $event->detail ?? [];
        $detail = [...array_diff_key($detail, ['program' => 0, 'ip' => 0]), ...array_intersect_key($detail, ['program' => 0]), ...array_intersect_key($detail, ['ip' => 0])];

        if (isset($detail['level'])) {
            $detail['level'] = Contacts::NAMES[$detail['level']] ?? $detail['level'];
        }

        return (self::KINDS[$event->kind] ?? $event->kind).($detail ? ': '.implode(', ', $detail) : '');
    }

    public function purge(): int
    {
        return SecurityEvent::where('created_at', '<', now()->subDays(config('nomeat.journal_days')))->delete();
    }
}
