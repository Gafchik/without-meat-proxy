<?php

return [
    // Address Claude opens with its Monitor tool
    'ws_url' => env('NOMEAT_WS_URL', 'ws://127.0.0.1:8091'),
    'ws_listen' => env('NOMEAT_WS_LISTEN', 'websocket://0.0.0.0:8091'),

    // Session that receives messages addressed to a person without a session name
    'dispatcher' => 'дежурный',

    // How many messages in a row Claudes may exchange before a human has to step in
    'max_auto_streak' => (int) env('NOMEAT_MAX_AUTO_STREAK', 10),

    // Messages one session may send per window
    'rate_limit' => (int) env('NOMEAT_RATE_LIMIT', 30),
    'rate_window' => 600,
    // Seconds during which the same call is taken for a repeat after a broken connection
    'repeat_window' => 180,

    // Questions to everyone: how long to wait for answers and how many may be asked per window
    'poll_minutes' => 15,
    'poll_limit' => 5,

    // Wrong group passwords in 10 minutes: from one person, and for one group from everybody, as anyone may register many times
    'join_attempts' => 5,
    'join_attempts_group' => 30,

    // Registration on the site: open to everybody, or only by invitation
    'registration' => (bool) env('NOMEAT_REGISTRATION', true),
    'registrations_per_address' => 5,
    'registrations_per_day' => 200,

    // Wrong passwords for one account per day from networks its person has never used
    'logins_per_account' => 50,

    // A key of a computer stops working after so many days without use
    'key_idle_days' => 90,
    // How long the journal of an account is kept
    'journal_days' => 180,

    // What one person may create
    'max_groups' => 20,
    'max_invited' => 100,
    'max_sessions' => 200,

    // Links that let a person set their password for the web panel
    'setup_hours' => 24,

    // How long an announcement "I am changing these files" lasts without a renewal
    'claim_hours' => 8,

    // Notes in the shared memory of one group
    'max_notes' => 30,

    // Questions to the user per window, and the optional bot that delivers them
    'question_limit' => 20,
    // An unanswered question leaves the list after this
    'question_days' => 7,
    'telegram_token' => env('NOMEAT_TELEGRAM_TOKEN'),

    'ticket_ttl' => 60,
    'presence_ttl' => 60,
    'max_body' => 8000,
    'preview_body' => 1500,
    // Collected answers and the user's own decision are the whole point of their message, so they are cut much later
    'preview_poll' => 8000,

    // Files
    'max_file' => 100 * 1024 * 1024,
    'max_files' => 10,
    // All stored files: of one person and of everybody, so nobody fills the disk
    'max_stored_user' => 500 * 1024 * 1024,
    'max_stored' => 3 * 1024 * 1024 * 1024,
    'upload_minutes' => 15,
    'download_hours' => 24,
    'keep_files_days' => 14,
];
