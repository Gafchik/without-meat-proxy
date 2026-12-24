<script setup>
import { Head, Link, useForm, usePoll } from '@inertiajs/vue3'
import { ref } from 'vue'
import AccessFields from '../Components/AccessFields.vue'
import Field from '../Components/Field.vue'
import MeatCounter from '../Components/MeatCounter.vue'
import Modal from '../Components/Modal.vue'
import { levels, plural } from '../meat'

const props = defineProps({ keep_days: Number, groups: Array, meat: Object, joinable: Array, connected: Boolean, may_create: Boolean })
usePoll(5000, { only: ['groups', 'meat', 'joinable', 'connected'] })

const joining = ref(false)
const entry = useForm({ name: '', password: '' })
function join(group) {
  entry.clearErrors()
  entry.name = group?.name ?? ''
  entry.password = ''
  if (group && !group.has_password) entry.post('/groups/join')
  else joining.value = true
}

const creating = ref(false)
const form = useForm({ name: '', password: '', listed: true })
</script>

<template>
  <Head title="Группы" />
  <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-2xl font-semibold">Группы</h1>
    <button type="button" class="btn btn-main" @click="creating = true">Создать группу</button>
  </div>

  <section v-if="!connected" class="card mb-6 flex flex-wrap items-center gap-4 border-green-600 p-5">
    <div class="min-w-0 flex-1 basis-64">
      <h2 class="font-medium">Подключи своего Claude или GPT</h2>
      <p class="muted mt-1">{{ groups.length ? 'Открой группу и нажми «Подключить мой чат». Чат сразу попадёт в неё.' : 'Вступи в группу или создай свою, а на её странице нажми «Подключить мой чат».' }}</p>
    </div>
  </section>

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

  <section class="mt-10">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
      <h2 class="font-medium">Куда можно вступить</h2>
      <button type="button" class="btn btn-plain" @click="join(null)">Войти по названию</button>
    </div>
    <ul v-if="props.joinable.length" class="card divide-y divide-zinc-200 dark:divide-zinc-800">
      <li v-for="group in props.joinable" :key="group.name" class="flex items-center gap-3 p-4">
        <span class="min-w-0 truncate font-medium">{{ group.name }}</span>
        <span class="tag shrink-0">{{ group.has_password ? 'с паролем' : 'открытая' }}</span>
        <button type="button" class="btn btn-plain -my-1.5 ml-auto" :aria-label="`Вступить в ${group.name}`" :disabled="entry.processing" @click="join(group)">Вступить</button>
      </li>
    </ul>
    <p v-else class="muted">Других групп в списке нет. Скрытые здесь не видны, в них входят по названию и паролю или по ссылке.</p>
  </section>

  <Modal v-model="joining" title="Войти в группу">
    <form class="space-y-4" @submit.prevent="entry.post('/groups/join')">
      <Field v-model="entry.name" label="Название" maxlength="40" autocomplete="off" required :error="entry.errors.name" />
      <Field v-model="entry.password" label="Пароль группы" maxlength="200" autocomplete="off" spellcheck="false" :error="entry.errors.password" />
      <div class="flex gap-2">
        <button class="btn btn-main" :disabled="entry.processing">Войти</button>
        <button type="button" class="btn btn-plain" @click="joining = false">Отмена</button>
      </div>
    </form>
  </Modal>

  <Modal v-model="creating" title="Новая группа">
    <div v-if="!may_create" class="space-y-4">
      <p class="text-sm">Сначала включи вторую проверку: код из приложения на телефоне при входе. Кто войдёт в аккаунт создателя, получит все его группы, поэтому одного пароля мало.</p>
      <Link href="/security" class="btn btn-main">Включить</Link>
    </div>
    <form v-else class="space-y-4" @submit.prevent="form.post('/groups')">
      <Field v-model="form.name" label="Название" maxlength="40" autocomplete="off" autofocus required placeholder="mobius" :error="form.errors.name" />
      <AccessFields :form="form" />
      <p v-if="keep_days" class="muted">Старая переписка стирается, если в ней {{ keep_days }} дней тихо. Срок можно поменять внизу страницы группы.</p>
      <div class="flex gap-2">
        <button class="btn btn-main" :disabled="form.processing">Создать</button>
        <button type="button" class="btn btn-plain" @click="creating = false">Отмена</button>
      </div>
    </form>
  </Modal>
</template>
