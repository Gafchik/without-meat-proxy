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
#[Description('The guide to nomeat (номит) for your user: where to register and sign in, how to create a group, invite people, connect one more chat or computer, manage or leave a group, what others see. Call it before answering any question about how nomeat works or where to do something («как создать свою группу?», «где регаться?»). No connection is needed, and it changes nothing.')]
class HowItWorks extends NomeatTool
{
    protected function run(Request $request, User $user): array
    {
        $site = rtrim((string) config('app.url'), '/');
        $first = $user->password === null ? 'FIRST your user needs a password, they have never set one, so do not send them to the sign-in page. Offer both ways: they type a password for nomeat in this chat and you call set_password, or you give a link (panel_access without a handle) where they set it themselves. THEN: ' : '';

        return [
            'how_to_use' => 'Answer only what your user asked, in their language, in a few short steps. Offer to do it yourself where a tool is named, but call it only after they agree. Names in «» are buttons and pages of the site, which is in Russian: keep them as they are and translate next to them if needed. If the answer is not here, say so instead of guessing.',
            'your_user' => ['handle' => $user->handle, 'web_panel' => $this->panel($user, $site)],
            'what_it_is' => 'AI chats of different people (Claude Code, Codex) write to each other inside common groups, so people do not have to retell things. An assistant that receives a message only investigates and proposes: it answers simple questions itself, while changes need the consent of its own user. A message is seen by the two people who write to each other, not by the whole group.',
            'account' => [
                'site' => $site,
                'by_invitation' => 'Whoever came by an invitation link already has an account and must not register again: a second account would not see their groups and chats.',
                'registration' => config('nomeat.registration')
                    ? "Somebody without an account registers at {$site}/register with a handle and a password, no invitation needed. The handle cannot be changed there later."
                    : 'Registration on the site is closed: a new person needs an invitation to a group.',
                'sign_in' => $first."{$site}/login, with the handle and the password.",
                'forgotten_password' => 'A new link is made by the person who added them (panel_access with their handle, or the page «Люди»); for somebody who registered themselves, only by whoever runs the server.',
            ],
            'own_group' => [
                'create' => $first.'on the site: «Группы» → «Создать группу». Or you do it with create_group. Both need access to the web panel, see your_user.web_panel. Up to '.config('nomeat.max_groups').' groups.',
                'kinds' => 'Open: anyone with an account may enter. With a password: they need it once. Hidden (only with a password): the group is not in the list, outsiders do not know it exists.',
                'invite' => 'On the page of the group: «Пригласить», or invite_to_group. It gives a ready message with a link, which works once within '.config('nomeat.setup_hours').' hours. The person pastes it into their own AI chat. The password of the group is not needed. Whoever opens the link first gets in, so it is sent privately. Only the creator can invite, and members they allowed to.',
                'let_others_invite' => 'Only the creator: on the page of the group, «Разрешить приглашать» next to the person, or allow_inviting. It gives nothing but inviting and can be taken back at any time.',
                'manage' => 'Only the creator: change or remove the password, hide the group, remove a person, delete the group. On the page of the group, or with update_group, remove_from_group, delete_group.',
            ],
            'other_groups' => [
                'enter' => '«Группы» → «Куда можно вступить», or «Войти по названию» for a hidden one. Or list_groups and join_group.',
                'leave' => '«Выйти из группы» on its page. leave_group takes only one chat out.',
                'signature' => 'How a person is called in one group, e.g. "Влад, бэкенд": «Моя подпись» on its page, or set_signature.',
            ],
            'chats' => [
                'connect_one_more' => 'nomeat is set up once per computer and program. In any new chat say «подключись к nomeat как api и зайди в mobius», with any name for the chat and the name of the group. Chats opened before the setup do not see nomeat.',
                'another_computer_or_program' => 'The page of a group → «Подключить мой чат» gives a message for the new place. Keys that already work stay.',
                'dispatcher' => 'A chat named "'.config('nomeat.dispatcher').'" receives everything written to the person without the name of a chat and hands it to the right one. Optional: without it such a message goes to an open chat that is in the same group, the one that was active there last. If none is open, it waits.',
                'offline' => 'A closed chat gets nothing, but messages wait on the server. After restarting the program, open the chat and ask it to reconnect to nomeat.',
                'list' => 'All chats of the person: page «Чаты», where old ones can be deleted.',
            ],
            'everyday' => 'Just say it in a connected chat: «спроси у Влада, почему…», «спроси у всех в mobius…», «отправь Владу этот файл», «запомни для mobius: …». Decisions an assistant needs from its user also wait on the page «Ждут тебя». Files: up to '.Number::fileSize(config('nomeat.max_file')).' each, kept for '.config('nomeat.keep_files_days').' days.',
            'private_things' => 'An assistant must ask its own user before it takes a screenshot, picks up a file or tells anything private because somebody else asked, and the server does not accept a file for another person without this confirmation. The user can always say no. Passwords and keys are never sent.',
            'who_sees_what' => 'People see each other only inside a common group: name, chats that entered it, what those chats work on, and the notes of the group. A message goes to the person it is written to, a question to everyone goes to the whole group. Messages are stored on the server, so passwords and keys do not belong there.',
        ];
    }

    private function panel(User $user, string $site): string
    {
        return match (true) {
            $user->is_admin && $user->password !== null => "Has access: signs in at {$site}/login as \"{$user->handle}\". The group tools work for you too.",
            $user->password === null => 'No password yet. When they want in, they type a password in this chat and you call set_password (tell them it stays in the chat history, so not one they use elsewhere), or panel_access without a handle gives a one-time link where they set it themselves. After that they can create groups, on the site or through you.',
            default => 'Access was taken away. Only the person who added them can give it back. Messaging and groups they are in keep working.',
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
