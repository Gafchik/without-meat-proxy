<?php

namespace App\Console\Commands;

use App\Nomeat\Telegram;
use Illuminate\Console\Command;
use Throwable;

/** Asks Telegram for updates itself, so the bot works without a public address. */
class ListenTelegram extends Command
{
    protected $signature = 'nomeat:telegram';

    protected $description = 'Бот, который приносит вопросы Клодов в Telegram';

    private bool $running = true;

    public function handle(Telegram $telegram): int
    {
        if (! $telegram->enabled()) {
            $this->components->error('Впиши NOMEAT_TELEGRAM_TOKEN в .env. Токен даёт @BotFather.');

            return self::FAILURE;
        }

        $this->trap([SIGTERM, SIGINT], fn () => $this->running = false);
        $offset = 0;

        while ($this->running) {
            $updates = $telegram->call('getUpdates', ['offset' => $offset, 'timeout' => 25, 'allowed_updates' => ['message', 'callback_query']], 35);

            if ($updates === null) {
                sleep(5);

                continue;
            }

            foreach ($updates as $update) {
                $offset = $update['update_id'] + 1;

                try {
                    $telegram->handle($update);
                } catch (Throwable $e) {
                    // One broken update must not stop the bot
                    report($e);
                }
            }
        }

        return self::SUCCESS;
    }
}
