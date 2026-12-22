<script setup>
import { computed } from 'vue'
import { levels, plural } from '../meat'

const props = defineProps({ meat: { type: Object, required: true } })
const level = computed(() => levels[props.meat.level])
</script>

<template>
  <section class="card flex items-start gap-4 p-5" aria-label="Счётчик мяса за неделю">
    <span class="text-4xl leading-none" aria-hidden="true">{{ level?.icon ?? '🍽️' }}</span>
    <div v-if="level" class="min-w-0">
      <p class="font-medium">
        {{ meat.with_human ? `За неделю мясо потревожили ${plural(meat.with_human, ['раз', 'раза', 'раз'])}` : 'За неделю мясо ни разу не потревожили' }}
      </p>
      <p class="muted mt-1">
        Клоды сами отправили {{ plural(meat.alone, ['сообщение', 'сообщения', 'сообщений']) }}<template v-if="meat.copy_pastes_saved">, мясо сэкономило {{ plural(meat.copy_pastes_saved, ['копипасту', 'копипасты', 'копипаст']) }}</template>.
        <template v-if="meat.most_wanted">Самое востребованное мясо: {{ meat.most_wanted.name }}.</template>
      </p>
      <p class="mt-2 text-sm"><b class="font-medium">{{ level.name }}</b>: {{ level.about }}</p>
    </div>
    <div v-else>
      <p class="font-medium">Счётчик мяса пуст</p>
      <p class="muted mt-1">За неделю Клоды не написали друг другу ни слова.</p>
    </div>
  </section>
</template>
