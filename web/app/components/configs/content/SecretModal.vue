<script setup lang="ts">
import { CM_SAVE_SECRET } from '../../../graphql/content/documents'

// Новый секрет или замена значения. Значение обратно не показывается: пустое поле при правке оставляет прежнее.
const props = defineProps<{ secret: { id: string; name: string; type: string; note?: string | null; last4?: string | null } | null }>()
const emit = defineEmits<{ close: []; saved: [] }>()

const { t } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const TYPES = ['token', 'api_key', 'password', 'session'] as const
const f = reactive({ name: props.secret?.name || '', type: props.secret?.type || 'token', value: '', note: props.secret?.note || '' })
const busy = ref(false)
const errors = ref<Record<string, string>>({})

async function submit() {
  busy.value = true
  errors.value = {}
  try {
    await ws.mutate(CM_SAVE_SECRET, { input: { name: f.name.trim(), type: f.type, value: f.value || null, note: f.note || null } })
    toast.add({ title: t('content.saved'), color: 'success' })
    emit('saved')
    emit('close')
  } catch (e: any) {
    const validation = e?.graphQLErrors?.[0]?.extensions?.validation as Record<string, string[]> | undefined
    if (validation) errors.value = Object.fromEntries(Object.entries(validation).map(([k, v]) => [k.replace(/^input\./, ''), v[0] ?? '']))
    else toast.add({ title: ws.errorText(e), color: 'error' })
  } finally { busy.value = false }
}
</script>

<template>
  <ConfigsContentExpandableModal :title="props.secret ? props.secret.name : t('content.secret_add')" @close="emit('close')">
    <form class="space-y-4" @submit.prevent="submit">
      <UFormField :label="t('content.secret_name')" required :error="errors.name"><UInput v-model="f.name" class="w-full" maxlength="120" :disabled="!!props.secret" /></UFormField>
      <UFormField :label="t('content.secret_type')">
        <select v-model="f.type" :class="CM_FIELD"><option v-for="k in TYPES" :key="k" :value="k">{{ t('content.secret_type_' + k) }}</option></select>
      </UFormField>
      <UFormField :label="t('content.secret_value')" :error="errors.value" :hint="props.secret ? t('content.secret_value_keep', { v: props.secret.last4 || '' }) : undefined">
        <UInput v-model="f.value" class="w-full" type="password" autocomplete="new-password" />
      </UFormField>
      <UFormField :label="t('content.secret_note')"><UInput v-model="f.note" class="w-full" maxlength="200" /></UFormField>
      <p class="text-xs text-muted">{{ t('content.secret_hint') }}</p>
      <div class="flex gap-2">
        <UButton type="submit" :loading="busy" :label="t('content.save')" />
        <UButton color="neutral" variant="outline" :label="t('content.cancel')" @click="emit('close')" />
      </div>
    </form>
  </ConfigsContentExpandableModal>
</template>
