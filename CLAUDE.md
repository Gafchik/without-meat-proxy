# without-meat-proxy

Laravel 13 + laravel/mcp + Workerman. Обзор и запуск в README.md.

- Все правила переписки живут в `app/Nomeat/Mailbox.php`, инструменты MCP остаются тонкими.
- Ошибки для Клода: `NomeatException` с текстом, из которого ясно, что делать дальше.
- Любой текстовый кадр в сокете будит сессию и стоит ей хода. Служебное только ping/close.
- Постоянный токен не должен попадать в URL сокета, для этого есть `Tickets`.
- Инструкции сервера в `NomeatServer` держи короткими, подробности отдаёт `connect`.
- После правок: `vendor/bin/pint`, `php artisan test`, `docker compose restart socket`, `node tests/e2e/run.mjs`.
