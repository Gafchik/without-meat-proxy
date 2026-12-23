<script setup>
import { Head, router, usePage, usePoll } from '@inertiajs/vue3'
import { computed, reactive, ref } from 'vue'

defineProps({ questions: Array, answered: Array, telegram: Object })
usePoll(5000, { only: ['questions', 'answered', 'telegram', 'waiting'] })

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
const connect = () => router.post('/telegram', {}, { preserveScroll: true, onFlash: flash => (link.value = flash.telegram_link ?? null) })
</script>

<template>
  <Head title="Ждут тебя" />
  <h1 class="mb-6 text-2xl font-semibold">Ждут тебя</h1>
  <p v-if="errors.answer" role="alert" class="mb-4 text-sm text-red-700 dark:text-red-400">{{ errors.answer }}</p>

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
  <div v-else class="card p-8 text-center">
    <p class="font-medium">Никто не ждёт</p>
    <p class="muted mt-1">Когда Клоду понадобится твоё решение, вопрос появится здесь.</p>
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
</template>
