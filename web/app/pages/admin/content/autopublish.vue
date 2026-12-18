<script setup lang="ts">
import { CM_DECISIONS, CM_POLICY, CM_POLICY_RESTORE, CM_POLICY_SAVE } from '../../../graphql/content/documents'

// «Автопубликация» (docs/roadmap/CONTENT_PIPELINE.md §7): готовность, настройки с версиями, журнал решений системы.
// Публикации без человека здесь пока нет: режим «наблюдение» только записывает, что система сделала бы сама.
definePageMeta({ layout: 'admin', middleware: ['auth'] })

interface Param { key: string; group: string; type: string; value: string; default: string; min?: number | null; max?: number | null; options: string[]; source: string }
interface Policy { version: number; params: Param[]; versions: { version: number; reason?: string | null; created_at?: string | null }[] }
interface Check { key: string; value: number | null; target: number; ok: boolean; direction: string }
interface Decision { id: string; title: string; mode: string; decision: string; verdict: number; reasons: string[]; policy_version: number; attempts: number; human_action?: string | null; created_at?: string | null }

const { t, locale } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const scope = ref('')
const tab = ref<'readiness' | 'settings' | 'decisions' | 'versions'>('readiness')
const policy = ref<Policy | null>(null)
const readiness = ref<{ ready: boolean; count: number; window: number; checks: Check[] } | null>(null)
const decisions = ref<Decision[]>([])
const edit = reactive<Record<string, string | string[]>>({})
const reason = ref('')
const busy = ref(false)

const GROUPS = ['mode', 'decision', 'schedule', 'readiness']
const pid = () => (scope.value ? scope.value : null)
const when = (v?: string | null) => (v ? new Date(v).toLocaleString(locale.value) : '')
const pct = (v: number | null) => (v === null ? '—' : String(Math.round(v * 1000) / 10) + '%')
const isShare = (k: string) => ['as_is', 'edit_ratio', 'agreement', 'first_try'].includes(k)
const num = (v: number | null, k: string) => (isShare(k) ? pct(v) : v === null ? '—' : String(v))

function fill(p: Policy) {
  policy.value = p
  for (const x of p.params) {
    const v = JSON.parse(x.value)
    edit[x.key] = x.type === 'list' ? (v as string[]).join('\n') : x.type === 'set' ? [...(v as string[])] : String(v)
  }
}

async function load() {
  try {
    const r = await ws.query(CM_POLICY, { p: pid() })
    fill(r.contentPolicy)
    readiness.value = r.contentAutopublishReadiness
    decisions.value = (await ws.query(CM_DECISIONS, { p: pid() })).contentPublishDecisions
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
onMounted(load)
watch(scope, load)

function typed(x: Param) {
  const v = edit[x.key]
  if (x.type === 'int') return Number(v)
  if (x.type === 'float') return Number(String(v).replace(',', '.'))
  if (x.type === 'list') return String(v).split(/[\n,;]+/).map(s => s.trim()).filter(Boolean)
  return v
}

async function save() {
  if (!policy.value) return
  const changes: Record<string, unknown> = {}
  for (const x of policy.value.params) {
    if (JSON.stringify(typed(x)) !== x.value) changes[x.key] = typed(x)
  }
  if (!Object.keys(changes).length) { toast.add({ title: t('content.ap_nothing'), color: 'neutral' }); return }
  busy.value = true
  try {
    fill((await ws.mutate(CM_POLICY_SAVE, { p: pid(), config: JSON.stringify(changes), reason: reason.value.trim() || null })).contentPolicySave)
    reason.value = ''
    toast.add({ title: t('content.ap_saved'), color: 'success' })
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) } finally { busy.value = false }
}

async function resetKey(x: Param) {
  try {
    fill((await ws.mutate(CM_POLICY_SAVE, { p: pid(), config: JSON.stringify({ [x.key]: null }), reason: null })).contentPolicySave)
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}

async function restore(version: number) {
  try {
    fill((await ws.mutate(CM_POLICY_RESTORE, { p: pid(), version })).contentPolicyRestore)
    toast.add({ title: t('content.ap_restored', { n: version }), color: 'success' })
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}

function toggleOption(key: string, o: string) {
  const cur = edit[key] as string[]
  edit[key] = cur.includes(o) ? cur.filter(x => x !== o) : [...cur, o]
}
const inputType = (x: Param) => (x.type === 'int' || x.type === 'float' ? 'number' : 'text')
</script>

<template>
  <ConfigsContentFrame title-key="content.nav_autopublish" no-select no-all always>
    <UCard v-if="!ws.canManage.value"><p class="py-6 text-center text-muted">{{ t('content.denied') }}</p></UCard>
    <template v-else>
      <p class="max-w-3xl text-sm text-muted">{{ t('content.ap_intro') }}</p>
      <UAlert color="warning" variant="subtle" icon="i-lucide-shield-check" :title="t('content.ap_notice')" />
      <div class="flex flex-wrap items-center gap-2">
        <select v-model="scope" :class="CM_FIELD" class="!w-auto min-w-52">
          <option value="">{{ t('content.rules_scope_all') }}</option>
          <option v-for="p in ws.projects.value" :key="p.id" :value="String(p.id)">{{ p.name }}</option>
        </select>
        <span v-if="policy" class="text-xs text-muted">{{ policy.version ? t('content.rules_version', { n: policy.version }) : t('content.rules_defaults') }}</span>
        <span class="ml-auto flex gap-1">
          <UButton v-for="k in (['readiness', 'settings', 'decisions', 'versions'] as const)" :key="k" size="sm" :color="tab === k ? 'primary' : 'neutral'" :variant="tab === k ? 'solid' : 'outline'" :label="t('content.ap_tab_' + k)" @click="tab = k" />
        </span>
      </div>

      <UCard v-if="tab === 'readiness' && readiness">
        <div class="mb-3 flex flex-wrap items-center gap-2">
          <UBadge :color="readiness.ready ? 'success' : 'neutral'" variant="subtle" :label="readiness.ready ? t('content.ap_ready') : t('content.ap_not_ready')" />
          <span class="text-sm text-muted">{{ t('content.ap_progress', { n: readiness.count, m: readiness.window }) }}</span>
        </div>
        <ul class="space-y-1 text-sm">
          <li v-for="c in readiness.checks" :key="c.key" class="flex flex-wrap items-center gap-2">
            <UIcon :name="c.ok ? 'i-lucide-check-circle-2' : 'i-lucide-circle'" :class="c.ok ? 'text-success' : 'text-muted'" />
            <span>{{ t('content.ap_c_' + c.key) }}</span>
            <b>{{ num(c.value, c.key) }}</b>
            <span class="text-muted">({{ c.direction === 'min' ? '≥' : '≤' }} {{ num(c.target, c.key) }})</span>
          </li>
        </ul>
        <p class="mt-3 text-xs text-muted">{{ t('content.ap_ready_hint') }}</p>
      </UCard>

      <UCard v-if="tab === 'settings' && policy">
        <form class="space-y-5" @submit.prevent="save">
          <section v-for="g in GROUPS" :key="g">
            <h3 class="mb-2 text-sm font-semibold uppercase tracking-wide text-muted">{{ t('content.ap_g_' + g) }}</h3>
            <div class="grid gap-3 sm:grid-cols-2">
              <UFormField v-for="x in policy.params.filter(p => p.group === g)" :key="x.key" :label="t('content.ap_k_' + x.key)" :hint="x.min != null ? `${x.min}–${x.max}` : undefined">
                <select v-if="x.type === 'enum'" v-model="(edit[x.key] as string)" :class="CM_FIELD"><option v-for="o in x.options" :key="o" :value="o">{{ t('content.ap_mode_' + o) }}</option></select>
                <div v-else-if="x.type === 'set'" class="flex flex-wrap gap-3">
                  <label v-for="o in x.options" :key="o" class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="(edit[x.key] as string[]).includes(o)" @change="toggleOption(x.key, o)">{{ t('content.ap_trust_' + o) }}</label>
                </div>
                <textarea v-else-if="x.type === 'list'" v-model="(edit[x.key] as string)" :class="CM_FIELD" rows="3" />
                <UInput v-else v-model="(edit[x.key] as string)" class="w-full" :type="inputType(x)" :min="x.min ?? undefined" :max="x.max ?? undefined" :step="x.type === 'float' ? 0.05 : 1" />
                <div class="mt-1 flex items-center gap-2 text-xs text-muted">
                  <span>{{ t('content.ap_src_' + x.source) }}</span>
                  <button v-if="scope && x.source === 'project'" type="button" class="underline" @click="resetKey(x)">{{ t('content.ap_reset') }}</button>
                </div>
              </UFormField>
            </div>
          </section>
          <UFormField :label="t('content.rules_reason')"><UInput v-model="reason" class="w-full" maxlength="200" /></UFormField>
          <p class="text-xs text-muted">{{ t('content.ap_editor_hint') }}</p>
          <UButton type="submit" :loading="busy" :label="t('content.save')" />
        </form>
      </UCard>

      <UCard v-if="tab === 'decisions'">
        <p v-if="!decisions.length" class="py-4 text-center text-sm text-muted">{{ t('content.ap_no_decisions') }}</p>
        <ul v-else class="divide-y divide-default text-sm">
          <li v-for="d in decisions" :key="d.id" class="flex flex-wrap items-center gap-2 py-2">
            <UBadge :color="d.decision === 'publish' ? 'success' : 'neutral'" variant="subtle" size="sm" :label="t('content.ap_decision_' + d.decision)" />
            <b class="min-w-0 truncate">{{ d.title }}</b>
            <span class="text-muted">{{ t('content.ap_verdict', { n: d.verdict }) }}</span>
            <span v-for="r in d.reasons" :key="r" class="rounded bg-elevated px-1.5 text-xs">{{ t('content.ap_r_' + r) }}</span>
            <span v-if="d.human_action" class="text-xs text-muted">→ {{ t('content.ap_human_' + d.human_action) }}</span>
            <span class="ml-auto text-xs text-muted">{{ when(d.created_at) }} · v{{ d.policy_version }}</span>
          </li>
        </ul>
      </UCard>

      <UCard v-if="tab === 'versions' && policy">
        <p v-if="!policy.versions.length" class="py-4 text-center text-sm text-muted">{{ t('content.ap_no_versions') }}</p>
        <ul v-else class="space-y-1 text-sm">
          <li v-for="v in policy.versions" :key="v.version" class="flex flex-wrap items-center gap-2">
            <b>v{{ v.version }}</b><span class="text-muted">{{ when(v.created_at) }}</span><span v-if="v.reason">· {{ v.reason }}</span>
            <UButton v-if="v.version !== policy.version" size="xs" color="neutral" variant="outline" :label="t('content.ap_restore')" @click="restore(v.version)" />
          </li>
        </ul>
      </UCard>
    </template>
  </ConfigsContentFrame>
</template>
