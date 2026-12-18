<script setup lang="ts">
import { CM_DELIVER, CM_DELIVERIES, CM_DELIVERY_PREVIEW, CM_RETRACT_DELIVERY } from '../../../graphql/content/documents'

// Выдача публикации в назначения (docs/roadmap/CONTENT_PIPELINE.md §4 шаг 14): скрытой (черновик у получателя) или опубликованной,
// повтор не создаёт дубль, опубликованное можно снять. Опубликованной отправить можно только согласованную публикацию.
const props = defineProps<{ publicationId: number | string; status: string; projectId?: number | string | null }>()

interface Delivery { id: string; destination_id: string; destination_name: string; mode: string; status: string; external_ref?: string | null; error?: string | null; sent_at?: string | null; retracted_at?: string | null }
interface Dest { id: string; name: string; type: string; mode: string; active: boolean; project_id?: string | null }

const { t, locale } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const deliveries = ref<Delivery[]>([])
const dests = ref<Dest[]>([])
const pick = ref('')
const mode = ref('draft')
const busy = ref(false)
const preview = ref('')

const usable = computed(() => dests.value.filter(d => d.active && (!d.project_id || String(d.project_id) === String(props.projectId))))
const approved = computed(() => ['ready', 'published'].includes(props.status))
const when = (v?: string | null) => (v ? new Date(v).toLocaleString(locale.value) : '')

async function load() {
  try {
    const r = await ws.query(CM_DELIVERIES, { publication_id: props.publicationId })
    deliveries.value = r.contentDeliveries
    dests.value = r.contentDestinations
    if (!pick.value && usable.value.length) { pick.value = usable.value[0]!.id; mode.value = usable.value[0]!.mode }
  } catch { deliveries.value = [] }
}
onMounted(load)
watch(pick, (v) => { const d = dests.value.find(x => x.id === v); if (d) mode.value = d.mode === 'published' && !approved.value ? 'draft' : d.mode; preview.value = '' })

async function send() {
  busy.value = true
  try {
    await ws.mutate(CM_DELIVER, { publication_id: props.publicationId, destination_id: pick.value, mode: mode.value })
    toast.add({ title: t('content.dv_queued'), color: 'success' })
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) } finally { busy.value = false }
}
async function retract(d: Delivery) {
  try { await ws.mutate(CM_RETRACT_DELIVERY, { id: d.id }); await load() } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
async function show() {
  try {
    const p = (await ws.query(CM_DELIVERY_PREVIEW, { publication_id: props.publicationId, destination_id: pick.value, mode: mode.value })).contentDeliveryPreview
    preview.value = [p.method && p.url ? `${p.method} ${p.url}` : '', p.body].filter(Boolean).join('\n\n')
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
</script>

<template>
  <section v-if="ws.canApprove.value && (usable.length || deliveries.length)" class="space-y-2 rounded-md border border-default p-3">
    <h4 class="text-sm font-semibold">{{ t('content.dv_title') }}</h4>
    <ul v-if="deliveries.length" class="space-y-1 text-sm">
      <li v-for="d in deliveries" :key="d.id" class="flex flex-wrap items-center gap-2">
        <b>{{ d.destination_name }}</b>
        <UBadge :color="d.status === 'sent' ? 'success' : d.status.includes('failed') ? 'error' : 'neutral'" variant="subtle" size="sm" :label="t('content.dv_status_' + d.status)" />
        <span class="text-xs text-muted">{{ t('content.dv_mode_' + d.mode) }} · {{ when(d.sent_at) }}</span>
        <span v-if="d.error" class="text-xs text-error">{{ d.error }}</span>
        <UButton v-if="d.status === 'sent' || d.status === 'retract_failed'" size="xs" color="error" variant="outline" :label="t('content.dv_retract')" @click="retract(d)" />
      </li>
    </ul>
    <div v-if="usable.length" class="flex flex-wrap items-end gap-2">
      <select v-model="pick" :class="CM_FIELD" class="!w-auto"><option v-for="d in usable" :key="d.id" :value="d.id">{{ d.name }}</option></select>
      <select v-model="mode" :class="CM_FIELD" class="!w-auto">
        <option value="draft">{{ t('content.dv_mode_draft') }}</option>
        <option value="published" :disabled="!approved">{{ t('content.dv_mode_published') }}</option>
      </select>
      <UButton size="sm" :loading="busy" icon="i-lucide-send" :label="t('content.dv_send')" @click="send" />
      <UButton size="sm" color="neutral" variant="ghost" :label="t('content.dv_preview')" @click="show" />
    </div>
    <p v-if="!approved" class="text-xs text-muted">{{ t('content.dv_need_approval') }}</p>
    <pre v-if="preview" class="max-h-48 overflow-auto whitespace-pre-wrap rounded bg-elevated p-2 text-xs">{{ preview }}</pre>
  </section>
</template>
