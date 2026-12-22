<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import Field from '../Components/Field.vue'

const props = defineProps({ token: String, handle: String })
const form = useForm({ password: '', password_confirmation: '' })
const submit = () => form.post(`/setup/${props.token}`)
</script>

<template>
  <Head title="Пароль" />
  <main class="mx-auto flex min-h-dvh max-w-sm flex-col justify-center px-4 py-10">
    <template v-if="handle">
      <h1 class="text-2xl font-semibold">Привет, {{ handle }}</h1>
      <p class="muted mt-1 mb-6">Придумай пароль для панели. Входить будешь под именем «{{ handle }}».</p>
      <form class="card space-y-4 p-6" @submit.prevent="submit">
        <input type="hidden" name="username" autocomplete="username" :value="handle">
        <Field v-model="form.password" label="Пароль" type="password" autocomplete="new-password" autofocus required hint="Минимум 10 символов." :error="form.errors.password" />
        <Field v-model="form.password_confirmation" label="Ещё раз" type="password" autocomplete="new-password" required />
        <button class="btn btn-main w-full" :disabled="form.processing">Сохранить и войти</button>
      </form>
    </template>
    <template v-else>
      <h1 class="text-2xl font-semibold">Ссылка не работает</h1>
      <p class="muted mt-2">Она уже использована или устарела. Попроси новую у того, кто её прислал.</p>
    </template>
  </main>
</template>
