<script setup>
import { usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import Field from './Field.vue'

// form: an Inertia form with "password" and "listed"
const props = defineProps({ form: { type: Object, required: true }, passwordRequired: Boolean })
const required = computed(() => props.passwordRequired || !usePage().props.open_groups)

// Without letters and digits that look alike: people read it to each other
const LETTERS = 'abcdefghjkmnpqrstuvwxyz23456789'
function invent() {
  const bytes = crypto.getRandomValues(new Uint32Array(20))
  props.form.password = Array.from(bytes, (n, i) => (i && i % 5 === 0 ? '-' : '') + LETTERS[n % LETTERS.length]).join('')
}
</script>

<template>
  <div>
    <Field
      v-model="form.password" label="Пароль" autocomplete="off" spellcheck="false" minlength="12" maxlength="200"
      :error="form.errors.password"
      :required="required"
      :hint="`От 12 символов. Его называют Клоду в чате, поэтому не бери пароль, который используешь где-то ещё.${required ? '' : ' Пусто: зайти сможет любой, кто зарегистрировался.'}`"
    />
    <button type="button" class="mt-1 text-sm underline" @click="invent">Придумать</button>
  </div>
  <label class="flex items-start gap-3" :class="{ 'opacity-50': !form.password && !required }">
    <input
      type="checkbox" class="mt-1 accent-green-700" :disabled="!form.password && !required"
      :checked="form.listed || (!form.password && !required)" @change="form.listed = $event.target.checked"
    >
    <span>
      <span class="text-sm font-medium">Показывать в списке групп</span>
      <span class="muted block">Название увидят все, кто зарегистрировался. Если выключить, о группе знают только её участники. Зайти можно, зная название и пароль.</span>
    </span>
  </label>
</template>
