<script setup lang="ts">
// Ключ источника — показывается один раз — и памятка по подключению поставщика.
defineProps<{ secret: string }>()
const emit = defineEmits<{ close: [] }>()

const { t } = useI18n()
const toast = useToast()
const config = useRuntimeConfig()

// Приём идёт на хост API, а не сайта: поставщик не должен зависеть от домена витрины.
const base = computed(() => `${String(config.public.apiBase || (import.meta.client ? window.location.origin : '')).replace(/\/$/, '')}/api/v1/content/ingest`)
const sample = computed(() => `curl -X POST "${base.value}/items" \\\n  -H "Authorization: Bearer <KEY>" \\\n  -H "Content-Type: application/json" \\\n  --data @items.json`)

async function copy(text: string) {
  try { await navigator.clipboard.writeText(text); toast.add({ title: t('content.copied'), color: 'success' }) } catch { toast.add({ title: t('content.error'), color: 'error' }) }
}
</script>

<template>
  <div class="space-y-4">
    <div>
      <h4 class="mb-1 font-semibold text-highlighted">{{ t('content.src_key_title') }}</h4>
      <div class="flex items-center gap-2">
        <code class="min-w-0 flex-1 break-all rounded-lg border border-default bg-elevated/60 px-3 py-2 text-sm">{{ secret }}</code>
        <UButton icon="i-lucide-copy" color="neutral" variant="outline" :label="t('content.src_key_copy')" @click="copy(secret)" />
      </div>
      <p class="mt-2 text-xs text-warning">{{ t('content.src_key_warn') }}</p>
    </div>
    <div class="rounded-lg border border-default p-3 text-sm">
      <h4 class="mb-1 font-semibold text-highlighted">{{ t('content.src_howto_title') }}</h4>
      <p class="mb-2 text-muted">{{ t('content.src_howto_text') }}</p>
      <div class="mb-1 text-xs text-muted">{{ t('content.src_howto_url') }}</div>
      <code class="mb-3 block break-all rounded bg-elevated/60 px-2 py-1 text-xs">{{ base }}</code>
      <div class="mb-1 text-xs text-muted">{{ t('content.src_howto_curl') }}</div>
      <pre class="overflow-x-auto rounded bg-elevated/60 p-2 text-xs">{{ sample }}</pre>
    </div>
    <UButton :label="t('content.src_key_done')" @click="emit('close')" />
  </div>
</template>
