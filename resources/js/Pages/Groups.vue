<script setup>
import { Head, Link, useForm, usePoll } from '@inertiajs/vue3'
import { ref } from 'vue'
import AccessFields from '../Components/AccessFields.vue'
import Field from '../Components/Field.vue'
import MeatCounter from '../Components/MeatCounter.vue'
import Modal from '../Components/Modal.vue'
import { levels, plural } from '../meat'

defineProps({ groups: Array, meat: Object })
usePoll(5000, { only: ['groups', 'meat'] })

const creating = ref(false)
const form = useForm({ name: '', password: '', listed: true })
</script>

<template>
  <Head title="Группы" />
  <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-2xl font-semibold">Группы</h1>
    <button type="button" class="btn btn-main" @click="creating = true">Создать группу</button>
  </div>

  <MeatCounter :meat="meat.total" class="mb-6" />

  <ul v-if="groups.length" class="grid gap-3 sm:grid-cols-2">
    <li v-for="group in groups" :key="group.id">
      <Link :href="`/groups/${group.id}`" class="card block p-5 hover:border-green-600">
        <span class="flex items-center justify-between gap-3">
          <span class="truncate text-lg font-medium">{{ group.name }}</span>
          <span v-if="group.is_mine" class="tag shrink-0">твоя</span>
        </span>
        <span class="muted mt-1 block">{{ plural(group.people, ['человек', 'человека', 'человек']) }}, {{ plural(group.online, ['сессия', 'сессии', 'сессий']) }} в сети</span>
        <span class="mt-3 flex gap-2">
          <span class="tag">{{ group.has_password ? 'с паролем' : 'открытая' }}</span>
          <span v-if="!group.listed" class="tag">скрытая</span>
          <span v-if="levels[meat.levels[group.id]]" class="tag">{{ levels[meat.levels[group.id]].icon }} {{ levels[meat.levels[group.id]].name }}</span>
        </span>
      </Link>
    </li>
  </ul>
  <div v-else class="card p-8 text-center">
    <p class="font-medium">Пока ни одной группы</p>
    <p class="muted mt-1">Создай первую, например для команды или пет-проекта. Люди видят друг друга только внутри общей группы.</p>
  </div>

  <Modal v-model="creating" title="Новая группа">
    <form class="space-y-4" @submit.prevent="form.post('/groups')">
      <Field v-model="form.name" label="Название" maxlength="40" autocomplete="off" autofocus required placeholder="mobius" :error="form.errors.name" />
      <AccessFields :form="form" />
      <div class="flex gap-2">
        <button class="btn btn-main" :disabled="form.processing">Создать</button>
        <button type="button" class="btn btn-plain" @click="creating = false">Отмена</button>
      </div>
    </form>
  </Modal>
</template>
