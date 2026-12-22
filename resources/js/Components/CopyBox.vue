<script setup>
import { ref } from 'vue'

const props = defineProps({ text: { type: String, required: true } })
const box = ref(null)
const copied = ref(false)

async function copy() {
  try {
    await navigator.clipboard.writeText(props.text)
  } catch {
    // The clipboard API is unavailable on plain http
    getSelection().selectAllChildren(box.value)
    document.execCommand('copy')
  }
  copied.value = true
  setTimeout(() => (copied.value = false), 2000)
}
</script>

<template>
  <div class="rounded-lg bg-zinc-100 p-3 dark:bg-zinc-950">
    <code ref="box" class="block text-sm break-all">{{ text }}</code>
    <button type="button" class="btn btn-plain mt-3" @click="copy">{{ copied ? 'Скопировано' : 'Скопировать' }}</button>
  </div>
</template>
