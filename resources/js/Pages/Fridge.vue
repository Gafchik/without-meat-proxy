<script setup>
import { Head, router, usePoll } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Modal from '../Components/Modal.vue'

const props = defineProps({ for_me: Array, from_me: Array })
usePoll(15000, { only: ['for_me', 'from_me', 'waiting', 'stopped'] })

const tab = ref('for_me')
// Entries of different people about one ticket stand together, at the place of the first one
const tasks = computed(() => [...Map.groupBy(props[tab.value], task => (task.ticket && !['done', 'gone'].includes(task.state) ? task.ticket : task.id)).values()].flat())
const unfinished = list => list.filter(task => !['done', 'gone'].includes(task.state)).length
const states = {
  for_me: { shelved: 'Ждёт тебя', offered: 'Предлагают взять', taken: 'В работе', done: 'Готово', gone: 'Не нужна' },
  from_me: { shelved: 'Лежит, ещё не взяли', offered: 'Передана, ответа нет', taken: 'Взяли в работу', done: 'Готово', gone: 'Не нужна' },
}
const person = task => (task.who ? `${tab.value === 'for_me' ? 'От' : 'Кому'}: ${task.who}` : 'Себе')
// Headings that hand_off_task puts between the parts
const parts = { Goal: 'Зачем', Done: 'Что готово', Remaining: 'Что осталось', 'Stuck on': 'Где застряли', 'Tried, did not work': 'Что не помогло', 'How to check': 'Как проверить' }
const readable = text => text.replace(/^(Goal|Done|Remaining|Stuck on|Tried, did not work|How to check):$/gm, (_, part) => `${parts[part]}:`)

const removing = ref(null)
const busy = ref(false)
const remove = () => router.delete(`/fridge/${removing.value.id}`, {
  preserveScroll: true,
  onStart: () => (busy.value = true),
  onFinish: () => { busy.value = false; removing.value = null },
})
</script>

<template>
  <Head title="Холодильник" />
  <h1 class="mb-2 text-2xl font-semibold">Холодильник</h1>
  <p class="muted mb-6">Контекст, который передали на потом. Каждую запись видят только двое: кто положил и кому. Чтобы взять, скажи чату «достань MD-123 из холодильника».</p>

  <div class="mb-4 flex gap-1 text-sm">
    <button
      v-for="[key, label] in [['for_me', 'Для меня'], ['from_me', 'От меня']]" :key="key" type="button" :aria-pressed="tab === key"
      class="rounded-lg px-3 py-1.5" :class="tab === key ? 'bg-zinc-200 dark:bg-zinc-800' : 'hover:bg-zinc-100 dark:hover:bg-zinc-900'" @click="tab = key"
    >{{ label }}<span v-if="unfinished(props[key])" class="muted ml-1.5">{{ unfinished(props[key]) }}</span></button>
  </div>

  <ul v-if="tasks.length" class="space-y-3">
    <li v-for="task in tasks" :key="task.id" class="card p-5" :class="{ 'opacity-60': ['done', 'gone'].includes(task.state) }">
      <div class="flex flex-wrap items-start gap-x-4 gap-y-2">
        <div class="min-w-0 flex-1 basis-64">
          <p class="font-medium break-words">
            <a v-if="task.link" :href="task.link" target="_blank" rel="noopener noreferrer nofollow" class="underline">{{ task.ticket }}</a><template v-else>{{ task.ticket }}</template><template v-if="task.ticket"> · </template>{{ task.title }}
          </p>
          <p class="muted break-words">{{ person(task) }}<template v-if="task.group">, группа «{{ task.group }}»</template>, {{ task.when }}</p>
          <p v-if="task.branch" class="muted break-all">Ветка: {{ task.branch }}</p>
        </div>
        <span class="tag">{{ states[tab][task.state] }}<template v-if="task.state === 'taken' && task.chat">: {{ task.chat }}</template></span>
      </div>
      <details v-if="task.texts.length" class="mt-3">
        <summary class="text-sm">Весь контекст<span v-if="task.texts.length > 1" class="muted">, дополнений: {{ task.texts.length - 1 }}</span></summary>
        <div v-for="(message, index) in task.texts" :key="message.id" class="mt-3 border-l-2 border-zinc-200 pl-3 dark:border-zinc-700">
          <p v-if="index" class="muted mb-1">Дополнение, {{ message.when }}</p>
          <p class="text-sm break-words whitespace-pre-wrap">{{ readable(message.text) }}</p>
          <p v-for="name in message.files" :key="name" class="muted mt-1 break-all">📎 {{ name }}</p>
        </div>
      </details>
      <button v-if="!['done', 'gone'].includes(task.state)" type="button" class="btn btn-danger mt-3 -ml-3.5" :aria-label="`Убрать ${task.title}`" @click="removing = { ...task, mine: tab === 'from_me' }">Убрать</button>
    </li>
  </ul>
  <div v-else class="card p-8 text-center">
    <p class="font-medium">{{ tab === 'for_me' ? 'Пусто, всё съели' : 'Ты никому ничего не оставлял' }}</p>
    <p class="muted mt-1">{{ tab === 'for_me' ? 'Когда тебе оставят контекст, он появится здесь.' : 'Скажи чату: «положи Максу в холодильник MD-123».' }}</p>
  </div>

  <Modal :model-value="!!removing" :title="removing ? `Убрать «${removing.title}»?` : ''" @update:model-value="removing = null">
    <p class="text-sm">{{ removing.mine ? 'Запись больше нельзя будет взять.' : 'Тот, кто её оставил, увидит, что она не нужна.' }} Переписка останется.</p>
    <div class="mt-5 flex gap-2">
      <button type="button" class="btn btn-danger" :disabled="busy" @click="remove">Убрать</button>
      <button type="button" class="btn btn-plain" @click="removing = null">Отмена</button>
    </div>
  </Modal>
</template>
