<script setup lang="ts">
import { CM_REPORT_DELETE, CM_REPORT_LINK, CM_REPORT_SAVE, CM_REPORT_STATE, CM_REPORT_TEST } from '../../../graphql/content/documents'

// «Отчёты в Telegram» (docs/roadmap/CONTENT_PIPELINE.md §8): группа подключается кодом, который администратор группы
// отправляет боту командой /link; после этого каждый отобранный сюжет ведёт одно сообщение-трекер, правимое на месте.
interface Channel { id: string; bot_id: string; bot_username?: string | null; title?: string | null; project_id?: string | null; status: string; minimal: boolean; locale: string; last_error?: string | null; linked_at?: string | null }
interface Bot { id: string; name: string; username?: string | null }

const { t } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const bots = ref<Bot[]>([])
const channels = ref<Channel[]>([])
const loaded = ref(false)
const busy = ref(false)
const f = reactive({ bot: '', project: '', minimal: false, locale: 'ru' })
const link = ref<{ command: string; code: string } | null>(null)

async function load() {
  try {
    const r = await ws.query(CM_REPORT_STATE)
    bots.value = r.contentReportBots
    channels.value = r.contentReportChannels
    if (!f.bot && bots.value.length) f.bot = bots.value[0]!.id
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) } finally { loaded.value = true }
}
onMounted(load)

async function create() {
  busy.value = true
  try {
    const r = (await ws.mutate(CM_REPORT_LINK, { bot_id: f.bot, project_id: f.project || null, minimal: f.minimal, locale: f.locale })).contentReportLink
    link.value = { command: r.command, code: r.code }
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) } finally { busy.value = false }
}

async function act(fn: () => Promise<unknown>) {
  try { await fn(); await load() } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
const test = (c: Channel) => act(async () => {
  const r = (await ws.mutate(CM_REPORT_TEST, { id: c.id })).contentReportTest
  toast.add({ title: r.status === 'active' && !r.last_error ? t('content.rep_test_ok') : t('content.rep_test_fail'), color: r.last_error ? 'error' : 'success' })
})
const toggle = (c: Channel) => act(() => ws.mutate(CM_REPORT_SAVE, { id: c.id, input: { status: c.status === 'active' ? 'disabled' : 'active' } }))
const remove = (c: Channel) => act(() => ws.mutate(CM_REPORT_DELETE, { id: c.id }))
const projectName = (id?: string | null) => (id ? ws.projects.value.find(p => String(p.id) === String(id))?.name : '') || t('content.rep_all_projects')
async function copy(text: string) {
  try { await navigator.clipboard.writeText(text); toast.add({ title: t('content.rep_copied'), color: 'success' }) } catch { /* буфер недоступен — команду видно на экране */ }
}
</script>

<template>
  <UCard>
    <h3 class="mb-1 text-sm font-semibold uppercase tracking-wide text-muted">{{ t('content.rep_title') }}</h3>
    <p class="mb-3 max-w-3xl text-sm text-muted">{{ t('content.rep_intro') }}</p>

    <p v-if="loaded && !bots.length" class="text-sm text-muted">{{ t('content.rep_no_bots') }}</p>
    <template v-else-if="bots.length">
      <div class="grid gap-3 sm:grid-cols-4">
        <UFormField :label="t('content.rep_bot')">
          <select v-model="f.bot" :class="CM_FIELD"><option v-for="b in bots" :key="b.id" :value="b.id">{{ b.name }}{{ b.username ? ' @' + b.username : '' }}</option></select>
        </UFormField>
        <UFormField :label="t('content.rep_project')">
          <select v-model="f.project" :class="CM_FIELD"><option value="">{{ t('content.rep_all_projects') }}</option><option v-for="p in ws.projects.value" :key="p.id" :value="String(p.id)">{{ p.name }}</option></select>
        </UFormField>
        <UFormField :label="t('content.rep_locale')">
          <select v-model="f.locale" :class="CM_FIELD"><option v-for="l in ['ru', 'en', 'sr', 'tg']" :key="l" :value="l">{{ l }}</option></select>
        </UFormField>
        <label class="flex items-center gap-2 pt-6 text-sm"><input v-model="f.minimal" type="checkbox">{{ t('content.rep_minimal') }}</label>
      </div>
      <p class="mt-1 text-xs text-muted">{{ t('content.rep_minimal_hint') }}</p>
      <UButton class="mt-3" :loading="busy" icon="i-lucide-link" :label="t('content.rep_connect')" @click="create" />

      <div v-if="link" class="mt-3 rounded-md border border-default p-3 text-sm">
        <p>{{ t('content.rep_link_hint') }}</p>
        <div class="mt-2 flex flex-wrap items-center gap-2">
          <code class="rounded bg-elevated px-2 py-1">{{ link.command }}</code>
          <UButton size="xs" color="neutral" variant="outline" icon="i-lucide-copy" :label="t('content.rep_copy')" @click="copy(link.command)" />
        </div>
        <p class="mt-2 text-xs text-muted">{{ t('content.rep_link_expires') }}</p>
      </div>
    </template>

    <ul v-if="channels.length" class="mt-4 divide-y divide-default text-sm">
      <li v-for="c in channels" :key="c.id" class="flex flex-wrap items-center gap-2 py-2">
        <b>{{ c.title || t('content.rep_pending_title') }}</b>
        <UBadge :color="c.status === 'active' ? 'success' : c.status === 'disabled' ? 'error' : 'neutral'" variant="subtle" size="sm" :label="t('content.rep_status_' + c.status)" />
        <span class="text-muted">{{ projectName(c.project_id) }}<template v-if="c.bot_username"> · @{{ c.bot_username }}</template><template v-if="c.minimal"> · {{ t('content.rep_minimal_short') }}</template></span>
        <span v-if="c.last_error" class="text-xs text-error">{{ t('content.rep_last_error') }}: {{ c.last_error }}</span>
        <span class="ml-auto flex gap-1">
          <UButton v-if="c.status === 'active' || c.status === 'disabled'" size="xs" color="neutral" variant="outline" :label="t('content.rep_test')" @click="test(c)" />
          <UButton v-if="c.status === 'active' || c.status === 'disabled'" size="xs" color="neutral" variant="outline" :label="c.status === 'active' ? t('content.rep_off') : t('content.rep_on')" @click="toggle(c)" />
          <UButton size="xs" color="error" variant="ghost" icon="i-lucide-trash-2" :aria-label="t('content.rep_delete')" @click="remove(c)" />
        </span>
      </li>
    </ul>
  </UCard>
</template>
