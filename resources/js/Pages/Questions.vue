<script setup>
import { Head, router, usePage, usePoll } from '@inertiajs/vue3'
import { computed, reactive, ref } from 'vue'
import Modal from '../Components/Modal.vue'

defineProps({ knocks: Array, outgoing: Array, sent: Array, questions: Array, answered: Array, telegram: Object })
usePoll(5000, { only: ['knocks', 'outgoing', 'sent', 'questions', 'answered', 'telegram', 'waiting', 'stopped'] })

const page = usePage()
const errors = computed(() => page.props.errors ?? {})
const own = reactive({})
const busy = ref(null)
const link = ref(null)

function answer(question, text) {
  if (!text?.trim()) return
  router.post(`/questions/${question.id}/answer`, { answer: text }, {
    preserveScroll: true,
    onStart: () => (busy.value = question.id),
    onFinish: () => (busy.value = null),
  })
}
const letting = ref(null)
const answerKnock = (person, yes) => router.post(`/knocks/${person.id}/${yes ? 'let-in' : 'block'}`, {}, {
  preserveScroll: true,
  onStart: () => (letting.value = person.id),
  onFinish: () => (letting.value = null),
})
const trust = reactive({})
const deciding = ref(null)
const decide = (item, yes) => router.post(`/outgoing/${item.id}/${yes ? 'approve' : 'refuse'}`, yes ? { trust: !!trust[item.id] } : {}, {
  preserveScroll: true,
  onStart: () => (deciding.value = item.id),
  onFinish: () => (deciding.value = null),
})
const whose = item => {
  if (item.kind === 'enter') return `Чат ${item.session} хочет войти ещё и в группу «${item.group}»`
  if (item.kind === 'poll') return `Чат ${item.session} хочет спросить всех в группе «${item.group}»`
  if (item.to_me) return `Чат ${item.session} хочет написать твоему же чату`
  return `Чат ${item.session} хочет отправить: ${item.to_name && item.to_name !== item.to ? `${item.to_name} (${item.to})` : item.to}${item.group ? `, группа «${item.group}»` : ''}`
}
const recalling = ref(null)
const recall = () => router.delete(`/messages/${recalling.value.id}`, { preserveScroll: true, onFinish: () => (recalling.value = null) })
const connect = () => router.post('/telegram', {}, { preserveScroll: true, onFlash: flash => (link.value = flash.telegram_link ?? null) })
</script>

<template>
  <Head title="Ждут тебя" />
  <h1 class="mb-6 text-2xl font-semibold">Ждут тебя</h1>
  <p v-if="errors.answer" role="alert" class="mb-4 text-sm text-red-700 dark:text-red-400">{{ errors.answer }}</p>

  <p v-if="errors.outgoing" role="alert" class="mb-4 text-sm text-red-700 dark:text-red-400">{{ errors.outgoing }}</p>

  <section v-if="knocks.length" class="mb-8">
    <h2 class="mb-1 font-medium">Пишут впервые</h2>
    <p class="muted mb-3">Твои чаты этого ещё не видели. Пустишь, и человек сможет писать им сразу. Не знаешь, кто это, заблокируй: он об этом не узнает.</p>
    <ul class="space-y-3">
      <li v-for="person in knocks" :key="person.id" class="card p-5">
        <p class="font-medium break-words">{{ person.name !== person.handle ? `${person.name} (${person.handle})` : person.handle }}{{ person.group ? `, группа «${person.group}»` : '' }}</p>
        <div v-for="message in person.messages" :key="message.id" class="mt-3">
          <p class="muted">{{ message.when }}</p>
          <div class="mt-1 max-h-80 overflow-y-auto rounded-lg bg-zinc-100 p-3 text-sm break-words whitespace-pre-line dark:bg-zinc-800">
            <p v-if="message.subject" class="mb-2 font-medium">{{ message.subject }}</p>{{ message.text }}
          </div>
          <p v-for="(value, name) in message.meta" :key="name" class="muted mt-2 break-words">{{ name }}: {{ value }}</p>
          <div v-for="file in message.files" :key="file.name" class="mt-2 text-sm">
            <p class="break-all">{{ file.name }} <span class="muted">{{ file.size }}</span></p>
            <p v-for="risk in file.risks" :key="risk" class="text-red-700 dark:text-red-400">Осторожно: {{ risk }}</p>
          </div>
        </div>
        <div class="mt-4 flex flex-wrap gap-2">
          <button type="button" class="btn btn-main" :disabled="letting === person.id" @click="answerKnock(person, true)">Пустить</button>
          <button type="button" class="btn btn-danger" :disabled="letting === person.id" @click="answerKnock(person, false)">Заблокировать</button>
        </div>
      </li>
    </ul>
  </section>

  <section v-if="outgoing.length" class="mb-8">
    <h2 class="mb-1 font-medium">Ждут отправки</h2>
    <p class="muted mb-3">Пока не нажмёшь «Отправить», это никуда не уйдёт. Проверь, что внутри нет лишнего.</p>
    <ul class="space-y-3">
      <li v-for="item in outgoing" :key="item.id" class="card p-5">
        <p class="font-medium break-words">{{ whose(item) }}</p>
        <p class="muted mt-1">{{ item.asked }}. {{ item.reasons.join('. ') }}.</p>
        <p v-if="item.kind === 'enter' && item.opens_key" class="mt-3 text-sm">Если пустить, ключ этого компьютера откроет и эту группу.</p>
        <p v-if="item.kind === 'enter' && item.mixes" class="mt-3 text-sm">Если пустить, этот чат будет знать, о чём говорят в обеих группах. Безопаснее открыть для новой группы отдельный чат.</p>
        <div v-if="item.text" class="mt-3 max-h-80 overflow-y-auto rounded-lg bg-zinc-100 p-3 text-sm break-words whitespace-pre-line dark:bg-zinc-800">
          <p v-if="item.subject" class="mb-2 font-medium">{{ item.subject }}</p>{{ item.text }}
        </div>
        <p v-for="(value, name) in item.meta" :key="name" class="muted mt-2 break-words">{{ name }}: {{ value }}</p>
        <ul v-if="item.files.length" class="mt-3 space-y-3">
          <li v-for="file in item.files" :key="file.id" class="text-sm">
            <p class="break-all"><a :href="`${file.url}?save=1`" class="underline">{{ file.name }}</a> <span class="muted">{{ file.size }}</span></p>
            <p v-for="risk in file.risks" :key="risk" class="text-red-700 dark:text-red-400">Осторожно: {{ risk }}</p>
            <a v-if="file.image" :href="file.url" target="_blank" rel="noopener"><img :src="file.url" :alt="`Картинка ${file.name}, которая уйдёт`" class="mt-2 max-h-96 max-w-full rounded-lg border border-zinc-200 dark:border-zinc-700"></a>
          </li>
        </ul>
        <label v-if="item.can_trust" class="mt-4 flex items-start gap-2 text-sm">
          <input v-model="trust[item.id]" type="checkbox" class="mt-1 accent-green-700"> <span>Я знаю этого человека, дальше обычный текст отправлять без вопросов. Файлы всё равно будут ждать тебя.</span>
        </label>
        <div class="mt-4 flex flex-wrap gap-2">
          <button type="button" class="btn btn-main" :disabled="deciding === item.id" @click="decide(item, true)">{{ item.kind === 'enter' ? 'Пустить' : 'Отправить' }}</button>
          <button type="button" class="btn btn-plain" :disabled="deciding === item.id" @click="decide(item, false)">{{ item.kind === 'enter' ? 'Не пускать' : 'Не отправлять' }}</button>
        </div>
      </li>
    </ul>
  </section>

  <h2 v-if="(outgoing.length || knocks.length) && questions.length" class="mb-3 font-medium">Вопросы</h2>
  <ul v-if="questions.length" class="space-y-3">
    <li v-for="question in questions" :key="question.id" class="card p-5">
      <p class="muted">{{ question.session }}{{ question.model ? ` (${question.model})` : '' }}, {{ question.asked }}<template v-if="!question.online">. Чат не в сети, ответ он получит, когда подключится</template></p>
      <p class="mt-2 break-words whitespace-pre-line">{{ question.text }}</p>
      <div v-if="question.options.length" class="mt-4 flex flex-wrap gap-2">
        <button
          v-for="(option, i) in question.options" :key="option" type="button" class="btn" :class="i ? 'btn-plain' : 'btn-main'"
          :disabled="busy === question.id" @click="answer(question, option)"
        >{{ option }}</button>
      </div>
      <form class="mt-3 flex gap-2" @submit.prevent="answer(question, own[question.id])">
        <input v-model="own[question.id]" class="input" maxlength="2000" autocomplete="off" aria-label="Свой ответ" :placeholder="question.options.length ? 'Или ответь своими словами' : 'Твой ответ'">
        <button class="btn btn-plain" :disabled="busy === question.id">Ответить</button>
      </form>
      <button type="button" class="muted mt-3 hover:underline" :disabled="busy === question.id" @click="router.delete(`/questions/${question.id}`, { preserveScroll: true })">Закрыть без ответа</button>
    </li>
  </ul>
  <div v-else-if="!outgoing.length && !knocks.length" class="card p-8 text-center">
    <p class="font-medium">Никто не ждёт</p>
    <p class="muted mt-1">Когда Клоду понадобится твоё решение, вопрос появится здесь. Сюда же попадает то, что он хочет отправить новому человеку, и первые сообщения от новых людей.</p>
  </div>

  <section class="mt-8">
    <h2 class="mb-2 font-medium">Telegram</h2>
    <p v-if="!telegram.available" class="muted">Вопросы могут приходить и в телегу, но на этом сервере бот не настроен. Как это сделать, написано в README.</p>
    <template v-else-if="telegram.connected">
      <p class="muted mb-3">Подключён, вопросы приходят и туда.</p>
      <button type="button" class="btn btn-danger -ml-3.5" @click="router.delete('/telegram', { preserveScroll: true })">Отключить</button>
    </template>
    <template v-else>
      <p class="muted mb-3">Вопросы будут приходить в телегу, отвечать можно прямо оттуда. Их текст при этом проходит через серверы Telegram.</p>
      <a v-if="link" :href="link" target="_blank" rel="noopener noreferrer" class="btn btn-main">Открыть бота и нажать «Старт»</a>
      <button v-else type="button" class="btn btn-plain" @click="connect">Подключить Telegram</button>
      <p v-if="errors.telegram" role="alert" class="mt-2 text-sm text-red-700 dark:text-red-400">{{ errors.telegram }}</p>
    </template>
  </section>

  <section v-if="answered.length" class="mt-8">
    <h2 class="mb-2 font-medium">Последние ответы</h2>
    <ul class="card divide-y divide-zinc-200 dark:divide-zinc-800">
      <li v-for="question in answered" :key="question.id" class="p-4 text-sm">
        <p class="line-clamp-2">{{ question.text }}</p>
        <p class="mt-1 font-medium break-words">{{ question.answer }}</p>
      </li>
    </ul>
  </section>

  <section v-if="sent.length" class="mt-8">
    <h2 class="mb-1 font-medium">Отправлено за неделю</h2>
    <p class="muted mb-3">Ушло лишнее? Отзови: текст и файлы сотрутся с сервера. Что уже прочитали, не вернуть.</p>
    <ul class="card divide-y divide-zinc-200 dark:divide-zinc-800">
      <li v-for="message in sent" :key="message.id" class="flex items-start gap-3 p-4 text-sm">
        <div class="min-w-0 flex-1">
          <p class="line-clamp-2 break-words">{{ message.text }}</p>
          <p class="muted mt-1 break-words">{{ message.to }}, {{ message.when }}{{ message.read ? ', уже доставлено' : '' }}{{ message.files.length ? `, файлы: ${message.files.join(', ')}` : '' }}</p>
        </div>
        <button type="button" class="btn btn-danger -my-1.5" @click="recalling = message">Отозвать</button>
      </li>
    </ul>
  </section>

  <Modal :model-value="!!recalling" title="Отозвать сообщение?" @update:model-value="recalling = null">
    <p class="text-sm">Текст и файлы сотрутся, ссылки на них перестанут работать. {{ recalling.read ? 'Его уже доставили, так что прочитать могли. Если там был пароль или ключ, смени его.' : 'Его ещё не доставили.' }}</p>
    <div class="mt-5 flex gap-2">
      <button type="button" class="btn btn-main" @click="recall">Отозвать</button>
      <button type="button" class="btn btn-plain" @click="recalling = null">Отмена</button>
    </div>
  </Modal>
</template>
