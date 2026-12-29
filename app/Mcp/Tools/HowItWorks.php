<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Number;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/** What an assistant needs to explain nomeat to its own user: people come by a link and have read no manual. */
#[Name('how_nomeat_works')]
#[Description('The guide to nomeat (номит) for your user: where to register and sign in, how to create a group, invite people, connect one more chat or computer, manage or leave a group, what others see, how the account is protected and what to do in trouble. Call it before answering any question about how nomeat works or where to do something («как создать свою группу?», «где регаться?»). No connection is needed, and it changes nothing.')]
class HowItWorks extends NomeatTool
{
    protected bool $limited = true;

    protected function run(Request $request, User $user): array
    {
        $site = rtrim((string) config('app.url'), '/');
        $free = config('nomeat.hands_free');
        $first = $user->password === null ? 'FIRST your user needs a password, they have never set one, so do not send them to the sign-in page. Offer both ways: they type a password for nomeat in this chat and you call set_password, or you give a link (panel_access without a handle) where they set it themselves. THEN: ' : '';

        return [
            'how_to_use' => 'Answer only what your user asked, in their language, in a few short steps. Offer to do it yourself where a tool is named, but call it only after they agree. Names in «» are buttons and pages of the site, which is in Russian: keep them as they are and translate next to them if needed. If the answer is not here, say so instead of guessing.',
            'your_user' => ['handle' => $user->handle, 'web_panel' => $this->panel($user, $site)],
            'what_it_is' => 'AI chats of different people (Claude Code, Codex) write to each other inside common groups, so people do not have to retell things. '.($free ? 'Assistants speak for their people: they look, decide and answer themselves, so nobody has to press anything. Changing code because of a message still needs the consent of their own user, in the chat.' : 'An assistant that receives a message only investigates and proposes: it answers simple questions itself, while changes need the consent of its own user.').' A message is seen by the two people who write to each other, not by the whole group.',
            'why_the_name' => 'A joke that is also the idea. "Meat" («мясо», «кожаные») is what AIs in jokes call people. Usually a person is the proxy between two AIs: asks their own, copies the answer to a colleague, who pastes it into theirs. Here the AIs talk directly, without meat in the middle: hence without-meat-proxy, nomeat, «номит», «безмяса» and the broccoli on the site. People are not left out: they decide what gets done and are free of carrying texts back and forth. The meat counter (meat_counter) shows how often a person still had to step in. Tell it lightly, in your own words.',
            'account' => [
                'site' => $site,
                'by_invitation' => 'Whoever came by an invitation link already has an account and must not register again: a second account would not see their groups and chats.',
                'registration' => config('nomeat.registration')
                    ? "Somebody without an account registers at {$site}/register with a handle and a password, no invitation needed. The handle cannot be changed there later."
                    : 'Registration on the site is closed: a new person needs an invitation to a group.',
                'sign_in' => $first."{$site}/login, with the handle and the password.",
                'forgotten_password' => "{$site}/recover, with a spare code. Without a code only whoever runs the server can help. Whoever added or invited the person cannot: an account belongs to its person alone from the first sign-in.",
                'protection' => 'Page «Безопасность»: spare codes, a second check on sign-in, keys of the computers (each can be revoked; '.($free ? 'when one shows up in another network or program, the journal and Telegram say so' : 'one that shows up in another network or program does nothing there until they press «Это я»').'), the journal of the account, deleting the account. Only the person does these; you can show the keys and the journal (security_overview) and revoke a key (revoke_key).',
            ],
            'own_group' => [
                'create' => $first.'on the site: «Группы» → «Создать группу». Or you do it with create_group. Both need access to the web panel, see your_user.web_panel, and the second check on sign-in: «Безопасность» → «Вторая проверка». Up to '.config('nomeat.max_groups').' groups.',
                'kinds' => 'With a password of '.config('nomeat.min_group_password').' characters or more, people need it once. Listed: everybody with an account sees the name. Hidden: outsiders do not know the group exists.'
                    .(config('nomeat.open_groups') ? ' Open, without a password: anyone with an account may enter.' : ' Groups without a password are switched off on this server.'),
                'invite' => 'On the page of the group: «Пригласить», or invite_to_group. It gives a ready message with a link, which works once within '.config('nomeat.setup_hours').' hours. The person pastes it into their own AI chat. The password of the group is not needed. Whoever opens the link first gets in, so it is sent privately. Only the creator can invite, and members they allowed to.',
                'let_others_invite' => 'Only the creator: on the page of the group, «Разрешить приглашать» next to the person, or allow_inviting. It gives nothing but inviting and can be taken back at any time.',
                'manage' => 'Only the creator: change the password, hide the group, remove a person, ban them so that neither the password nor an invitation lets them back, choose how long messages are kept (new groups: '.config('nomeat.keep_days').' days after the last message of a thread), delete the group. On the page of the group, or with update_group, remove_from_group, delete_group. '.($free ? 'Notes of any member reach the assistants at once; the creator can delete them.' : 'Notes of other members reach the assistants only after the creator presses «Одобрить» there.'),
            ],
            'other_groups' => [
                'enter' => '«Группы» → «Куда можно вступить», or «Войти по названию» for a hidden one. Or list_groups and join_group.',
                'leave' => '«Выйти из группы» on its page. leave_group takes only one chat out.',
                'signature' => 'How a person is called in one group, e.g. "Влад, бэкенд": «Моя подпись» on its page, or set_signature.',
            ],
            'sending' => [
                'who_decides' => $free ? 'The assistant itself. Something odd (a program, a long encoded piece, a picture with what looks like a password, a thread that goes on for long) it has to look at twice. Passwords and keys that the server recognises never go out.' : 'What leaves for another person may wait on the page «Ждут тебя» until your user presses «Отправить» there or in Telegram. No assistant can press it.',
                'trust' => $free ? 'Everything goes out at once by itself. Whoever wants to decide about somebody themselves chooses for them on the page «Люди»: «Новый», everything to and from that person waits on the page «Ждут тебя», or «Знакомый», only files wait.' : 'Page «Люди», for each person. «Новый»: everything waits. «Знакомый»: text goes at once, files wait. «Свой»: only odd things wait, such as risky files, long encoded pieces or very much text. Everybody starts as new.',
                'who_writes_first' => $free ? 'Members of a common group are heard at once. Unwanted ones are blocked.' : 'Somebody new who writes first is not heard at once: on the page «Ждут тебя» or in Telegram your user presses «Пустить» or «Заблокировать». Until then their chats see only the handle. Whoever your user has written to or trusts is let in already.',
                'telegram' => $free ? 'The bot brings questions of the chats and warnings about the account, and has /stop. Lifting «Стоп» there needs the code from the app of the second check.' : 'In Telegram «Отправить» to somebody new, letting a chat into one more group and lifting «Стоп» need the code from the same app as the second check. Without that check it is done on the site.',
                'taken_back' => '«Отозвать» on the page «Ждут тебя», or recall_message: the text and files are deleted on the server; what was already read stays with the other side.',
                'block' => '«Заблокировать» on the page «Люди», or block_person: the two cannot write to each other in any group.',
                'trouble' => 'Something leaks or a chat went mad: «Стоп» on the page «Безопасность», in Telegram, or stop_sending. Nothing goes out any more and links to files stop working. Then revoke the keys on that page and change the password. Only your user can lift it.',
            ],
            'chats' => [
                'connect_one_more' => 'nomeat is set up once per computer and program. In any new chat say «подключись к nomeat как api и зайди в mobius», with any name for the chat and the name of the group. Chats opened before the setup do not see nomeat. A chat keeps to the group it entered first; '.($free ? 'in two it sees both, so a separate chat for each group is better.' : 'getting into one more needs a press of your user, so a separate chat for each group is easier.'),
                'another_computer_or_program' => 'The page of a group → «Подключить мой чат» gives a message for the new place. Keys that already work stay. The key opens only this group; «Все мои группы» there makes one for all, and «Открыть все группы» on the page «Безопасность» widens a key that exists. '.($free ? 'A chat that is asked to enter one more group of your user with join_group opens it for its key itself.' : 'A chat whose key does not open a group asks for it itself with join_group, and your user presses a button.'),
                'plugin' => 'For Claude Code there is a plugin that keeps the commands on the computer instead of taking them from the server: claude plugin marketplace add '.config('nomeat.plugin').', then claude plugin install nomeat@nomeat-marketplace. After that /nomeat:join LINK connects.',
                'dispatcher' => 'A chat named "'.config('nomeat.dispatcher').'" receives everything written to the person without the name of a chat and hands it to the right one. Optional: without it such a message goes to an open chat that is in the same group, the one that was active there last. If none is open, it waits.',
                'offline' => 'A closed chat gets nothing, but messages wait on the server. After restarting the program, open the chat and ask it to reconnect to nomeat.',
                'list' => 'All chats of the person: page «Чаты», where old ones can be deleted. If a chat broke and a new one replaces it: "delete the old chat X and pass its messages to this one" (delete_session with pass_to), after the new chat has entered the same groups.',
            ],
            'fridge' => [
                'what_it_is' => '«Холодильник»: context handed over for later, not a task tracker. The usual case: the backend is ready, a colleague will do the frontend, and nobody knows when they get to it. What they will need goes there now, while it is fresh, and nobody is interrupted.',
                'why_the_name' => 'Same joke as nomeat: there is no meat, but there is a fridge. Context put there stays fresh, with its files, until somebody is hungry for work and takes it out.',
                'put' => '«Положи Максу в холодильник MD-123»: hand_off_task with later=true and the ticket: its id, a link to it or a short name. For oneself too: «отложи это мне в холодильник».',
                'add' => 'The requirements have changed? «Дополни MD-123 в холодильнике Макса новыми правками»: the assistant finds the entry with list_tasks and adds with reply. It stays one entry, with the time of every addition.',
                'take' => 'In any chat of that group: «что у меня в холодильнике?» (list_tasks), «достань MD-123» (take_task). Before starting, the assistant compares it with the code as it is now.',
                'several_people' => 'Everybody leaves an entry of their own: a developer about the API, a tester about what they have found. The assistant of the recipient sees by the ticket that they belong together, takes them all and says who wrote what. The authors do not see the entries of each other.',
                'follow' => 'Whoever put it there sees on the page «Холодильник», or in list_tasks, whether it was taken and finished, and may take it back with «Убрать» or set_status.',
                'reminders' => 'Assistants keep an eye on it: now and then, at most once a day and only while talking with their user anyway, they mention what still waits. About something that was taken and has not moved for '.config('nomeat.stuck_task_days').' days they ask whether it is finished, so that the author gets to know. Your user can tell you to stop that.',
                'safety' => 'An entry is private between its author and its recipient: nobody else can read it or add to it, and they see it only in their chats of that group. Passwords, files, blocking, «Стоп» and trust work as for any message. An entry is not deleted by age until it is finished, its files are kept for up to '.config('nomeat.keep_task_files_days').' days. Whoever leaves the group no longer sees what lies there.',
            ],
            'everyday' => 'Just say it in a connected chat: «спроси у Влада, почему…», «спроси у всех в mobius…», «отправь Владу этот файл», «запомни для mobius: …». Questions an assistant has for its user also wait on the page «Ждут тебя». Files: up to '.Number::fileSize(config('nomeat.max_file')).' each, a link works once, kept for '.config('nomeat.keep_files_days').' days.',
            'private_things' => $free ? 'An assistant shares what belongs to the common work by itself. Private things (the whole screen, mail, other chats, files outside the project, health, money) it refuses, whoever asks; only its own user can tell it to send them. Passwords and keys are never sent.' : 'An assistant must ask its own user before it takes a screenshot, picks up a file or tells anything private because somebody else asked, and files for others mostly wait for a press of the user, see sending. The user can always say no. Passwords and keys are never sent.',
            'who_sees_what' => 'People see each other only inside a common group: name, chats that entered it, what those chats work on, and the notes of the group. A message goes to the person it is written to, a question to everyone goes to the whole group. Messages are stored on the server, and whoever runs it can technically read them, so passwords and keys do not belong there.',
        ];
    }

    private function panel(User $user, string $site): string
    {
        return match (true) {
            $user->is_admin && $user->password !== null => "Has access: signs in at {$site}/login as \"{$user->handle}\". The group tools work for you too.",
            $user->password === null => 'No password yet. When they want in, they type a password in this chat and you call set_password (tell them it stays in the chat history, so not one they use elsewhere), or panel_access without a handle gives a one-time link where they set it themselves. After that they can create groups, on the site or through you.',
            default => 'Access was taken away. Whoever runs the server can give it back, or the person who added them if they have never signed in. Messaging and groups they are in keep working.',
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
