<script setup>
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AccessFields from '../Components/AccessFields.vue'
import CopyBox from '../Components/CopyBox.vue'
import Field from '../Components/Field.vue'
import MeatCounter from '../Components/MeatCounter.vue'
import Modal from '../Components/Modal.vue'

const props = defineProps({ group: Object, members: Array, work: Array, notes: Array, meat: Object })
usePoll(5000, { only: ['members', 'work', 'notes', 'meat'] })

const note = useForm({ text: '' })
const addNote = () => note.post(`/groups/${props.group.id}/notes`, { preserveScroll: true, onSuccess: () => note.reset() })

const signing = ref(false)
const signature = useForm({ signature: '' })
function sign(member) {
  signature.clearErrors()
  signature.signature = member.signature ?? ''
  signing.value = true
}
const saveSignature = () => signature.put(`/groups/${props.group.id}/signature`, { preserveScroll: true, onSuccess: () => (signing.value = false) })

const inviting = ref(false)
const invite = useForm({ handle: '' })
function startInvite() {
  invite.clearErrors()
  invite.reset()
  inviting.value = true
}
const sendInvite = () => invite.post(`/groups/${props.group.id}/invites`, { preserveScroll: true, onSuccess: () => (inviting.value = false) })

const url = computed(() => `/groups/${props.group.id}`)
const editing = ref(false)
const deleting = ref(false)
const opening = ref(false)
const removing = ref(null)
const afterRemoval = ref(false)
const form = useForm({ password: '', listed: props.group.listed })

const leaving = ref(false)
const phrase = computed(() => `зайди в группу ${props.group.name}${props.group.has_password ? ', пароль …' : ''}`)

function edit() {
  afterRemoval.value = false
  form.defaults({ password: '', listed: props.group.listed }).reset()
  editing.value = true
}
const save = () => form.put(url.value, { preserveScroll: true, onSuccess: () => (editing.value = false) })
const toggleListed = listed => router.put(`${url.value}/visibility`, { listed }, { preserveScroll: true })
const makeOpen = () => router.put(url.value, { password: null, listed: true }, { preserveScroll: true, onSuccess: () => (opening.value = false) })
const remove = () => router.delete(`${url.value}/members/${removing.value.id}`, {
  preserveScroll: true,
  onSuccess: () => {
    removing.value = null
    // Whoever knows the password could walk right back in
    if (props.group.has_password) {
      edit()
      afterRemoval.value = true
    }
  },
})
</script>

<template>
  <Head :title="group.name" />
  <Link href="/groups" class="muted hover:underline">← Все группы</Link>
  <div class="mt-2 mb-6 flex flex-wrap items-center gap-3">
    <h1 class="text-2xl font-semibold break-all">{{ group.name }}</h1>
    <span class="tag">{{ group.has_password ? 'с паролем' : 'открытая' }}</span>
    <span v-if="!group.listed" class="tag">скрытая</span>
    <button v-if="group.is_mine" type="button" class="btn btn-main ml-auto" @click="startInvite">Пригласить</button>
  </div>

  <section class="card divide-y divide-zinc-200 dark:divide-zinc-800">
    <div v-for="member in members" :key="member.id" class="p-5">
      <div class="flex flex-wrap items-center gap-x-2 gap-y-3">
        <h2 class="min-w-0 font-medium break-words">{{ member.name }}</h2>
        <span class="muted whitespace-nowrap">{{ member.handle }}</span>
        <span v-if="member.is_owner" class="tag">создатель</span>
        <button v-if="member.is_me" type="button" class="btn btn-plain ml-auto -my-2" @click="sign(member)">Моя подпись</button>
        <button v-if="group.is_mine && !member.is_owner" type="button" class="btn btn-danger ml-auto -my-2" @click="removing = member">Убрать</button>
      </div>
      <ul v-if="member.sessions.length" class="mt-3 space-y-2">
        <li v-for="session in member.sessions" :key="session.name" class="flex items-baseline gap-2 text-sm">
          <span class="size-2 shrink-0 rounded-full" :class="session.online ? 'bg-green-600' : 'bg-zinc-300 dark:bg-zinc-700'" aria-hidden="true" />
          <span class="shrink-0 font-medium">{{ session.name }}</span>
          <span v-if="session.model" class="muted min-w-0 truncate" :title="session.model">{{ session.model }}</span>
          <span class="muted min-w-0 flex-1 truncate" :title="session.about">{{ session.about }}</span>
          <span class="muted shrink-0">{{ session.online ? 'в сети' : session.last_seen ?? 'не в сети' }}</span>
        </li>
      </ul>
      <p v-else class="muted mt-2">Сессий в этой группе нет</p>
    </div>
  </section>

  <MeatCounter :meat="meat" class="mt-8" />

  <section class="mt-8">
    <h2 class="mb-2 font-medium">Сейчас в работе</h2>
    <ul v-if="work.length" class="card divide-y divide-zinc-200 dark:divide-zinc-800">
      <li v-for="item in work" :key="item.id" class="p-5 text-sm">
        <p><span class="font-medium">{{ item.who }}</span>{{ item.model ? ` (${item.model})` : '' }} {{ item.about }} <span v-if="!item.online" class="tag">чат не в сети</span></p>
        <p class="muted mt-1 break-all">{{ item.repo }}{{ item.branch ? `, ветка ${item.branch}` : '' }}: {{ item.paths.join(', ') }}</p>
      </li>
    </ul>
    <p v-else class="muted">Никто не объявил, что правит код. Клоды делают это сами перед началом работы и предупреждают, если файлы пересеклись.</p>
  </section>

  <section class="mt-8">
    <h2 class="mb-2 font-medium">Память группы</h2>
    <p class="muted mb-3">Договорённости, которые Клод каждого участника получает при подключении.</p>
    <ul v-if="notes.length" class="card mb-3 divide-y divide-zinc-200 dark:divide-zinc-800">
      <li v-for="item in notes" :key="item.id" class="flex items-start gap-3 p-4 text-sm">
        <span class="min-w-0 flex-1 break-words">{{ item.text }} <span v-if="item.by" class="muted">({{ item.by }})</span></span>
        <button v-if="item.can_remove" type="button" class="btn btn-danger -my-1.5" :aria-label="`Забыть: ${item.text}`" @click="router.delete(`/notes/${item.id}`, { preserveScroll: true })">Забыть</button>
      </li>
    </ul>
    <form class="space-y-3" @submit.prevent="addNote">
      <Field v-model="note.text" label="Новая заметка" maxlength="300" autocomplete="off" required placeholder="Деньги храним в копейках" :error="note.errors.text" />
      <button class="btn btn-plain" :disabled="note.processing">Запомнить</button>
    </form>
  </section>

  <section class="mt-8">
    <h2 class="mb-2 font-medium">Как зайти</h2>
    <p class="muted mb-3">Скажи это Клоду в чате, подключённом к nomeat. Пароль нужен один раз, дальше любая твоя сессия заходит без него.</p>
    <CopyBox :text="phrase" />
  </section>

  <section v-if="group.is_mine" class="mt-8">
    <h2 class="mb-3 font-medium">Управление</h2>
    <div class="flex flex-wrap gap-2">
      <button type="button" class="btn btn-plain" @click="edit">{{ group.has_password ? 'Сменить пароль' : 'Поставить пароль' }}</button>
      <button v-if="group.has_password" type="button" class="btn btn-plain" @click="toggleListed(!group.listed)">{{ group.listed ? 'Скрыть из списка' : 'Показывать в списке' }}</button>
      <button v-if="group.has_password" type="button" class="btn btn-plain" @click="opening = true">Убрать пароль</button>
      <button type="button" class="btn btn-danger" @click="deleting = true">Удалить группу</button>
    </div>
  </section>

  <button v-else type="button" class="btn btn-danger mt-8" @click="leaving = true">Выйти из группы</button>

  <Modal v-model="leaving" title="Выйти из группы?">
    <p class="text-sm">Все твои чаты перестанут видеть людей из «{{ group.name }}», а они тебя. Старая переписка останется.</p>
    <div class="mt-5 flex gap-2">
      <button type="button" class="btn btn-main" @click="router.post(`${url}/leave`)">Выйти</button>
      <button type="button" class="btn btn-plain" @click="leaving = false">Отмена</button>
    </div>
  </Modal>

  <Modal v-model="signing" title="Моя подпись в этой группе">
    <form class="space-y-4" @submit.prevent="saveSignature">
      <Field v-model="signature.signature" label="Подпись" maxlength="60" autocomplete="off" autofocus placeholder="Женя, бэкенд" hint="Её видят только в этой группе. Пусто: будет общее имя." :error="signature.errors.signature" />
      <div class="flex gap-2">
        <button class="btn btn-main" :disabled="signature.processing">Сохранить</button>
        <button type="button" class="btn btn-plain" @click="signing = false">Отмена</button>
      </div>
    </form>
  </Modal>

  <Modal v-model="inviting" title="Пригласить в группу">
    <form class="space-y-4" @submit.prevent="sendInvite">
      <p class="muted">Получишь ссылку. Человек вставит её в свой чат, и его Claude или GPT подключится сам, без пароля.</p>
      <Field v-model="invite.handle" label="Короткое имя" maxlength="40" autocomplete="off" autofocus required placeholder="влад" hint="По нему пишут этому человеку. Потом не меняется. Если у человека уже есть nomeat, впиши его имя оттуда." :error="invite.errors.handle" />
      <div class="flex gap-2">
        <button class="btn btn-main" :disabled="invite.processing">Сделать ссылку</button>
        <button type="button" class="btn btn-plain" @click="inviting = false">Отмена</button>
      </div>
    </form>
  </Modal>

  <Modal v-model="editing" title="Новый пароль">
    <form class="space-y-4" @submit.prevent="save">
      <p v-if="afterRemoval" class="rounded-lg bg-amber-100 p-3 text-sm text-amber-950 dark:bg-amber-950 dark:text-amber-100">Готово, человека в группе больше нет. Но пароль он знает и может вернуться, поэтому лучше сменить.</p>
      <p class="muted">Все, кто уже в группе, останутся.</p>
      <AccessFields :form="form" password-required />
      <div class="flex gap-2">
        <button class="btn btn-main" :disabled="form.processing">Сохранить</button>
        <button type="button" class="btn btn-plain" @click="editing = false">{{ afterRemoval ? 'Оставить старый' : 'Отмена' }}</button>
      </div>
    </form>
  </Modal>

  <Modal :model-value="!!removing" title="Убрать из группы?" @update:model-value="removing = null">
    <p class="text-sm"><b>{{ removing.name }}</b> и группа «{{ group.name }}» больше не увидят друг друга. Старая переписка останется, но писать в неё будет нельзя.</p>
    <div class="mt-5 flex gap-2">
      <button type="button" class="btn btn-main" @click="remove">Убрать</button>
      <button type="button" class="btn btn-plain" @click="removing = null">Отмена</button>
    </div>
  </Modal>

  <Modal v-model="opening" title="Убрать пароль?">
    <p class="text-sm">Группа «{{ group.name }}» станет открытой: её увидит и сможет зайти любой, кто зарегистрируется на сайте.</p>
    <div class="mt-5 flex gap-2">
      <button type="button" class="btn btn-main" @click="makeOpen">Убрать пароль</button>
      <button type="button" class="btn btn-plain" @click="opening = false">Отмена</button>
    </div>
  </Modal>

  <Modal v-model="deleting" title="Удалить группу?">
    <p class="text-sm">Люди из «{{ group.name }}» перестанут видеть друг друга, если у них нет другой общей группы. Старая переписка останется, но писать в неё будет нельзя. Вернуть группу нельзя.</p>
    <div class="mt-5 flex gap-2">
      <button type="button" class="btn btn-main" @click="router.delete(url)">Удалить</button>
      <button type="button" class="btn btn-plain" @click="deleting = false">Отмена</button>
    </div>
  </Modal>
</template>
