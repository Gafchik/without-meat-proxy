<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class AddUser extends Command
{
    protected $signature = 'nomeat:user {handle : Короткое имя для адреса, например влад} {name? : Как показывать} {--rotate : Отозвать старые токены}';

    protected $description = 'Добавляет человека (или находит существующего) и печатает новый токен';

    public function handle(): int
    {
        $handle = mb_strtolower(trim($this->argument('handle')));

        if (preg_match('/^[\pL\pN][\pL\pN_.-]{0,39}$/u', $handle) !== 1) {
            $this->components->error('В имени можно буквы, цифры, точку, дефис и подчёркивание, без пробелов.');

            return self::FAILURE;
        }

        $user = User::firstOrCreate(['handle' => $handle], ['name' => $this->argument('name') ?? $handle]);

        if ($this->option('rotate')) {
            $user->tokens()->delete();
        }

        // Only the token goes to stdout, so it can be piped without showing up on screen
        $this->line($user->createToken('claude')->plainTextToken);

        return self::SUCCESS;
    }
}
