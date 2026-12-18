<script setup lang="ts">
import {
  CM_DELETE_NODE, CM_DELETE_SECRET, CM_NODE_COMMAND, CM_NODES, CM_REGENERATE_NODE_CODE, CM_REVOKE_NODE, CM_SAVE_COLLECTION_SETTINGS,
} from '../../../graphql/content/documents'

// «Узлы сбора»: контейнеры владельца, которые забирают материалы с сайтов, лент и API, секреты для них и личность сборщика.
// Всё это — дело владельца (content.team): секреты открывают чужие учётные записи. Проверку делает бэкенд.
definePageMeta({ layout: 'admin', middleware: ['auth'] })

interface NodeRow {
  id: string; name: string; status: string; enabled: boolean; version?: string | null; concurrency: number; adapters: string[]; capabilities: string[]
  labels: { key: string; value: string }[]; running: number; last_heartbeat_at?: string | null; fail_streak: number; cpu_pct?: number | null; mem_mb?: number | null; local_secrets: string[]
}
interface SecretRow { id: string; name: string; type: string; last4?: string | null; version: number; note?: string | null; rotated_at?: string | null; used_by: string[] }

const { t, locale } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()
const { confirmDialog } = useConfirmDialog()

const nodes = ref<NodeRow[]>([])
const secrets = ref<SecretRow[]>([])
const nodeEdit = ref<{ node: NodeRow | null } | null>(null)
const secretEdit = ref<{ secret: SecretRow | null } | null>(null)
const tgLogin = ref(false)
const tgNodes = computed(() => nodes.value.filter(n => ['online', 'degraded'].includes(n.status) && n.capabilities.includes('telegram')).map(n => ({ id: n.id, name: n.name })))
const codeFor = ref('')
const coll = reactive({ user_agent: '', bot_page: '', domain_min_interval_s: '5', retries: '3', timeout_s: '20', robots_ttl_s: '86400' })
const collBusy = ref(false)
const collErrors = ref<Record<string, string>>({})

async function load() {
  try {
    const r = await ws.query(CM_NODES)
    nodes.value = r.contentNodes
    secrets.value = r.contentSecrets
    const c = r.contentCollectionSettings
    Object.assign(coll, {
      user_agent: c.identity.user_agent || '', bot_page: c.identity.bot_page || '', domain_min_interval_s: String(c.politeness.domain_min_interval_s),
      retries: String(c.politeness.retries), timeout_s: String(c.politeness.timeout_s), robots_ttl_s: String(c.politeness.robots_ttl_s),
    })
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
onMounted(load)

function when(v?: string | null): string {
  if (!v) return ''
  const d = new Date(v.replace(' ', 'T') + 'Z')
  return Number.isNaN(d.getTime()) ? v : new Intl.DateTimeFormat(String(locale.value), { dateStyle: 'medium', timeStyle: 'short' }).format(d)
}
const STATUS_COLOR: Record<string, 'success' | 'warning' | 'error' | 'neutral' | 'info'> = {
  online: 'success', degraded: 'warning', offline: 'error', paused: 'neutral', draining: 'info', pending: 'info', revoked: 'neutral',
}

async function act(fn: () => Promise<unknown>, okKey: string | null = 'content.saved') {
  try {
    await fn()
    if (okKey) toast.add({ title: t(okKey), color: 'success' })
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
const command = (n: NodeRow, type: string) => act(() => ws.mutate(CM_NODE_COMMAND, { id: n.id, type }))
async function revoke(n: NodeRow) {
  if (!await confirmDialog({ title: t('content.node_revoke_confirm'), color: 'error' })) return
  await act(() => ws.mutate(CM_REVOKE_NODE, { id: n.id }))
}
async function removeNode(n: NodeRow) {
  if (!await confirmDialog({ title: t('content.node_delete_confirm'), color: 'error' })) return
  await act(() => ws.mutate(CM_DELETE_NODE, { id: n.id }), 'content.deleted')
}
async function regenerate(n: NodeRow) {
  try {
    codeFor.value = (await ws.mutate(CM_REGENERATE_NODE_CODE, { id: n.id })).contentRegenerateNodeCode.code
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
async function removeSecret(s: SecretRow) {
  if (!await confirmDialog({ title: t('content.secret_delete_confirm'), color: 'error' })) return
  await act(() => ws.mutate(CM_DELETE_SECRET, { id: s.id }), 'content.deleted')
}

async function saveCollector() {
  collBusy.value = true
  collErrors.value = {}
  try {
    await ws.mutate(CM_SAVE_COLLECTION_SETTINGS, { input: {
      user_agent: coll.user_agent.trim() || null, bot_page: coll.bot_page.trim() || null, domain_min_interval_s: Number(coll.domain_min_interval_s) || 5,
      retries: Number(coll.retries) || 0, timeout_s: Number(coll.timeout_s) || 20, robots_ttl_s: Number(coll.robots_ttl_s) || 86400,
    } })
    toast.add({ title: t('content.saved'), color: 'success' })
    await load()
  } catch (e: any) {
    const validation = e?.graphQLErrors?.[0]?.extensions?.validation as Record<string, string[]> | undefined
    if (validation) collErrors.value = Object.fromEntries(Object.entries(validation).map(([k, v]) => [k.replace(/^input\./, ''), v[0] ?? '']))
    else toast.add({ title: ws.errorText(e), color: 'error' })
  } finally { collBusy.value = false }
}
</script>

<template>
  <ConfigsContentFrame title-key="content.nav_nodes" no-select no-all always>
    <template #actions>
      <UButton v-if="ws.canTeam.value" icon="i-lucide-plus" :label="t('content.node_add')" @click="nodeEdit = { node: null }" />
    </template>

    <UCard v-if="!ws.canTeam.value"><p class="py-6 text-center text-muted">{{ t('content.nodes_owner_only') }}</p></UCard>
    <template v-else>
      <p class="max-w-3xl text-sm text-muted">{{ t('content.nodes_intro') }}</p>

      <UCard>
        <h3 class="mb-1 font-semibold text-highlighted">{{ t('content.coll_title') }}</h3>
        <p class="mb-3 text-sm text-muted">{{ t('content.coll_intro') }}</p>
        <UAlert v-if="!coll.user_agent" class="mb-3" color="warning" variant="subtle" icon="i-lucide-triangle-alert" :title="t('content.coll_missing')" />
        <form class="space-y-3" @submit.prevent="saveCollector">
          <div class="grid gap-3 sm:grid-cols-2">
            <UFormField :label="t('content.coll_ua')" :error="collErrors.user_agent"><UInput v-model="coll.user_agent" class="w-full" placeholder="Example-bot/1.0 (+https://example.org/bot)" /></UFormField>
            <UFormField :label="t('content.coll_bot_page')"><UInput v-model="coll.bot_page" class="w-full" placeholder="https://example.org/bot" /></UFormField>
          </div>
          <div class="grid gap-3 sm:grid-cols-4">
            <UFormField :label="t('content.coll_interval')"><UInput v-model="coll.domain_min_interval_s" class="w-full" type="number" min="1" /></UFormField>
            <UFormField :label="t('content.coll_retries')"><UInput v-model="coll.retries" class="w-full" type="number" min="0" max="10" /></UFormField>
            <UFormField :label="t('content.coll_timeout')"><UInput v-model="coll.timeout_s" class="w-full" type="number" min="5" max="120" /></UFormField>
            <UFormField :label="t('content.coll_robots_ttl')"><UInput v-model="coll.robots_ttl_s" class="w-full" type="number" min="60" /></UFormField>
          </div>
          <UButton type="submit" :loading="collBusy" :label="t('content.save')" />
        </form>
      </UCard>

      <h3 class="mt-2 text-sm font-semibold uppercase tracking-wide text-muted">{{ t('content.nodes_title') }}</h3>
      <UCard v-if="!nodes.length"><p class="py-8 text-center text-muted">{{ t('content.node_empty') }}</p></UCard>
      <UCard v-for="n in nodes" :key="n.id" :class="{ 'opacity-70': !n.enabled || n.status === 'revoked' }">
        <div class="flex flex-wrap items-start gap-3">
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
              <b class="text-base font-semibold text-highlighted">{{ n.name }}</b>
              <UBadge :color="STATUS_COLOR[n.status] || 'neutral'" variant="subtle" size="sm" :label="t('content.node_status_' + n.status)" />
              <UBadge v-if="!n.enabled" color="neutral" variant="outline" size="sm" :label="t('content.src_off')" />
              <UBadge v-for="l in n.labels" :key="l.key" color="neutral" variant="outline" size="sm" :label="`${l.key}=${l.value}`" />
            </div>
            <p class="mt-1 text-xs text-muted">
              <template v-if="n.status === 'pending'">{{ t('content.node_pending_hint') }}</template>
              <template v-else>
                {{ n.last_heartbeat_at ? t('content.node_heartbeat', { when: when(n.last_heartbeat_at) }) : t('content.node_never') }}
                · {{ t('content.node_running', { n: n.running, c: n.concurrency }) }}
                <template v-if="n.version"> · v{{ n.version }}</template>
                <template v-if="n.cpu_pct != null"> · CPU {{ n.cpu_pct }}%</template>
                <template v-if="n.mem_mb != null"> · {{ n.mem_mb }} MB</template>
              </template>
            </p>
            <p v-if="n.fail_streak" class="mt-1 text-xs text-warning">{{ t('content.node_fails', { n: n.fail_streak }) }}</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <template v-if="n.status === 'pending'">
              <UButton size="xs" color="neutral" variant="outline" icon="i-lucide-key-round" :label="t('content.node_regen')" @click="regenerate(n)" />
            </template>
            <template v-else-if="n.status !== 'revoked'">
              <UButton v-if="n.status === 'paused'" size="xs" color="neutral" variant="outline" icon="i-lucide-play" :label="t('content.node_resume')" @click="command(n, 'resume')" />
              <UButton v-else size="xs" color="neutral" variant="outline" icon="i-lucide-pause" :label="t('content.node_pause')" @click="command(n, 'pause')" />
              <UButton size="xs" color="neutral" variant="ghost" icon="i-lucide-refresh-cw" :label="t('content.node_reload')" @click="command(n, 'reload_config')" />
            </template>
            <UButton v-if="n.status !== 'revoked'" size="xs" color="neutral" variant="ghost" icon="i-lucide-pencil" :label="t('content.edit')" @click="nodeEdit = { node: n }" />
            <UButton v-if="n.status !== 'revoked' && n.status !== 'pending'" size="xs" color="error" variant="ghost" icon="i-lucide-ban" :label="t('content.node_revoke')" @click="revoke(n)" />
            <UButton v-if="n.status === 'revoked' || n.status === 'pending'" size="xs" color="error" variant="ghost" icon="i-lucide-trash-2" :aria-label="t('content.delete')" @click="removeNode(n)" />
          </div>
        </div>
      </UCard>

      <div class="mt-2 flex items-center gap-3">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-muted">{{ t('content.secrets_title') }}</h3>
        <UButton size="xs" icon="i-lucide-plus" color="neutral" variant="outline" :label="t('content.secret_add')" @click="secretEdit = { secret: null }" />
        <UButton size="xs" icon="i-lucide-send" color="neutral" variant="outline" :disabled="!tgNodes.length" :title="tgNodes.length ? undefined : t('content.tg_no_node')" :label="t('content.tg_connect')" @click="tgLogin = true" />
      </div>
      <p class="max-w-3xl text-sm text-muted">{{ t('content.secret_intro') }}</p>
      <UCard v-if="!secrets.length"><p class="py-6 text-center text-muted">{{ t('content.secret_empty') }}</p></UCard>
      <UCard v-for="s in secrets" :key="s.id">
        <div class="flex flex-wrap items-center gap-3">
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
              <b class="font-semibold text-highlighted">{{ s.name }}</b>
              <UBadge color="neutral" variant="outline" size="sm" :label="t('content.secret_type_' + s.type)" />
              <code class="text-xs text-muted">••••{{ s.last4 }}</code>
              <span class="text-xs text-muted">v{{ s.version }}<template v-if="s.rotated_at"> · {{ when(s.rotated_at) }}</template></span>
            </div>
            <p class="mt-1 text-xs text-muted">{{ s.used_by.length ? t('content.secret_used', { names: s.used_by.join(', ') }) : t('content.secret_unused') }}<template v-if="s.note"> · {{ s.note }}</template></p>
          </div>
          <UButton size="xs" color="neutral" variant="outline" icon="i-lucide-refresh-cw" :label="t('content.secret_replace')" @click="secretEdit = { secret: s }" />
          <UButton v-if="!s.used_by.length" size="xs" color="error" variant="ghost" icon="i-lucide-trash-2" :aria-label="t('content.delete')" @click="removeSecret(s)" />
        </div>
      </UCard>
    </template>

    <ConfigsContentNodeModal v-if="nodeEdit" :node="nodeEdit.node" @close="nodeEdit = null" @saved="load" />
    <ConfigsContentTelegramLoginModal v-if="tgLogin" :nodes="tgNodes" @close="tgLogin = false" @saved="load" />
    <ConfigsContentSecretModal v-if="secretEdit" :secret="secretEdit.secret" @close="secretEdit = null" @saved="load" />
    <ConfigsContentExpandableModal v-if="codeFor" :title="t('content.node_code_title')" @close="codeFor = ''">
      <ConfigsContentNodeCode :code="codeFor" @close="codeFor = ''" />
    </ConfigsContentExpandableModal>
  </ConfigsContentFrame>
</template>
