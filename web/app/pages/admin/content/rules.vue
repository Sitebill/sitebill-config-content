<script setup lang="ts">
import { CM_PIPELINE_RULES, CM_REPROCESS_ITEMS, CM_SAVE_PIPELINE_RULES } from '../../../graphql/content/documents'

// «Правила»: что отсеивать у всех (стоп-слова, реклама, минимальная длина, стоп-источники) и что нужно каждому проекту
// (ключевые слова, исключения). Каждое сохранение — новая версия, старые видны в истории. Права: content.manage.
definePageMeta({ layout: 'admin', middleware: ['auth'] })

interface Rules {
  project_id?: number | null; version: number; min_chars: number; stop_words: string[]; stop_sources: number[]; ad_filter: boolean; cluster_window_h: number
  cluster_threshold: number; auto_score: boolean; include_words: string[]; exclude_words: string[]; history: { version: number; created_at?: string | null; reason?: string | null; is_current: boolean }[]
}

const { t, locale } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const scope = ref('')
const rules = ref<Rules | null>(null)
const sources = ref<{ id: string; name: string; channel: string }[]>([])
const counters = ref({ unrouted: 0, skipped: 0 })
const f = reactive({ min_chars: '100', stop_words: '', ad_filter: true, window: '72', threshold: '0.35', include: '', exclude: '', auto_score: false, stop_sources: [] as number[], reason: '' })
const busy = ref(false)

const lines = (v: string) => v.split(/[\n,;]+/).map(x => x.trim()).filter(Boolean)

async function load() {
  try {
    const r = await ws.query(CM_PIPELINE_RULES, { project_id: scope.value ? Number(scope.value) : null })
    rules.value = r.contentPipelineRules
    counters.value = r.contentStoryCounters
    sources.value = r.contentSources.filter((s: { channel: string }) => s.channel !== 'manual')
    const x = rules.value!
    Object.assign(f, {
      min_chars: String(x.min_chars), stop_words: x.stop_words.join('\n'), ad_filter: x.ad_filter, window: String(x.cluster_window_h), threshold: String(x.cluster_threshold),
      include: x.include_words.join('\n'), auto_score: x.auto_score, exclude: x.exclude_words.join('\n'), stop_sources: [...x.stop_sources], reason: '',
    })
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
onMounted(load)
watch(scope, load)

async function save() {
  busy.value = true
  const input: Record<string, unknown> = { cluster_window_h: Number(f.window) || 72, cluster_threshold: Number(f.threshold) || 0.35 }
  if (!scope.value) Object.assign(input, { min_chars: Number(f.min_chars) || 0, stop_words: lines(f.stop_words), ad_filter: f.ad_filter, stop_sources: f.stop_sources })
  else Object.assign(input, { include_words: lines(f.include), exclude_words: lines(f.exclude), auto_score: f.auto_score })
  try {
    await ws.mutate(CM_SAVE_PIPELINE_RULES, { project_id: scope.value ? Number(scope.value) : null, input, reason: f.reason.trim() || null })
    toast.add({ title: t('content.rules_saved'), color: 'success' })
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) } finally { busy.value = false }
}

async function reprocess(state: 'unrouted' | 'skipped') {
  try {
    const n = (await ws.mutate(CM_REPROCESS_ITEMS, { state })).contentReprocessItems
    toast.add({ title: t('content.rules_reprocessed', { n }), color: 'success' })
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}

function toggleSource(id: number) { f.stop_sources = f.stop_sources.includes(id) ? f.stop_sources.filter(x => x !== id) : [...f.stop_sources, id] }
const when = (v?: string | null) => v ? new Intl.DateTimeFormat(String(locale.value), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(v.replace(' ', 'T') + 'Z')) : ''
</script>

<template>
  <ConfigsContentFrame title-key="content.nav_rules" no-select no-all always>
    <UCard v-if="!ws.canManage.value"><p class="py-6 text-center text-muted">{{ t('content.denied') }}</p></UCard>
    <template v-else>
      <p class="max-w-3xl text-sm text-muted">{{ t('content.rules_intro') }}</p>
      <div class="flex flex-wrap items-center gap-2">
        <select v-model="scope" :class="CM_FIELD" class="!w-auto min-w-52">
          <option value="">{{ t('content.rules_scope_all') }}</option>
          <option v-for="p in ws.projects.value" :key="p.id" :value="String(p.id)">{{ p.name }}</option>
        </select>
        <span v-if="rules" class="text-xs text-muted">{{ rules.version ? t('content.rules_version', { n: rules.version }) : t('content.rules_defaults') }}</span>
      </div>

      <UCard v-if="rules">
        <form class="space-y-4" @submit.prevent="save">
          <template v-if="!scope">
            <div class="grid gap-3 sm:grid-cols-2">
              <UFormField :label="t('content.rules_min_chars')" :hint="t('content.rules_min_chars_hint')"><UInput v-model="f.min_chars" class="w-full" type="number" min="0" max="5000" /></UFormField>
              <label class="flex items-center gap-2 pt-6 text-sm"><input v-model="f.ad_filter" type="checkbox">{{ t('content.rules_ad_filter') }}</label>
            </div>
            <UFormField :label="t('content.rules_stop_words')" :hint="t('content.rules_words_hint')"><textarea v-model="f.stop_words" :class="CM_FIELD" rows="4" /></UFormField>
            <UFormField v-if="sources.length" :label="t('content.rules_stop_sources')">
              <div class="flex flex-wrap gap-3">
                <label v-for="s in sources" :key="s.id" class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="f.stop_sources.includes(Number(s.id))" @change="toggleSource(Number(s.id))">{{ s.name }}</label>
              </div>
            </UFormField>
          </template>
          <template v-else>
            <UFormField :label="t('content.rules_include')" :hint="t('content.rules_include_hint')"><textarea v-model="f.include" :class="CM_FIELD" rows="3" /></UFormField>
            <UFormField :label="t('content.rules_exclude')" :hint="t('content.rules_exclude_hint')"><textarea v-model="f.exclude" :class="CM_FIELD" rows="3" /></UFormField>
            <label class="flex items-start gap-2 text-sm"><input v-model="f.auto_score" type="checkbox" class="mt-1"><span>{{ t('content.rules_auto_score') }}<span class="block text-xs text-muted">{{ t('content.rules_auto_score_hint') }}</span></span></label>
          </template>
          <div class="grid gap-3 sm:grid-cols-2">
            <UFormField :label="t('content.rules_window')" :hint="t('content.rules_window_hint')"><UInput v-model="f.window" class="w-full" type="number" min="1" max="720" /></UFormField>
            <UFormField :label="t('content.rules_threshold')" :hint="t('content.rules_threshold_hint')"><UInput v-model="f.threshold" class="w-full" type="number" min="0.1" max="0.9" step="0.05" /></UFormField>
          </div>
          <UFormField :label="t('content.rules_reason')"><UInput v-model="f.reason" class="w-full" maxlength="200" /></UFormField>
          <UButton type="submit" :loading="busy" :label="t('content.save')" />
        </form>
      </UCard>

      <ConfigsContentReportChannels v-if="!scope" />

      <UCard v-if="counters.unrouted || counters.skipped">
        <p class="mb-2 text-sm text-muted">{{ t('content.rules_reprocess_hint') }}</p>
        <div class="flex flex-wrap gap-2">
          <UButton v-if="counters.unrouted" color="neutral" variant="outline" icon="i-lucide-rotate-cw" :label="t('content.rules_reprocess_unrouted', { n: counters.unrouted })" @click="reprocess('unrouted')" />
          <UButton v-if="counters.skipped" color="neutral" variant="outline" icon="i-lucide-rotate-cw" :label="t('content.rules_reprocess_skipped', { n: counters.skipped })" @click="reprocess('skipped')" />
        </div>
      </UCard>

      <UCard v-if="rules?.history.length">
        <h3 class="mb-2 text-sm font-semibold uppercase tracking-wide text-muted">{{ t('content.rules_history') }}</h3>
        <ul class="space-y-1 text-sm">
          <li v-for="h in rules.history" :key="h.version" class="flex flex-wrap items-center gap-2">
            <b>v{{ h.version }}</b><span class="text-muted">{{ when(h.created_at) }}</span><span v-if="h.reason">· {{ h.reason }}</span>
            <UBadge v-if="h.is_current" color="success" variant="subtle" size="sm" :label="t('content.rules_current')" />
          </li>
        </ul>
      </UCard>
    </template>
  </ConfigsContentFrame>
</template>
