<script setup lang="ts">
import { CM_ADD_MANUAL_ITEM } from '../../../graphql/content/documents'

// Ручное добавление материала во «Входящие». Проходит те же проверки на бэкенде, что и приём от поставщика.
const emit = defineEmits<{ close: []; added: [] }>()

const { t } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const KINDS = ['note', 'article', 'post', 'document'] as const
const f = reactive({ title: '', text: '', url: '', origin_name: '', kind: 'note' as string })
const busy = ref(false)
const errors = ref<Record<string, string>>({})

async function submit() {
  if (!f.text.trim()) { errors.value = { text: t('content.error') }; return }
  busy.value = true
  errors.value = {}
  try {
    await ws.mutate(CM_ADD_MANUAL_ITEM, {
      input: { title: f.title.trim() || null, text: f.text, url: f.url.trim() || null, origin_name: f.origin_name.trim() || null, kind: f.kind },
    })
    toast.add({ title: t('content.manual_added'), color: 'success' })
    emit('added')
    emit('close')
  } catch (e: any) {
    // Ошибки полей бэкенд отдаёт по именам полей input; показываем под нужным полем, остальное — тостом.
    const validation = e?.graphQLErrors?.[0]?.extensions?.validation as Record<string, string[]> | undefined
    if (validation) {
      errors.value = Object.fromEntries(Object.entries(validation).map(([k, v]) => [k.replace(/^input\./, ''), v[0] ?? '']))
    } else {
      toast.add({ title: ws.errorText(e), color: 'error' })
    }
  } finally { busy.value = false }
}
</script>

<template>
  <ConfigsContentExpandableModal :title="t('content.manual_title')" @close="emit('close')">
    <form class="space-y-4" @submit.prevent="submit">
      <p class="text-sm text-muted">{{ t('content.manual_hint') }}</p>
      <UFormField :label="t('content.manual_title_f')" :error="errors.title"><UInput v-model="f.title" class="w-full" maxlength="500" /></UFormField>
      <UFormField :label="t('content.manual_text_f')" required :error="errors.text">
        <textarea v-model="f.text" rows="9" maxlength="100000" :class="CM_FIELD" class="!h-auto py-2" />
      </UFormField>
      <div class="grid gap-3 sm:grid-cols-2">
        <UFormField :label="t('content.manual_url_f')" :error="errors.url"><UInput v-model="f.url" class="w-full" type="url" placeholder="https://" /></UFormField>
        <UFormField :label="t('content.manual_origin_f')" :error="errors.origin_name"><UInput v-model="f.origin_name" class="w-full" maxlength="200" /></UFormField>
      </div>
      <UFormField :label="t('content.manual_kind_f')">
        <select v-model="f.kind" :class="CM_FIELD" class="!w-auto min-w-44"><option v-for="k in KINDS" :key="k" :value="k">{{ t('content.item_kind_' + k) }}</option></select>
      </UFormField>
      <div class="flex gap-2">
        <UButton type="submit" :loading="busy" :label="t('content.manual_title')" icon="i-lucide-plus" />
        <UButton color="neutral" variant="outline" :label="t('content.cancel')" @click="emit('close')" />
      </div>
    </form>
  </ConfigsContentExpandableModal>
</template>
