<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Nomeat\PanelAccess;
use Illuminate\Console\Command;

class AddAdmin extends Command
{
    protected $signature = 'nomeat:admin {handle : Имя человека, например женя} {name? : Как показывать}';

    protected $description = 'Даёт человеку доступ в веб-панель и печатает одноразовую ссылку, по которой он задаёт пароль';

    public function handle(PanelAccess $access): int
    {
        $handle = mb_strtolower(trim($this->argument('handle')));

        if (preg_match(User::HANDLE, $handle) !== 1) {
            $this->components->error('В имени можно буквы, цифры, точку, дефис и подчёркивание, без пробелов.');

            return self::FAILURE;
        }

        $user = User::firstOrCreate(['handle' => $handle], ['name' => $this->argument('name') ?? $handle]);
        $this->line($access->grant($user));

        return self::SUCCESS;
    }
}
