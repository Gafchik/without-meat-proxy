<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import { ref } from 'vue'
import Field from '../Components/Field.vue'
import Modal from '../Components/Modal.vue'

defineProps({ people: Array, my_groups: Array })

const adding = ref(false)
const form = useForm({ handle: '', name: '', groups: [] })
const add = () => form.post('/people', { onSuccess: () => { adding.value = false; form.reset() } })

const renaming = ref(false)
const me = useForm({ name: '' })
function rename(person) {
  me.clearErrors()
  me.name = person.name
  renaming.value = true
}
const saveName = () => me.put('/me/name', { preserveScroll: true, onSuccess: () => (renaming.value = false) })

const question = ref(null)
const ask = (title, text, button, run) => (question.value = { title, text, button, run })
const confirm = () => { const { run } = question.value; question.value = null; run() }
const options = { preserveScroll: true }

// «Новый» holds everything only because somebody chose it, or because people decide on this server
const levels = { new: 'Новый: всё ждёт моего решения', known: 'Знакомый: текст сразу, файлы ждут', own: usePage().props.hands_free ? 'Свой: чаты решают сами' : 'Свой: ждёт только странное' }
const trust = (person, level) => router.put(`/people/${person.id}/trust`, { level }, options)
const block = person => person.blocked
  ? router.put(`/people/${person.id}/block`, { block: false }, options)
  : ask('Заблокировать?', `Вы с ${person.handle} больше не сможете писать друг другу. Почему не доходит, этот человек не узнает.`, 'Заблокировать', () => router.put(`/people/${person.id}/block`, { block: true }, options))

const command = person => person.is_me || !person.connected
  ? router.post(`/people/${person.id}/command`, {}, options)
  : ask('Выдать новую ссылку?', `Старый ключ (${person.handle}) перестанет работать, и nomeat придётся подключить заново.`, 'Выдать', () => router.post(`/people/${person.id}/command`, {}, options))
const givePanel = person => router.post(`/people/${person.id}/panel`, {}, options)
const takePanel = person => ask('Забрать доступ в панель?', `${person.name} больше не сможет войти в панель. Переписка Клодов продолжит работать.`, 'Забрать', () => router.delete(`/people/${person.id}/panel`, options))
const disconnect = person => ask('Отменить доступ?', `Ссылка для ${person.handle} перестанет работать, и из групп этот человек пропадёт. Потом можно выдать новую ссылку.`, 'Отменить доступ', () => router.delete(`/people/${person.id}`, options))
</script>

<template>
  <Head title="Люди" />
  <div class="mb-2 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-2xl font-semibold">Люди</h1>
    <button type="button" class="btn btn-main" @click="adding = true">Добавить человека</button>
  </div>
  <p class="muted mb-6">Здесь те, с кем у тебя есть общая группа, и те, кого ты добавил, пока они не зашли. Как только человек зашёл, его аккаунт принадлежит только ему. {{ $page.props.hands_free ? 'Твои чаты пишут им сами. Хочешь сам решать, что уходит человеку и приходит от него, выбери ему «Новый».' : 'У каждого выбери, что твои чаты могут отправлять ему без твоего решения.' }}</p>

  <ul class="card divide-y divide-zinc-200 dark:divide-zinc-800">
    <li v-for="person in people" :key="person.id" class="p-5">
      <div class="flex flex-wrap items-center gap-2">
        <span class="font-medium">{{ person.name }}</span>
        <span class="muted">{{ person.handle }}</span>
        <span v-if="person.is_me" class="tag">это ты</span>
        <span v-if="person.is_admin" class="tag">админ</span>
        <span v-if="person.connected === false" class="tag">не подключён</span>
        <span v-if="person.blocked" class="tag">заблокирован</span>
      </div>
      <p class="muted mt-1">{{ person.groups.length ? `Общие группы: ${person.groups.join(', ')}` : 'Общих групп нет' }}</p>
      <div v-if="!person.is_me" class="mt-3 flex flex-wrap items-center gap-2">
        <select class="input w-auto max-w-full text-sm" :value="person.trust" :aria-label="`Что можно отправлять: ${person.handle}`" @change="trust(person, $event.target.value)">
          <option v-for="(label, level) in levels" :key="level" :value="level">{{ label }}</option>
        </select>
        <button type="button" class="btn btn-danger" @click="block(person)">{{ person.blocked ? 'Разблокировать' : 'Заблокировать' }}</button>
      </div>
      <div v-if="person.is_me || person.is_mine" class="mt-3 flex flex-wrap gap-2">
        <button type="button" class="btn btn-plain" @click="command(person)">Ссылка для подключения</button>
        <button v-if="person.is_me" type="button" class="btn btn-plain" @click="rename(person)">Изменить имя</button>
        <template v-if="person.is_mine">
          <button type="button" class="btn btn-plain" @click="givePanel(person)">{{ person.is_admin ? 'Новая ссылка в панель' : 'Дать доступ в панель' }}</button>
          <button v-if="person.is_admin" type="button" class="btn btn-danger" @click="takePanel(person)">Забрать доступ в панель</button>
          <button type="button" class="btn btn-danger" @click="disconnect(person)">Отменить доступ</button>
        </template>
      </div>
    </li>
  </ul>

  <Modal v-model="adding" title="Новый человек">
    <form class="space-y-4" @submit.prevent="add">
      <Field v-model="form.handle" label="Короткое имя" maxlength="40" autocomplete="off" autocapitalize="none" autofocus required placeholder="влад" hint="По нему пишут: «передай влад, что…». Поменять потом нельзя. Если у человека уже есть аккаунт, пригласи его со страницы группы." :error="form.errors.handle" />
      <Field v-model="form.name" label="Как показывать" maxlength="100" autocomplete="off" placeholder="Влад" :error="form.errors.name" />
      <fieldset v-if="my_groups.length">
        <legend class="mb-1 text-sm font-medium">Сразу добавить в группы</legend>
        <label v-for="group in my_groups" :key="group.id" class="flex items-center gap-2 py-1 text-sm">
          <input v-model="form.groups" type="checkbox" :value="group.id" class="accent-green-700"> {{ group.name }}
        </label>
      </fieldset>
      <div class="flex gap-2">
        <button class="btn btn-main" :disabled="form.processing">Добавить</button>
        <button type="button" class="btn btn-plain" @click="adding = false">Отмена</button>
      </div>
    </form>
  </Modal>

  <Modal v-model="renaming" title="Общее имя">
    <form class="space-y-4" @submit.prevent="saveName">
      <Field v-model="me.name" label="Имя" maxlength="60" autocomplete="off" autofocus required hint="Его видят в группах, где у тебя нет отдельной подписи. Подпись меняется на странице группы." :error="me.errors.name" />
      <div class="flex gap-2">
        <button class="btn btn-main" :disabled="me.processing">Сохранить</button>
        <button type="button" class="btn btn-plain" @click="renaming = false">Отмена</button>
      </div>
    </form>
  </Modal>

  <Modal :model-value="!!question" :title="question?.title ?? ''" @update:model-value="question = null">
    <p class="text-sm">{{ question.text }}</p>
    <div class="mt-5 flex gap-2">
      <button type="button" class="btn btn-main" @click="confirm">{{ question.button }}</button>
      <button type="button" class="btn btn-plain" @click="question = null">Отмена</button>
    </div>
  </Modal>
</template>
