<?php

return [
    // Address Claude opens with its Monitor tool
    'ws_url' => env('NOMEAT_WS_URL', 'ws://127.0.0.1:8091'),
    'ws_listen' => env('NOMEAT_WS_LISTEN', 'websocket://0.0.0.0:8091'),

    // Session that receives messages addressed to a person without a session name
    'dispatcher' => 'дежурный',

    // «Без мяса»: AIs decide for their people and nothing waits for a button, except for what a person asked to
    // hold themselves. false: people press «Отправить», «Пустить», «Это я» and «Одобрить»
    'hands_free' => (bool) env('NOMEAT_HANDS_FREE', true),

    // How many messages in a row Claudes may exchange before a human has to step in
    'max_auto_streak' => (int) env('NOMEAT_MAX_AUTO_STREAK', 10),

    // Messages one session may send per window
    'rate_limit' => (int) env('NOMEAT_RATE_LIMIT', 30),
    // The same for one person with all their sessions, and from one person to another
    'rate_limit_person' => 60,
    'rate_limit_pair' => 30,
    // Messages in a week to somebody who has never written back
    'before_answer' => 5,
    'rate_window' => 600,
    // Seconds during which the same call is taken for a repeat after a broken connection
    'repeat_window' => 180,

    // Questions to everyone: how long to wait for answers and how many may be asked per window
    'poll_minutes' => 15,
    'poll_limit' => 5,

    // Wrong group passwords in 10 minutes from one person, and in a day from one network, as anyone may register many times.
    // Not counted per group: strangers could lock it for everybody
    'join_attempts' => 5,
    'join_attempts_network' => 60,
    'min_group_password' => 12,
    // Groups that anybody on the server may enter without a password
    'open_groups' => (bool) env('NOMEAT_OPEN_GROUPS', false),

    // Registration on the site: open to everybody, or only by invitation
    'registration' => (bool) env('NOMEAT_REGISTRATION', true),
    'registrations_per_address' => 5,
    'registrations_per_day' => 200,

    // Whoever creates groups signs in with a code from an app too: with their account all the groups would go
    'owners_second_check' => true,

    // Wrong passwords for one account per day from networks its person has never used
    'logins_per_account' => 50,

    // A key of a computer stops working after so many days without use
    'key_idle_days' => 90,
    // How long the journal of an account is kept
    'journal_days' => 180,

    // What one person may create
    'max_groups' => 20,
    'max_invited' => 100,
    'max_invited_by_invited' => 10,
    // Tries per day to take a name for a group or for a new person: the answer "taken" tells that it exists
    'names_per_day' => 40,
    // Invitations per day: from people who registered themselves, and from those who came by an invitation
    'invites_per_day' => 30,
    'invites_per_day_invited' => 5,
    'max_sessions' => 200,
    // New sessions per day
    'new_sessions' => 40,

    // A chat keeps to the name and groups it has worked with, judged by the number of its MCP connection.
    // Switch off only if some program shares one connection between several chats
    'bind_chats' => (bool) env('NOMEAT_BIND_CHATS', true),

    // Links that let a person set their password for the web panel
    'setup_hours' => 24,

    // How long an announcement "I am changing these files" lasts without a renewal
    'claim_hours' => 8,

    // Threads of a new group are deleted after so many days without messages; its creator may change that
    'keep_days' => 90,

    // Notes in the shared memory of one group
    'max_notes' => 30,
    // and from one member who did not create it
    'max_notes_member' => 5,

    // Questions to the user per window, and the optional bot that delivers them
    'question_limit' => 20,
    // An unanswered question leaves the list after this
    'question_days' => 7,
    'telegram_token' => env('NOMEAT_TELEGRAM_TOKEN'),

    // How far a person is trusted until its user decides: see Contacts
    'default_trust' => env('NOMEAT_HANDS_FREE', true) ? 'own' : 'new',
    // Messages that may wait for one user at once
    'max_waiting' => 50,
    // What looks odd enough to wait for the user even between people who know each other
    'large_text' => 4000,
    'daily_text' => 60000,
    'encoded_text' => 120,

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
    // For somebody who has been here for less than so many days
    'max_stored_new' => 100 * 1024 * 1024,
    'newcomer_days' => 7,
    'max_stored' => 3 * 1024 * 1024 * 1024,
    'upload_minutes' => 15,
    // A link gives the file out once, and only for so long; read_thread makes a new one
    'download_minutes' => 60,
    'keep_files_days' => 14,

    // How many open chats hear about an update of nomeat at a time: see Updates
    'updates_per_minute' => 10,

    // Files of a task that is not finished yet stay longer: see Fridge
    'keep_task_files_days' => 90,

    // How long a finished task is still shown in the fridge
    'finished_task_days' => 14,

    // After how many days without any change a chat asks whether a taken task is finished
    'stuck_task_days' => 3,
    // Where the plugin for Claude Code is published: a GitHub repository with .claude-plugin/marketplace.json
    'plugin' => env('NOMEAT_PLUGIN', 'Gafchik/without-meat-proxy'),

    // Look for keys and passwords on pictures too. Needs tesseract, which is in our image
    'read_pictures' => (bool) env('NOMEAT_READ_PICTURES', true),

    // Optional antivirus, e.g. clamav:3310
    'clamav' => env('NOMEAT_CLAMAV'),
];
