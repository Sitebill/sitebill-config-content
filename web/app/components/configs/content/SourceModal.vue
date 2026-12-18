<script setup lang="ts">
import { CM_CREATE_SOURCE, CM_SAVE_SOURCE } from '../../../graphql/content/documents'

// Создание и правка источника. После создания показывает ключ доступа — один раз.
const props = defineProps<{ source: { id: string; name: string; trust: string; expected_interval_min?: number | null; channel: string } | null }>()
const emit = defineEmits<{ close: []; saved: [] }>()

const { t } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const TRUSTS = ['unknown', 'official', 'media', 'social'] as const
const f = reactive({
  name: props.source?.name === 'Ручной ввод' ? t('content.src_manual_name') : (props.source?.name || ''),
  trust: props.source?.trust || 'unknown',
  interval: props.source?.expected_interval_min ? String(props.source.expected_interval_min) : '',
})
const busy = ref(false)
const errors = ref<Record<string, string>>({})
const key = ref('')
const isManual = props.source?.channel === 'manual'

async function submit() {
  busy.value = true
  errors.value = {}
  const input: Record<string, unknown> = { trust: f.trust, expected_interval_min: f.interval ? Number(f.interval) : null }
  if (!isManual) input.name = f.name.trim()
  try {
    if (props.source) {
      await ws.mutate(CM_SAVE_SOURCE, { id: props.source.id, input })
      toast.add({ title: t('content.saved'), color: 'success' })
      emit('saved')
      emit('close')
    } else {
      const res = await ws.mutate(CM_CREATE_SOURCE, { input })
      key.value = res.contentCreateSource.key
      emit('saved')
    }
  } catch (e: any) {
    const validation = e?.graphQLErrors?.[0]?.extensions?.validation as Record<string, string[]> | undefined
    if (validation) errors.value = Object.fromEntries(Object.entries(validation).map(([k, v]) => [k.replace(/^input\./, ''), v[0] ?? '']))
    else toast.add({ title: ws.errorText(e), color: 'error' })
  } finally { busy.value = false }
}
</script>

<template>
  <ConfigsContentExpandableModal :title="key ? t('content.src_created') : props.source ? (isManual ? t('content.src_manual_name') : props.source.name) : t('content.src_add')" @close="emit('close')">
    <ConfigsContentSourceKey v-if="key" :secret="key" @close="emit('close')" />
    <form v-else class="space-y-4" @submit.prevent="submit">
      <UFormField v-if="!isManual" :label="t('content.src_name')" required :error="errors.name"><UInput v-model="f.name" class="w-full" maxlength="120" /></UFormField>
      <div class="grid gap-3 sm:grid-cols-2">
        <UFormField :label="t('content.src_trust')">
          <select v-model="f.trust" :class="CM_FIELD"><option v-for="k in TRUSTS" :key="k" :value="k">{{ t('content.src_trust_' + k) }}</option></select>
        </UFormField>
        <UFormField v-if="!isManual" :label="t('content.src_interval')" :hint="undefined">
          <UInput v-model="f.interval" class="w-full" type="number" min="1" max="100000" />
        </UFormField>
      </div>
      <p v-if="!isManual" class="text-xs text-muted">{{ t('content.src_interval_hint') }}</p>
      <div class="flex gap-2">
        <UButton type="submit" :loading="busy" :label="t('content.save')" />
        <UButton color="neutral" variant="outline" :label="t('content.cancel')" @click="emit('close')" />
      </div>
    </form>
  </ConfigsContentExpandableModal>
</template>
