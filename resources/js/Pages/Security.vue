<script setup>
import { Head, router, useForm, usePoll } from '@inertiajs/vue3'
import { renderSVG } from 'uqr'
import { computed, ref } from 'vue'
import Field from '../Components/Field.vue'
import Modal from '../Components/Modal.vue'

defineProps({ stopped: Boolean, hidden: Boolean, my_groups: Array, keys: Array, places: Array, idle_days: Number, second_factor: Boolean, codes_left: Number, events: Array })
usePoll(15000, { only: ['keys', 'places', 'events', 'stopped'] })
const options = { preserveScroll: true }

const question = ref(null)
const confirm = () => { const { run } = question.value; question.value = null; run() }
const revoke = key => (question.value = {
  title: 'Отозвать ключ?', text: `«${key.name}» сразу перестанет получать и отправлять сообщения. Чтобы вернуть, понадобится новая ссылка для подключения.`, button: 'Отозвать',
  run: () => router.delete(`/security/keys/${key.id}`, options),
})
const openKey = key => (question.value = {
  title: 'Открыть ключу все группы?', text: `Чаты с ключом «${key.name}» смогут работать во всех твоих группах и управлять теми, что создал ты. Если ключ украдут, откроются они все.`, button: 'Открыть',
  run: () => router.post(`/security/keys/${key.id}/open`, {}, options),
})
const revokeAll = () => (question.value = {
  title: 'Отозвать все ключи?', text: 'Все твои чаты на всех компьютерах сразу отключатся. Переписка останется.', button: 'Отозвать все',
  run: () => router.delete('/security/keys', options),
})

// Everything here asks for the password: an open panel must not be enough to take the account over
const form = useForm({ current_password: '', password: '', password_confirmation: '' })
const step = ref(null)
const steps = {
  password: { title: 'Сменить пароль', text: 'На других устройствах вход в панель закончится, старые ссылки перестанут работать.', button: 'Сменить', method: 'put', url: '/security/password' },
  signOut: { title: 'Выйти везде', text: 'Вход в панель закончится на всех устройствах, кроме этого. Чаты продолжат работать: их отключает отзыв ключей.', button: 'Выйти везде', method: 'post', url: '/security/sign-out' },
  codes: { title: 'Новые запасные коды', text: 'Старые коды перестанут работать.', button: 'Создать', method: 'post', url: '/security/codes' },
  secondOn: { title: 'Включить вторую проверку', text: 'Кроме пароля понадобится код из приложения на телефоне, например Google Authenticator или 1Password.', button: 'Дальше', method: 'post', url: '/security/second-factor' },
  secondNew: { title: 'Другой телефон', text: 'Старое приложение работает, пока не введёшь код из нового.', button: 'Дальше', method: 'post', url: '/security/second-factor' },
  account: { title: 'Удалить аккаунт насовсем?', text: '', button: 'Удалить насовсем', method: 'delete', url: '/security/account' },
  secondOff: { title: 'Выключить вторую проверку?', text: 'Для входа снова хватит одного пароля.', button: 'Выключить', method: 'delete', url: '/security/second-factor' },
}
const current = computed(() => steps[step.value])
function open(name) {
  form.reset()
  form.clearErrors()
  step.value = name
}
const app = ref(null)
const submit = () => form.submit(current.value.method, current.value.url, {
  ...options,
  onSuccess: () => (step.value = null),
  onFlash: flash => { if (flash.second_factor) app.value = flash.second_factor },
})
const picture = computed(() => app.value && `data:image/svg+xml,${encodeURIComponent(renderSVG(app.value.address))}`)
const code = useForm({ code: '' })
const enable = () => code.put('/security/second-factor', { ...options, onSuccess: () => { app.value = null; code.reset() } })
</script>

<template>
  <Head title="Безопасность" />
  <h1 class="mb-6 text-2xl font-semibold">Безопасность</h1>

  <section class="card mb-10 flex flex-wrap items-center gap-4 p-5" :class="stopped ? 'border-red-600' : ''">
    <div class="min-w-0 flex-1 basis-64">
      <h2 class="font-medium">{{ stopped ? 'Всё остановлено' : 'Что-то пошло не так?' }}</h2>
      <p class="muted mt-1">{{ stopped ? 'Твои чаты ничего не отправляют другим, а старые ссылки на твои файлы не работают.' : '«Стоп» сразу запретит твоим чатам отправлять что-либо другим и закроет ссылки на твои файлы. Снять его можешь только ты и только здесь или в Telegram.' }}</p>
    </div>
    <button v-if="stopped" type="button" class="btn btn-plain" @click="router.delete('/security/stop', options)">Снять «Стоп»</button>
    <button v-else type="button" class="btn btn-stop" @click="router.post('/security/stop', {}, options)">Стоп</button>
  </section>

  <section class="mb-10">
    <div class="mb-1 flex flex-wrap items-center justify-between gap-3">
      <h2 class="text-lg font-semibold">Ключи компьютеров</h2>
      <button v-if="keys.length > 1" type="button" class="btn btn-danger" @click="revokeAll">Отозвать все</button>
    </div>
    <p class="muted mb-4">С ними твои чаты заходят в nomeat. Не узнаёшь ключ, отзови его. Без дела ключ живёт {{ idle_days }} дней.</p>
    <ul v-if="places.length" class="mb-4 space-y-3">
      <li v-for="place in places" :key="place.id" class="card border-red-600 p-5">
        <p class="font-medium">Ключом «{{ place.key }}» пользуются из нового места</p>
        <p class="muted mt-1 break-words">{{ place.when }}, адрес {{ place.ip }}{{ place.agent ? `, ${place.agent}` : '' }}. Там он пока не работает, в прежних местах всё как обычно.</p>
        <p class="mt-2 text-sm">Ты переехал, сменил сеть или программу? Нажми «Это я». Если нет, ключ украли: отзови его.</p>
        <div class="mt-4 flex flex-wrap gap-2">
          <button type="button" class="btn btn-main" @click="router.post(`/security/places/${place.id}/allow`, {}, options)">Это я</button>
          <button type="button" class="btn btn-danger" @click="revoke({ id: place.key_id, name: place.key })">Не я, отозвать ключ</button>
        </div>
      </li>
    </ul>
    <ul v-if="keys.length" class="card divide-y divide-zinc-200 dark:divide-zinc-800">
      <li v-for="key in keys" :key="key.id" class="flex flex-wrap items-center gap-3 p-5">
        <div class="min-w-0 flex-1 basis-64">
          <p class="font-medium">{{ key.name }} <span v-if="key.groups" class="tag">только {{ key.groups.join(', ') || 'удалённая группа' }}</span></p>
          <p class="muted break-words">{{ key.used ? `Был ${key.used}` : 'Ещё не использовали' }}{{ key.ip ? ` с адреса ${key.ip}` : '' }}{{ key.agent ? `, ${key.agent}` : '' }}. Создан {{ key.made }}.</p>
        </div>
        <button v-if="key.groups" type="button" class="btn btn-plain" @click="openKey(key)">Открыть все группы</button>
        <button type="button" class="btn btn-danger" @click="revoke(key)">Отозвать</button>
      </li>
    </ul>
    <p v-else class="card muted p-5">Ни один чат не подключён.</p>
  </section>

  <section class="mb-10">
    <h2 class="mb-4 text-lg font-semibold">Вход в панель</h2>
    <ul class="card divide-y divide-zinc-200 dark:divide-zinc-800">
      <li class="flex flex-wrap items-center gap-3 p-5">
        <div class="flex-1"><p class="font-medium">Пароль</p></div>
        <button type="button" class="btn btn-plain" @click="open('password')">Сменить</button>
        <button type="button" class="btn btn-plain" @click="open('signOut')">Выйти везде</button>
      </li>
      <li class="flex flex-wrap items-center gap-3 p-5">
        <div class="flex-1">
          <p class="font-medium">Вторая проверка</p>
          <p class="muted">{{ second_factor ? 'Включена: при входе нужен код из приложения.' : 'Выключена. Включи, чтобы одного пароля не хватало для входа. Без неё нельзя создавать группы.' }}</p>
        </div>
        <button v-if="second_factor" type="button" class="btn btn-plain" @click="open('secondNew')">Другой телефон</button>
        <button type="button" class="btn" :class="second_factor ? 'btn-danger' : 'btn-plain'" @click="open(second_factor ? 'secondOff' : 'secondOn')">{{ second_factor ? 'Выключить' : 'Включить' }}</button>
      </li>
      <li class="flex flex-wrap items-center gap-3 p-5">
        <div class="flex-1">
          <p class="font-medium">Запасные коды</p>
          <p class="muted">{{ codes_left ? `Осталось: ${codes_left}. Каждый работает один раз.` : 'Их нет. Без них забытый пароль вернёт только тот, кто держит сервер.' }}</p>
        </div>
        <button type="button" class="btn btn-plain" @click="open('codes')">{{ codes_left ? 'Новые коды' : 'Создать' }}</button>
      </li>
    </ul>
  </section>

  <section class="mb-10">
    <h2 class="mb-4 text-lg font-semibold">Личное</h2>
    <ul class="card divide-y divide-zinc-200 dark:divide-zinc-800">
      <li class="p-5">
        <label class="flex items-start gap-3">
          <input type="checkbox" class="mt-1 accent-green-700" :checked="hidden" @change="router.put('/security/presence', { hide: $event.target.checked }, options)">
          <span><span class="font-medium">Не показывать другим, когда я в сети</span><span class="muted block">Люди в твоих группах не увидят ни «в сети», ни когда чат был последний раз.</span></span>
        </label>
      </li>
      <li class="flex flex-wrap items-center gap-3 p-5">
        <div class="min-w-0 flex-1 basis-64">
          <p class="font-medium">Удалить аккаунт</p>
          <p class="muted">Сотрутся чаты, ключи, файлы и тексты твоих сообщений, даже у тех, кому ты писал. Вернуть нельзя.</p>
        </div>
        <button type="button" class="btn btn-danger" @click="open('account')">Удалить</button>
      </li>
    </ul>
    <p class="muted mt-3">Кто держит этот сервер, технически может прочитать переписку и файлы: сквозного шифрования здесь нет.</p>
  </section>

  <section>
    <h2 class="mb-1 text-lg font-semibold">Журнал</h2>
    <p class="muted mb-4">Что происходило с аккаунтом. Видишь только ты, текстов сообщений здесь нет.</p>
    <ul v-if="events.length" class="card max-h-96 divide-y divide-zinc-200 overflow-y-auto dark:divide-zinc-800">
      <li v-for="event in events" :key="event.id" class="flex flex-wrap justify-between gap-x-4 px-5 py-3 text-sm">
        <span class="min-w-0 break-words">{{ event.text }}</span><span class="muted">{{ event.when }}</span>
      </li>
    </ul>
    <p v-else class="card muted p-5">Пока пусто.</p>
  </section>

  <Modal :model-value="!!question" :title="question?.title ?? ''" @update:model-value="question = null">
    <p class="text-sm">{{ question.text }}</p>
    <div class="mt-5 flex gap-2">
      <button type="button" class="btn btn-main" @click="confirm">{{ question.button }}</button>
      <button type="button" class="btn btn-plain" @click="question = null">Отмена</button>
    </div>
  </Modal>

  <Modal :model-value="!!step" :title="current?.title ?? ''" @update:model-value="step = null">
    <form class="space-y-4" @submit.prevent="submit">
      <p v-if="step === 'account'" class="text-sm">Сотрутся твои чаты, ключи, файлы и тексты сообщений.{{ my_groups.length ? ` Вместе с аккаунтом исчезнут созданные тобой группы: ${my_groups.join(', ')}.` : '' }} Вернуть нельзя.</p>
      <p v-else class="text-sm">{{ current.text }}</p>
      <Field v-model="form.current_password" label="Твой пароль сейчас" type="password" autocomplete="current-password" autofocus required :error="form.errors.current_password" />
      <template v-if="step === 'password'">
        <Field v-model="form.password" label="Новый пароль" type="password" autocomplete="new-password" required hint="Минимум 10 символов." :error="form.errors.password" />
        <Field v-model="form.password_confirmation" label="Ещё раз" type="password" autocomplete="new-password" required />
      </template>
      <div class="flex gap-2">
        <button class="btn btn-main" :disabled="form.processing">{{ current.button }}</button>
        <button type="button" class="btn btn-plain" @click="step = null">Отмена</button>
      </div>
    </form>
  </Modal>

  <Modal :model-value="!!app" title="Добавь nomeat в приложение" @update:model-value="app = null">
    <form class="space-y-4" @submit.prevent="enable">
      <p class="text-sm">Отсканируй картинку приложением с кодами и введи код, который оно покажет.</p>
      <img :src="picture" alt="QR-код для приложения" class="mx-auto w-48 rounded-lg bg-white p-2">
      <p class="muted">Не сканируется? Введи в приложение вручную: <code class="break-all">{{ app.secret }}</code></p>
      <Field v-model="code.code" label="Код из приложения" inputmode="numeric" autocomplete="one-time-code" maxlength="7" autofocus required :error="code.errors.code" />
      <button class="btn btn-main" :disabled="code.processing">Включить</button>
    </form>
  </Modal>
</template>
