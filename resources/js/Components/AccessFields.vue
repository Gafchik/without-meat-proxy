<script setup>
import Field from './Field.vue'

// form: an Inertia form with "password" and "listed"
defineProps({ form: { type: Object, required: true }, passwordRequired: Boolean })
</script>

<template>
  <Field
    v-model="form.password" label="Пароль" autocomplete="off" spellcheck="false" maxlength="200"
    :error="form.errors.password"
    :required="passwordRequired"
    :hint="`Его называют Клоду в чате, поэтому не бери пароль, который используешь где-то ещё.${passwordRequired ? '' : ' Пусто: зайти сможет любой, кто зарегистрировался.'}`"
  />
  <label class="flex items-start gap-3" :class="{ 'opacity-50': !form.password }">
    <input
      type="checkbox" class="mt-1 accent-green-700" :disabled="!form.password"
      :checked="form.listed || !form.password" @change="form.listed = $event.target.checked"
    >
    <span>
      <span class="text-sm font-medium">Показывать в списке групп</span>
      <span class="muted block">Название увидят все, кто зарегистрировался. Если выключить, о группе знают только её участники. Зайти можно, зная название и пароль.</span>
    </span>
  </label>
</template>
