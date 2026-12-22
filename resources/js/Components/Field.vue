<script setup>
import { useId } from 'vue'

defineOptions({ inheritAttrs: false })
defineProps({ label: String, hint: String, error: String })
const value = defineModel({ type: String, default: '' })
const id = useId()
</script>

<template>
  <div>
    <label :for="id" class="mb-1 block text-sm font-medium">{{ label }}</label>
    <input
      :id="id" v-model="value" class="input" v-bind="$attrs"
      :aria-invalid="!!error" :aria-describedby="error || hint ? `${id}-note` : undefined"
    >
    <p v-if="error" :id="`${id}-note`" class="mt-1 text-sm text-red-700 dark:text-red-400">{{ error }}</p>
    <p v-else-if="hint" :id="`${id}-note`" class="muted mt-1">{{ hint }}</p>
  </div>
</template>
