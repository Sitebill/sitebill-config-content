<script setup lang="ts">
// Одноразовый код подключения узла и команда запуска контейнера. Образ и переменные — из настроек конфигурации.
defineProps<{ code: string }>()
const emit = defineEmits<{ close: [] }>()

const { t } = useI18n()
const toast = useToast()
const config = useRuntimeConfig()

// Узел звонит на хост API, а не витрины, как и поставщики.
const base = computed(() => String(config.public.apiBase || (import.meta.client ? window.location.origin : '')).replace(/\/$/, ''))
const run = computed(() => `docker run -d --restart unless-stopped --name content-node \\\n  -e FACTORY_URL="${base.value}" \\\n  -e ENROLL_CODE="<CODE>" \\\n  -v content-node-data:/data \\\n  sitebill/content-node:latest`)

async function copy(text: string) {
  try { await navigator.clipboard.writeText(text); toast.add({ title: t('content.copied'), color: 'success' }) } catch { toast.add({ title: t('content.error'), color: 'error' }) }
}
</script>

<template>
  <div class="space-y-4">
    <div>
      <div class="flex items-center gap-2">
        <code class="min-w-0 flex-1 rounded-lg border border-default bg-elevated/60 px-3 py-2 text-lg font-semibold tracking-widest">{{ code }}</code>
        <UButton icon="i-lucide-copy" color="neutral" variant="outline" :label="t('content.src_key_copy')" @click="copy(code)" />
      </div>
      <p class="mt-2 text-xs text-warning">{{ t('content.node_code_hint') }}</p>
    </div>
    <div class="rounded-lg border border-default p-3 text-sm">
      <p class="mb-2 text-muted">{{ t('content.node_code_docker') }}</p>
      <pre class="overflow-x-auto rounded bg-elevated/60 p-2 text-xs">{{ run }}</pre>
      <UButton class="mt-2" size="xs" color="neutral" variant="outline" icon="i-lucide-copy" :label="t('content.src_key_copy')" @click="copy(run.replace('<CODE>', code))" />
    </div>
    <UButton :label="t('content.src_key_done')" @click="emit('close')" />
  </div>
</template>
