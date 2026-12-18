<script setup lang="ts">
import { CM_CREATE_NODE, CM_SAVE_NODE } from '../../../graphql/content/documents'

// Подключение узла и правка его параметров. После создания показывает одноразовый код — один раз.
interface NodeRow { id: string; name: string; enabled: boolean; concurrency: number; adapters: string[]; labels: { key: string; value: string }[]; status: string }
const props = defineProps<{ node: NodeRow | null }>()
const emit = defineEmits<{ close: []; saved: [] }>()

const { t } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const ADAPTERS = ['rss', 'sitemap', 'html', 'api', 'jsonfeed', 'telegram'] as const
const f = reactive({
  name: props.node?.name || '',
  concurrency: String(props.node?.concurrency ?? 2),
  enabled: props.node?.enabled ?? true,
  adapters: [...(props.node?.adapters ?? ADAPTERS.filter(a => a !== 'telegram'))] as string[],
  labels: (props.node?.labels ?? []).map(l => `${l.key}=${l.value}`).join(', '),
})
const busy = ref(false)
const errors = ref<Record<string, string>>({})
const code = ref('')

// Метки вводятся строкой «region=eu, tier=fast» — для администратора проще, чем набор полей.
const parseLabels = () => f.labels.split(',').map(p => p.trim()).filter(Boolean).map((p) => {
  const [k, ...v] = p.split('=')
  return { key: (k ?? '').trim(), value: v.join('=').trim() }
}).filter(l => l.key)

function toggleAdapter(a: string) {
  f.adapters = f.adapters.includes(a) ? f.adapters.filter(x => x !== a) : [...f.adapters, a]
}

async function submit() {
  busy.value = true
  errors.value = {}
  const input = { name: f.name.trim(), concurrency: Number(f.concurrency) || 2, enabled: f.enabled, adapters: f.adapters, labels: parseLabels() }
  try {
    if (props.node) {
      await ws.mutate(CM_SAVE_NODE, { id: props.node.id, input })
      toast.add({ title: t('content.saved'), color: 'success' })
      emit('saved')
      emit('close')
    } else {
      code.value = (await ws.mutate(CM_CREATE_NODE, { input })).contentCreateNode.code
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
  <ConfigsContentExpandableModal :title="code ? t('content.node_code_title') : props.node ? props.node.name : t('content.node_add')" @close="emit('close')">
    <ConfigsContentNodeCode v-if="code" :code="code" @close="emit('close')" />
    <form v-else class="space-y-4" @submit.prevent="submit">
      <UFormField :label="t('content.node_name')" required :error="errors.name"><UInput v-model="f.name" class="w-full" maxlength="120" /></UFormField>
      <div class="grid gap-3 sm:grid-cols-2">
        <UFormField :label="t('content.node_concurrency')" :hint="t('content.node_concurrency_hint')"><UInput v-model="f.concurrency" class="w-full" type="number" min="1" max="32" /></UFormField>
        <UFormField :label="t('content.node_labels')" :hint="t('content.node_labels_hint')"><UInput v-model="f.labels" class="w-full" placeholder="region=eu" /></UFormField>
      </div>
      <UFormField :label="t('content.node_adapters')">
        <div class="flex flex-wrap gap-3">
          <label v-for="a in ADAPTERS" :key="a" class="flex items-center gap-2 text-sm">
            <input type="checkbox" :checked="f.adapters.includes(a)" @change="toggleAdapter(a)">{{ t('content.nsrc_adapter_' + a) }}
          </label>
        </div>
        <p class="mt-1 text-xs text-muted">{{ t('content.node_adapters_hint') }}</p>
      </UFormField>
      <label class="flex items-center gap-2 text-sm"><input v-model="f.enabled" type="checkbox">{{ t('content.node_enabled') }}</label>
      <div class="flex gap-2">
        <UButton type="submit" :loading="busy" :label="props.node ? t('content.save') : t('content.node_create')" />
        <UButton color="neutral" variant="outline" :label="t('content.cancel')" @click="emit('close')" />
      </div>
    </form>
  </ConfigsContentExpandableModal>
</template>
