<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import Field from '../Components/Field.vue'

const form = useForm({ handle: '', code: '', password: '', password_confirmation: '' })
const submit = () => form.post('/recover', { onError: () => form.reset('password', 'password_confirmation') })
</script>

<template>
  <Head title="Новый пароль" />
  <main class="mx-auto flex min-h-dvh max-w-sm flex-col justify-center px-4 py-10">
    <h1 class="text-2xl font-semibold">Забыл пароль</h1>
    <p class="muted mt-1 mb-6">Нужен один из запасных кодов, которые панель показала после регистрации или в разделе «Безопасность».</p>
    <form class="card space-y-4 p-6" @submit.prevent="submit">
      <Field v-model="form.handle" label="Имя" name="username" autocomplete="username" autocapitalize="none" autofocus required :error="form.errors.handle" />
      <Field v-model="form.code" label="Запасной код" autocomplete="off" autocapitalize="none" spellcheck="false" required placeholder="abcd-efgh-2345" :error="form.errors.code" />
      <Field v-model="form.password" label="Новый пароль" type="password" name="password" autocomplete="new-password" required hint="Минимум 10 символов." :error="form.errors.password" />
      <Field v-model="form.password_confirmation" label="Ещё раз" type="password" autocomplete="new-password" required />
      <button class="btn btn-main w-full" :disabled="form.processing">Сохранить и войти</button>
    </form>
    <p class="muted mt-5 text-center">Кодов нет? Тогда новый пароль может дать только тот, кто держит этот сервер.</p>
    <p class="mt-5 text-center text-sm"><Link href="/login" class="underline">Вернуться ко входу</Link></p>
  </main>
</template>
