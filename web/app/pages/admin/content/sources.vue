<script setup lang="ts">
import { CM_DELETE_SOURCE, CM_RESUME_SOURCE, CM_ROTATE_SOURCE_KEY, CM_RUN_SOURCE_NOW, CM_SAVE_SOURCE, CM_SET_SOURCE_MODE, CM_SOURCES } from '../../../graphql/content/documents'

// «Источники материалов»: кто присылает материалы во «Входящие». Права: content.manage, проверку делает бэкенд.
definePageMeta({ layout: 'admin', middleware: ['auth'] })

interface Source {
  id: string; name: string; channel: string; trust: string; mode: string; active: boolean; default_project_id?: number | null
  expected_interval_min?: number | null; last_item_at?: string | null; key_prefix?: string | null; items_total: number; items_today: number; silent: boolean
  adapter?: string | null; url?: string | null; fetch_interval_min?: number | null; max_items_per_run?: number | null; secret_ref?: string | null; secret_mode?: string | null
  paused_reason?: string | null; next_run_at?: string | null
}

const { t, locale } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()
const { confirmDialog } = useConfirmDialog()

const sources = ref<Source[]>([])
const editing = ref<{ source: Source | null } | null>(null)
const editingNode = ref<{ source: Source | null } | null>(null)
const rotated = ref('')

async function load() {
  try { sources.value = (await ws.query(CM_SOURCES)).contentSources } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
onMounted(load)

function when(v?: string | null): string {
  if (!v) return ''
  const d = new Date(v.replace(' ', 'T') + 'Z')
  return Number.isNaN(d.getTime()) ? v : new Intl.DateTimeFormat(String(locale.value), { dateStyle: 'medium', timeStyle: 'short' }).format(d)
}
const nameOf = (s: Source) => s.channel === 'manual' ? t('content.src_manual_name') : s.name

async function act(fn: () => Promise<unknown>, okKey: string | null = 'content.saved') {
  try {
    await fn()
    if (okKey) toast.add({ title: t(okKey), color: 'success' })
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}

async function toggleMode(s: Source) {
  if (s.mode === 'test' && !await confirmDialog({ title: t('content.src_to_live_confirm') })) return
  await act(() => ws.mutate(CM_SET_SOURCE_MODE, { id: s.id, mode: s.mode === 'test' ? 'live' : 'test' }))
}
const toggleActive = (s: Source) => act(() => ws.mutate(CM_SAVE_SOURCE, { id: s.id, input: { active: !s.active } }))

const runNow = (s: Source) => act(() => ws.mutate(CM_RUN_SOURCE_NOW, { id: s.id }), 'content.src_run_queued')
const resume = (s: Source) => act(() => ws.mutate(CM_RESUME_SOURCE, { id: s.id }))

async function rotate(s: Source) {
  if (!await confirmDialog({ title: t('content.src_rotate_confirm'), color: 'error' })) return
  try {
    rotated.value = (await ws.mutate(CM_ROTATE_SOURCE_KEY, { id: s.id })).contentRotateSourceKey.key
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
async function remove(s: Source) {
  if (!await confirmDialog({ title: t('content.src_delete_confirm'), color: 'error' })) return
  await act(() => ws.mutate(CM_DELETE_SOURCE, { id: s.id }), 'content.deleted')
}
</script>

<template>
  <ConfigsContentFrame title-key="content.nav_sources" no-select no-all always>
    <template #actions>
      <UButton v-if="ws.canManage.value" icon="i-lucide-plus" :label="t('content.src_add')" @click="editing = { source: null }" />
      <UButton v-if="ws.canManage.value" icon="i-lucide-radar" color="neutral" variant="outline" :label="t('content.nsrc_add')" @click="editingNode = { source: null }" />
    </template>

    <UCard v-if="!ws.canManage.value"><p class="py-6 text-center text-muted">{{ t('content.denied') }}</p></UCard>
    <template v-else>
      <p class="max-w-3xl text-sm text-muted">{{ t('content.src_intro') }}</p>
      <UCard v-if="!sources.length"><p class="py-8 text-center text-muted">{{ t('content.src_empty') }}</p></UCard>

      <UCard v-for="s in sources" :key="s.id" :class="{ 'opacity-70': !s.active }">
        <div class="flex flex-wrap items-start gap-3">
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
              <b class="text-base font-semibold text-highlighted">{{ nameOf(s) }}</b>
              <UBadge :color="s.mode === 'live' ? 'success' : 'warning'" variant="subtle" size="sm" :label="t('content.src_mode_' + s.mode)" />
              <UBadge v-if="!s.active" color="neutral" variant="subtle" size="sm" :label="t('content.src_off')" />
              <UBadge v-if="s.silent" color="warning" variant="solid" size="sm" icon="i-lucide-triangle-alert" :label="t('content.src_silent')" />
              <UBadge color="neutral" variant="outline" size="sm" :label="t('content.src_trust_' + s.trust)" />
            </div>
            <p v-if="s.channel === 'manual'" class="mt-1 text-sm text-muted">{{ t('content.src_manual_hint') }}</p>
            <p v-if="s.channel === 'node'" class="mt-1 break-all text-sm text-muted">{{ t('content.nsrc_adapter_' + s.adapter) }} · {{ s.url }}</p>
            <p v-if="s.paused_reason" class="mt-1 text-sm text-warning">{{ t('content.nsrc_paused_' + s.paused_reason) }}</p>
            <p v-else-if="s.channel === 'node' && s.next_run_at" class="mt-1 text-xs text-muted">{{ t('content.nsrc_next', { when: when(s.next_run_at) }) }}</p>
            <p class="mt-1 text-xs text-muted">
              {{ s.last_item_at ? t('content.src_last', { when: when(s.last_item_at) }) : t('content.src_never') }}
              · {{ t('content.src_today', { n: s.items_today }) }} · {{ t('content.src_total', { n: s.items_total }) }}
              <template v-if="s.key_prefix"> · <code>{{ s.key_prefix }}…</code></template>
            </p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <UButton v-if="s.channel !== 'manual'" size="xs" color="neutral" variant="outline" :label="s.mode === 'test' ? t('content.src_to_live') : t('content.src_to_test')" @click="toggleMode(s)" />
            <UButton size="xs" color="neutral" variant="ghost" icon="i-lucide-pencil" :label="t('content.edit')" @click="s.channel === 'node' ? editingNode = { source: s } : editing = { source: s }" />
            <template v-if="s.channel === 'node'">
              <UButton v-if="s.paused_reason" size="xs" color="warning" variant="outline" icon="i-lucide-play" :label="t('content.nsrc_resume')" @click="resume(s)" />
              <UButton v-else-if="s.active" size="xs" color="neutral" variant="ghost" icon="i-lucide-zap" :label="t('content.nsrc_run_now')" @click="runNow(s)" />
              <UButton size="xs" color="neutral" variant="ghost" :icon="s.active ? 'i-lucide-pause' : 'i-lucide-play'" :label="s.active ? t('content.src_disable') : t('content.src_enable')" @click="toggleActive(s)" />
              <UButton v-if="!s.items_total" size="xs" color="error" variant="ghost" icon="i-lucide-trash-2" :aria-label="t('content.delete')" @click="remove(s)" />
            </template>
            <template v-if="s.channel === 'api'">
              <UButton size="xs" color="neutral" variant="ghost" icon="i-lucide-key-round" :label="t('content.src_rotate')" @click="rotate(s)" />
              <UButton size="xs" color="neutral" variant="ghost" :icon="s.active ? 'i-lucide-pause' : 'i-lucide-play'" :label="s.active ? t('content.src_disable') : t('content.src_enable')" @click="toggleActive(s)" />
              <UButton v-if="!s.items_total" size="xs" color="error" variant="ghost" icon="i-lucide-trash-2" :aria-label="t('content.delete')" @click="remove(s)" />
            </template>
          </div>
        </div>
      </UCard>
    </template>

    <ConfigsContentNodeSourceModal v-if="editingNode" :source="editingNode.source" @close="editingNode = null" @saved="load" />
    <ConfigsContentSourceModal v-if="editing" :source="editing.source" @close="editing = null" @saved="load" />
    <ConfigsContentExpandableModal v-if="rotated" :title="t('content.src_key_title')" @close="rotated = ''">
      <ConfigsContentSourceKey :secret="rotated" @close="rotated = ''" />
    </ConfigsContentExpandableModal>
  </ConfigsContentFrame>
</template>
