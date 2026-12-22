<script setup>
import { onMounted, ref, watch } from 'vue'

const open = defineModel({ type: Boolean, default: false })
defineProps({ title: { type: String, required: true } })
const dialog = ref(null)
const sync = () => (open.value ? dialog.value.showModal() : dialog.value.close())
onMounted(() => open.value && sync())
watch(open, sync)
</script>

<template>
  <dialog
    ref="dialog"
    :aria-label="title"
    class="card m-auto w-[calc(100%-2rem)] max-w-lg p-6 text-inherit shadow-xl backdrop:bg-black/50"
    @close="open = false"
    @click.self="open = false"
  >
    <template v-if="open">
      <h2 class="mb-4 text-lg font-semibold">{{ title }}</h2>
      <slot />
    </template>
  </dialog>
</template>
