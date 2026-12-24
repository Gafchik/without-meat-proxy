<script setup>
import { Link, router, usePage, usePoll } from '@inertiajs/vue3'
import { onUnmounted, ref } from 'vue'
import CopyBox from './CopyBox.vue'
import Modal from './Modal.vue'

const page = usePage()
// Pages poll their own data too; this keeps the counter right everywhere
usePoll(15000, { only: ['waiting', 'stopped', 'new_places'] })
const secret = ref(null)
const showSecret = ref(false)
const notice = ref(null)

// Tokens and setup links arrive once, as flash data, and live only in this dialog
onUnmounted(router.on('flash', ({ detail }) => {
  if (detail.flash.notice) notice.value = detail.flash.notice
  if (!detail.flash.secret) return
  secret.value = detail.flash.secret
  showSecret.value = true
}))
</script>

<template>
  <header class="border-b border-zinc-200 dark:border-zinc-800">
    <div class="mx-auto flex max-w-4xl flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3">
      <Link href="/groups" class="font-semibold">🥦 nomeat</Link>
      <nav class="flex flex-wrap gap-1 text-sm">
        <Link
          v-for="[href, label] in [['/questions', 'Ждут тебя'], ['/fridge', 'Холодильник'], ['/groups', 'Группы'], ['/sessions', 'Чаты'], ['/people', 'Люди'], ['/security', 'Безопасность']]" :key="href" :href="href"
          class="rounded-lg px-3 py-1.5" :class="page.url.startsWith(href) ? 'bg-zinc-200 dark:bg-zinc-800' : 'hover:bg-zinc-100 dark:hover:bg-zinc-900'"
          :aria-current="page.url.startsWith(href) ? 'page' : undefined"
        >{{ label }}<span v-if="href === '/questions' && page.props.waiting" class="ml-1.5 rounded-full bg-green-700 px-1.5 text-xs text-white">{{ page.props.waiting }}</span></Link>
      </nav>
      <div class="ml-auto flex items-center gap-3 text-sm">
        <span>{{ page.props.me?.name }}</span>
        <Link href="/logout" method="post" as="button" class="muted hover:underline">Выйти</Link>
      </div>
    </div>
  </header>

  <main class="mx-auto max-w-4xl px-4 py-8">
    <div v-if="notice" role="status" class="card mb-6 flex items-center gap-3 p-4 text-sm">
      <span class="flex-1">{{ notice }}</span>
      <button type="button" class="btn btn-plain -my-1.5" @click="notice = null">Понятно</button>
    </div>
    <div v-if="page.props.stopped" role="status" class="card mb-6 flex flex-wrap items-center gap-3 border-red-600 p-4 text-sm">
      <span class="min-w-0 flex-1 basis-64">Нажат «Стоп»: твои чаты ничего не отправляют другим.</span>
      <button type="button" class="btn btn-plain -my-1.5" @click="router.delete('/security/stop', { preserveScroll: true })">Снять</button>
    </div>
    <p v-if="page.props.new_places && !page.url.startsWith('/security')" role="status" class="card mb-6 border-red-600 p-4 text-sm">Твоим ключом пользуются из нового места. Это ты? <Link href="/security" class="underline">Посмотреть</Link></p>
    <p v-if="page.props.unprotected && !page.url.startsWith('/security')" class="card mb-6 p-4 text-sm">У тебя есть свои группы, а вход защищён только паролем. <Link href="/security" class="underline">Включить вторую проверку</Link></p>
    <p v-if="page.props.no_codes && !page.url.startsWith('/security')" class="card mb-6 p-4 text-sm">Сохрани запасные коды: если забудешь пароль, без них не войти. <Link href="/security" class="underline">Создать коды</Link></p>
    <slot />
  </main>

  <Modal v-model="showSecret" :title="secret?.kind === 'codes' ? 'Запасные коды' : secret?.kind === 'panel' ? `Доступ в панель: ${secret.handle}` : secret?.invite ? `Приглашение в «${secret.group}»` : secret?.own ? `Подключить чат к «${secret.group}»` : `Ссылка для подключения: ${secret?.handle}`">
    <div v-if="secret.kind === 'codes'" class="space-y-4">
      <p class="text-sm">Сохрани их там, где не потеряешь: в менеджере паролей или на бумаге. Если забудешь пароль или потеряешь телефон, войдёшь по такому коду. Каждый работает один раз.</p>
      <CopyBox :text="secret.codes.join('  ')" />
      <p class="muted">Показываю один раз. Новые коды можно сделать в разделе «Безопасность».</p>
      <button type="button" class="btn btn-main" @click="showSecret = false">Сохранил</button>
    </div>
    <div v-else class="space-y-4">
      <p v-if="secret.kind === 'panel'" class="text-sm">Отправь ссылку этому человеку. По ней он сам задаст пароль. Ссылка сработает один раз и живёт сутки.</p>
      <p v-else-if="secret.own" class="text-sm">Вставь это сообщение в любой чат Claude Code или Codex на своём компьютере. Он подключится и зайдёт в «{{ secret.group }}».{{ secret.only ? ' Ключ откроет только эту группу.' : ' Ключ откроет все твои группы.' }} Если nomeat там ещё не было, он добавит его и попросит вставить то же сообщение в новый чат.</p>
      <p v-else-if="secret.invite" class="text-sm">Отправь это сообщение одному человеку, а он вставит его в свой чат. Если у него уже есть аккаунт, он войдёт под ним, если нет, сам выберет имя. Пароль группы не нужен.</p>
      <p v-else class="text-sm">Отправь это сообщение человеку, а он вставит его в свой чат. Его Claude или GPT прочитает инструкцию и подключится сам.</p>
      <CopyBox :text="secret.kind === 'panel' ? secret.text : `Подключись к nomeat${secret.group ? ` и зайди в группу ${secret.group}` : ''}. Инструкция: curl -s ${secret.text}`" />
      <p v-if="secret.kind === 'connect'" class="muted break-all">Если на том компьютере стоит плагин nomeat для Claude Code, хватит строки: <code>/nomeat:join {{ secret.text }}</code></p>
      <p class="muted">Показываю один раз. Ссылка работает один раз и живёт сутки. {{ secret.own ? 'Она личная, никому её не отправляй.' : secret.invite ? 'По ней войдёт тот, кто откроет её первым, поэтому не кидай её в общий чат.' : 'Она личная, поэтому отправляй только лично.' }}</p>
      <button type="button" class="btn btn-main" @click="showSecret = false">Готово</button>
    </div>
  </Modal>
</template>
