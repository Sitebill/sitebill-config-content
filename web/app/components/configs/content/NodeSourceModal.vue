<script setup lang="ts">
import { CM_SAVE_NODE_SOURCE, CM_SECRET_NAMES } from '../../../graphql/content/documents'

// Источник, который собирают узлы: лента, карта сайта, страница, API или Telegram-канал.
const props = defineProps<{ source: { id: string; name: string; trust: string; adapter?: string | null; url?: string | null; fetch_interval_min?: number | null; max_items_per_run?: number | null; secret_ref?: string | null; secret_mode?: string | null } | null }>()
const emit = defineEmits<{ close: []; saved: [] }>()

const { t } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const ADAPTERS = ['rss', 'sitemap', 'html', 'api', 'telegram'] as const
const TRUSTS = ['unknown', 'official', 'media', 'social'] as const
const f = reactive({
  name: props.source?.name || '', adapter: props.source?.adapter || 'rss', url: props.source?.url || '', trust: props.source?.trust || 'media',
  every: String(props.source?.fetch_interval_min ?? 60), max: String(props.source?.max_items_per_run ?? 50),
  secret: props.source?.secret_ref || '', mode: props.source?.secret_mode || 'factory',
})
const secrets = ref<string[]>([])
const busy = ref(false)
const errors = ref<Record<string, string>>({})

// Список секретов видит только владелец; редактору он недоступен, и тогда поле выбора просто пустое.
onMounted(async () => { try { secrets.value = (await ws.query(CM_SECRET_NAMES)).contentSecrets.map((s: { name: string }) => s.name) } catch { secrets.value = [] } })

async function submit() {
  busy.value = true
  errors.value = {}
  const input = { name: f.name.trim(), adapter: f.adapter, url: f.url.trim(), trust: f.trust, fetch_interval_min: Number(f.every) || 60, max_items_per_run: Number(f.max) || 50, secret_ref: f.secret || null, secret_mode: f.mode }
  try {
    await ws.mutate(CM_SAVE_NODE_SOURCE, { id: props.source?.id ?? null, input })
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
  <ConfigsContentExpandableModal :title="props.source ? props.source.name : t('content.nsrc_add')" @close="emit('close')">
    <form class="space-y-4" @submit.prevent="submit">
      <UFormField :label="t('content.src_name')" required :error="errors.name"><UInput v-model="f.name" class="w-full" maxlength="120" /></UFormField>
      <div class="grid gap-3 sm:grid-cols-2">
        <UFormField :label="t('content.nsrc_adapter')" :error="errors.adapter">
          <select v-model="f.adapter" :class="CM_FIELD"><option v-for="k in ADAPTERS" :key="k" :value="k">{{ t('content.nsrc_adapter_' + k) }}</option></select>
        </UFormField>
        <UFormField :label="t('content.src_trust')">
          <select v-model="f.trust" :class="CM_FIELD"><option v-for="k in TRUSTS" :key="k" :value="k">{{ t('content.src_trust_' + k) }}</option></select>
        </UFormField>
      </div>
      <UFormField :label="t('content.nsrc_url')" required :error="errors.url"><UInput v-model="f.url" class="w-full" placeholder="https://example.com/feed.xml" /></UFormField>
      <div class="grid gap-3 sm:grid-cols-2">
        <UFormField :label="t('content.nsrc_every')" :hint="t('content.nsrc_every_hint')"><UInput v-model="f.every" class="w-full" type="number" min="5" /></UFormField>
        <UFormField :label="t('content.nsrc_max')"><UInput v-model="f.max" class="w-full" type="number" min="1" max="100" /></UFormField>
      </div>
      <div class="grid gap-3 sm:grid-cols-2">
        <UFormField :label="t('content.nsrc_secret')" :error="errors.secret_ref">
          <select v-model="f.secret" :class="CM_FIELD">
            <option value="">{{ t('content.nsrc_secret_none') }}</option>
            <option v-if="f.secret && !secrets.includes(f.secret)" :value="f.secret">{{ f.secret }}</option>
            <option v-for="n in secrets" :key="n" :value="n">{{ n }}</option>
          </select>
        </UFormField>
        <UFormField v-if="f.secret" :label="t('content.nsrc_secret_mode')">
          <select v-model="f.mode" :class="CM_FIELD"><option value="factory">{{ t('content.nsrc_mode_factory') }}</option><option value="node">{{ t('content.nsrc_mode_node') }}</option></select>
        </UFormField>
      </div>
      <div class="flex gap-2">
        <UButton type="submit" :loading="busy" :label="t('content.save')" />
        <UButton color="neutral" variant="outline" :label="t('content.cancel')" @click="emit('close')" />
      </div>
    </form>
  </ConfigsContentExpandableModal>
</template>
