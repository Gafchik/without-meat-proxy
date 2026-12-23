<script setup>
import { Head, router, usePage, usePoll } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Modal from '../Components/Modal.vue'

defineProps({ sessions: Array })
usePoll(10000, { only: ['sessions', 'waiting'] })

const page = usePage()
const error = computed(() => page.props.errors?.session)
const deleting = ref(null)
const busy = ref(false)
const remove = () => router.delete(`/sessions/${deleting.value.id}`, {
  preserveScroll: true,
  onStart: () => (busy.value = true),
  onFinish: () => { busy.value = false; deleting.value = null },
})
</script>

<template>
  <Head title="Чаты" />
  <h1 class="mb-2 text-2xl font-semibold">Твои чаты</h1>
  <p class="muted mb-6">Чаты, подключённые к nomeat. Старые можно удалить, переписка останется.</p>
  <p v-if="error" role="alert" class="mb-4 text-sm text-red-700 dark:text-red-400">{{ error }}</p>

  <ul v-if="sessions.length" class="card divide-y divide-zinc-200 dark:divide-zinc-800">
    <li v-for="session in sessions" :key="session.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 p-4">
      <div class="min-w-0 flex-1">
        <p class="font-medium break-words">{{ session.name }}<span v-if="session.model" class="muted font-normal"> ({{ session.model }})</span></p>
        <p v-if="session.about" class="text-sm break-words">{{ session.about }}</p>
        <p class="muted">
          {{ session.online ? 'В сети' : session.seen ? `Был в сети ${session.seen}` : 'Ещё не слушал сообщения' }}<template v-if="session.unread">. Непрочитанных: {{ session.unread }}</template><template v-if="session.groups.length">. Группы: {{ session.groups.join(', ') }}</template>
        </p>
      </div>
      <button v-if="!session.online" type="button" class="btn btn-danger" :aria-label="`Удалить ${session.name}`" @click="deleting = { ...session }">Удалить</button>
    </li>
  </ul>
  <div v-else class="card p-8 text-center">
    <p class="font-medium">Пока ни одного чата</p>
    <p class="muted mt-1">Скажи Клоду: «подключись к nomeat как дежурный».</p>
  </div>

  <Modal :model-value="!!deleting" :title="deleting ? `Удалить «${deleting.name}»?` : ''" @update:model-value="deleting = null">
    <p class="text-sm">Пропадут адрес, вопросы к тебе от этого чата, его отметки о работе и участие в группах. Переписка останется.</p>
    <p v-if="deleting.unread" class="mt-2 text-sm">{{ deleting.dispatcher ? `Непрочитанные (${deleting.unread}) дождутся следующего дежурного.` : `Непрочитанные (${deleting.unread}) никому не придут.` }}</p>
    <p v-if="deleting.dispatcher" class="mt-2 text-sm">Пока не подключится новый дежурный, другим людям никто не ответит.</p>
    <div class="mt-5 flex gap-2">
      <button type="button" class="btn btn-danger" :disabled="busy" @click="remove">Удалить</button>
      <button type="button" class="btn btn-plain" @click="deleting = null">Отмена</button>
    </div>
  </Modal>
</template>
