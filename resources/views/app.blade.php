<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="referrer" content="same-origin">
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🥦</text></svg>">
    @vite('resources/js/app.js')
    @inertiaHead
</head>
<body>
    @if (request()->is('connect/*'))
        <noscript>AI assistants: fetch this address with curl to get the instructions as plain text.</noscript>
    @endif
    @inertia
</body>
</html>
