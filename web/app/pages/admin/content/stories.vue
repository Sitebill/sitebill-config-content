<script setup lang="ts">
import { CM_MERGE_STORIES, CM_RUN_STORY_AI, CM_SAVE_FACTS, CM_SET_STORY_STATUS, CM_SPLIT_STORY, CM_STORIES, CM_STORY } from '../../../graphql/content/documents'

// «Сюжеты»: материалы об одном событии, склеенные конвейером (docs/roadmap/CONTENT_PIPELINE.md §5.1).
// Редактор отбирает: в работу, отложить, отклонить с причиной, объединить или вынести материал. Права: content.manage, проверку делает бэкенд.
definePageMeta({ layout: 'admin', middleware: ['auth'] })

interface StoryItem { id: string; source_name: string; title?: string | null; excerpt: string; url?: string | null; published_at?: string | null; received_at?: string | null; origin_name?: string | null; is_duplicate: boolean; retracted: boolean }
interface Fact { id?: string; item_id?: number | null; text: string; quote?: string | null; verified: boolean; included: boolean; edited: boolean }
interface Check { code: string; ok: boolean; detail?: string | null }
interface Story {
  ai_task?: string | null; ai_error?: string | null; score_reason?: string | null; publication_id?: number | null; checks?: Check[]; facts?: Fact[] | null
  id: string; project_id: number; project_name: string; title: string; summary?: string | null; score?: number | null; status: string; dismiss_reason?: string | null
  has_updates: boolean; last_item_at?: string | null; snoozed_until?: string | null; items_count: number; sources_count: number; items?: StoryItem[] | null
}

const { t, locale } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const PER_PAGE = 30
const REASONS = ['off_topic', 'advert', 'already_written', 'bad_source', 'other'] as const
const tab = ref<'inbox' | 'selected' | 'snoozed' | 'dismissed'>('inbox')
const project = ref('')
const search = ref('')
const updatedOnly = ref(false)
const page = ref(1)
const stories = ref<Story[]>([])
const total = ref(0)
const counters = ref({ inbox: 0, selected: 0, snoozed: 0, dismissed: 0, updated: 0, unrouted: 0, skipped: 0 })
const opened = ref<Story | null>(null)
const reason = ref<string>('off_topic')
const mergeWith = ref('')
const loading = ref(false)
const aiBusy = ref('')
const facts = ref<Fact[]>([])
const newFact = ref('')
let timer: ReturnType<typeof setTimeout> | null = null

const pages = computed(() => Math.max(1, Math.ceil(total.value / PER_PAGE)))
// «В работе» — всё, что взято: выбрано, пишется, на согласовании.
const statusFilter = computed(() => tab.value === 'selected' ? 'selected' : tab.value)

async function load() {
  loading.value = true
  try {
    const r = await ws.query(CM_STORIES, { status: statusFilter.value, project_id: project.value ? Number(project.value) : null, search: search.value.trim() || null, updated_only: updatedOnly.value || null, page: page.value, per_page: PER_PAGE })
    stories.value = r.contentStories.data
    total.value = r.contentStories.total
    counters.value = r.contentStoryCounters
    if (opened.value && !stories.value.some(s => s.id === opened.value!.id)) opened.value = null
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) } finally { loading.value = false }
}
onMounted(load)
watch([tab, project, updatedOnly], () => { page.value = 1; load() })
watch(page, load)
watch(search, () => { if (timer) clearTimeout(timer); timer = setTimeout(() => { page.value = 1; load() }, 300) })

function show(s: Story) { opened.value = s; facts.value = (s.facts || []).map(f => ({ ...f })) }

async function open(s: Story) {
  mergeWith.value = ''
  try { stopPoll(); show((await ws.query(CM_STORY, { id: s.id })).contentStory); if (opened.value?.ai_task) schedulePoll(opened.value.id) } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}

// ИИ-шаги идут в фоне, по порядку: оценка → факты → черновик. Кнопка запускает шаг, дальше опрашиваем сюжет, пока метка «выполняется» не снимется.
let poll: ReturnType<typeof setTimeout> | null = null
const busyStep = computed(() => opened.value?.ai_task || '')

function stopPoll() { if (poll) { clearTimeout(poll); poll = null } }
function schedulePoll(id: string, tries = 0) {
  stopPoll()
  poll = setTimeout(async () => {
    if (!opened.value || opened.value.id !== id) return
    try {
      const s: Story = (await ws.query(CM_STORY, { id })).contentStory
      const was = opened.value.ai_task
      if (s.ai_task && tries < 100) { opened.value.ai_task = s.ai_task; schedulePoll(id, tries + 1); return }
      show(s)
      if (!s.ai_error && was === 'draft') await openDraft(s)
      if (s.ai_error) toast.add({ title: s.ai_error, color: 'error' })
      else if (was === 'draft') toast.add({ title: t('content.story_draft_done'), color: 'success' })
      await load()
    } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
  }, 2500)
}

// После черновика не заставляем искать статью в плане: обновляем рабочее место и открываем карточку статьи тут же.
const openPub = (p: any) => cmOpenPubHandler.value?.(p)
async function openDraft(s: Story) {
  await ws.reload()
  const p = ws.pubs.value.find(x => String(x.id) === String(s.publication_id))
  if (p && openPub) openPub(p)
}
function reopenDraft() {
  const p = ws.pubs.value.find(x => String(x.id) === String(opened.value?.publication_id))
  if (p && openPub) openPub(p)
}

async function ai(step: 'score' | 'facts' | 'draft') {
  if (!opened.value) return
  try {
    show((await ws.mutate(CM_RUN_STORY_AI, { id: opened.value.id, step, locale: String(locale.value) })).contentRunStoryAi)
    schedulePoll(opened.value!.id)
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
onBeforeUnmount(stopPoll)

async function saveFacts() {
  if (!opened.value) return
  const list = [...facts.value]
  if (newFact.value.trim()) list.push({ text: newFact.value.trim(), verified: true, included: true, edited: true })
  aiBusy.value = 'save'
  try {
    show((await ws.mutate(CM_SAVE_FACTS, { story_id: opened.value.id, facts: list.map(f => ({ id: f.id ?? null, text: f.text, included: f.included })) })).contentSaveStoryFacts)
    newFact.value = ''
    toast.add({ title: t('content.saved'), color: 'success' })
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) } finally { aiBusy.value = '' }
}
const includedFacts = computed(() => facts.value.filter(f => f.included).length)

async function setStatus(s: Story, status: string, why?: string) {
  try {
    await ws.mutate(CM_SET_STORY_STATUS, { id: s.id, status, reason: why ?? null, snoozed_until: status === 'snoozed' ? new Date(Date.now() + 864e5).toISOString().slice(0, 19).replace('T', ' ') : null })
    toast.add({ title: t('content.saved'), color: 'success' })
    opened.value = null
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}

async function merge() {
  if (!opened.value || !mergeWith.value) return
  try {
    show((await ws.mutate(CM_MERGE_STORIES, { into_id: opened.value.id, from_id: mergeWith.value })).contentMergeStories)
    mergeWith.value = ''
    toast.add({ title: t('content.story_merged'), color: 'success' })
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}

async function split(item: StoryItem) {
  if (!opened.value) return
  try {
    await ws.mutate(CM_SPLIT_STORY, { story_id: opened.value.id, item_id: item.id })
    toast.add({ title: t('content.story_split_done'), color: 'success' })
    await load()
    show((await ws.query(CM_STORY, { id: opened.value.id })).contentStory)
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}

function ago(v?: string | null): string {
  if (!v) return ''
  const d = new Date(v.replace(' ', 'T') + 'Z')
  if (Number.isNaN(d.getTime())) return v
  return new Intl.DateTimeFormat(String(locale.value), { dateStyle: 'medium', timeStyle: 'short' }).format(d)
}
const mergeable = computed(() => stories.value.filter(s => opened.value && s.id !== opened.value.id && s.project_id === opened.value.project_id))
const statusColor = (s: string) => ({ inbox: 'info', selected: 'success', snoozed: 'neutral', dismissed: 'neutral' } as Record<string, 'info' | 'success' | 'neutral'>)[s] || 'neutral'
</script>

<template>
  <ConfigsContentFrame title-key="content.nav_stories" no-select no-all always>
    <UCard v-if="!ws.canManage.value"><p class="py-6 text-center text-muted">{{ t('content.denied') }}</p></UCard>
    <template v-else>
      <p class="max-w-3xl text-sm text-muted">{{ t('content.stories_intro') }}</p>
      <div v-if="counters.unrouted || counters.skipped" class="flex flex-wrap gap-2 text-xs text-muted">
        <span v-if="counters.unrouted">{{ t('content.stories_unrouted', { n: counters.unrouted }) }}</span>
        <span v-if="counters.skipped">{{ t('content.stories_skipped', { n: counters.skipped }) }}</span>
        <NuxtLink class="underline" to="/admin/content/rules">{{ t('content.nav_rules') }}</NuxtLink>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <UButton v-for="k in (['inbox', 'selected', 'snoozed', 'dismissed'] as const)" :key="k" size="sm" :color="tab === k ? 'primary' : 'neutral'" :variant="tab === k ? 'solid' : 'outline'" @click="tab = k">
          {{ t('content.stories_tab_' + k) }} <span class="ml-1 opacity-70">{{ counters[k] }}</span>
        </UButton>
        <select v-if="ws.projects.value.length > 1" v-model="project" :class="CM_FIELD" class="!w-auto min-w-40">
          <option value="">{{ t('content.stories_all_projects') }}</option>
          <option v-for="p in ws.projects.value" :key="p.id" :value="String(p.id)">{{ p.name }}</option>
        </select>
        <label class="flex items-center gap-1 text-sm"><input v-model="updatedOnly" type="checkbox">{{ t('content.stories_updated_only', { n: counters.updated }) }}</label>
        <UInput v-model="search" class="ml-auto w-56" icon="i-lucide-search" :placeholder="t('content.inbox_search_ph')" />
      </div>

      <div class="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <div class="space-y-2">
          <p v-if="loading && !stories.length" class="py-8 text-center text-muted">{{ t('content.loading') }}</p>
          <UCard v-else-if="!stories.length"><p class="py-8 text-center text-muted">{{ t('content.stories_empty') }}</p></UCard>
          <UCard v-for="s in stories" :key="s.id" class="cursor-pointer transition hover:border-primary" :class="{ 'border-primary': opened?.id === s.id }" @click="open(s)">
            <div class="flex items-start gap-3">
              <div class="min-w-0 flex-1">
                <div class="font-medium text-highlighted">{{ s.title }}</div>
                <p class="mt-1 text-xs text-muted">
                  {{ t('content.stories_sources', { n: s.sources_count }) }} · {{ t('content.stories_items', { n: s.items_count }) }}
                  <template v-if="s.last_item_at"> · {{ ago(s.last_item_at) }}</template>
                  <template v-if="ws.projects.value.length > 1"> · {{ s.project_name }}</template>
                </p>
              </div>
              <UBadge v-if="s.has_updates" color="warning" variant="subtle" size="sm" icon="i-lucide-refresh-cw" :label="t('content.stories_new')" />
              <UBadge v-if="s.score != null" color="neutral" variant="outline" size="sm" :label="String(s.score)" />
            </div>
          </UCard>
          <div v-if="pages > 1" class="flex items-center justify-center gap-2 pt-2">
            <UButton size="xs" color="neutral" variant="outline" icon="i-lucide-chevron-left" :disabled="page <= 1" @click="page--" />
            <span class="text-xs text-muted">{{ page }} / {{ pages }}</span>
            <UButton size="xs" color="neutral" variant="outline" icon="i-lucide-chevron-right" :disabled="page >= pages" @click="page++" />
          </div>
        </div>

        <UCard v-if="opened" class="h-fit lg:sticky lg:top-4">
          <div class="space-y-4">
            <div>
              <div class="flex flex-wrap items-center gap-2">
                <UBadge :color="statusColor(opened.status)" variant="subtle" :label="t('content.stories_tab_' + (['inbox', 'selected', 'snoozed', 'dismissed'].includes(opened.status) ? opened.status : 'selected'))" />
                <UBadge v-if="opened.dismiss_reason" color="neutral" variant="outline" :label="t('content.story_reason_' + opened.dismiss_reason)" />
                <UBadge v-if="opened.has_updates" color="warning" variant="subtle" :label="t('content.stories_new')" />
              </div>
              <h3 class="mt-2 text-lg font-semibold text-highlighted">{{ opened.title }}</h3>
              <p v-if="opened.summary" class="mt-1 text-sm text-muted">{{ opened.summary }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
              <UButton v-if="opened.status !== 'selected'" icon="i-lucide-check" :label="t('content.story_take')" @click="setStatus(opened, 'selected')" />
              <UButton v-if="opened.status === 'inbox'" color="neutral" variant="outline" icon="i-lucide-clock" :label="t('content.story_snooze')" @click="setStatus(opened, 'snoozed')" />
              <UButton v-if="opened.status === 'dismissed' || opened.status === 'snoozed'" color="neutral" variant="outline" icon="i-lucide-undo-2" :label="t('content.story_restore')" @click="setStatus(opened, 'inbox')" />
              <template v-if="opened.status !== 'dismissed'">
                <select v-model="reason" :class="CM_FIELD" class="!w-auto"><option v-for="r in REASONS" :key="r" :value="r">{{ t('content.story_reason_' + r) }}</option></select>
                <UButton color="error" variant="outline" icon="i-lucide-x" :label="t('content.story_dismiss')" @click="setStatus(opened, 'dismissed', reason)" />
              </template>
            </div>

            <div>
              <h4 class="mb-2 text-sm font-semibold uppercase tracking-wide text-muted">{{ t('content.story_materials') }}</h4>
              <div v-for="it in opened.items || []" :key="it.id" class="mb-2 rounded-lg border border-default p-3" :class="{ 'opacity-60': it.retracted }">
                <div class="flex flex-wrap items-center gap-2 text-sm">
                  <b>{{ it.source_name }}</b>
                  <span v-if="it.origin_name && it.origin_name !== it.source_name" class="text-muted">· {{ it.origin_name }}</span>
                  <span class="text-xs text-muted">{{ ago(it.published_at || it.received_at) }}</span>
                  <UBadge v-if="it.is_duplicate" color="neutral" variant="outline" size="sm" :label="t('content.story_duplicate')" />
                  <UBadge v-if="it.retracted" color="error" variant="subtle" size="sm" :label="t('content.inbox_state_retracted')" />
                  <a v-if="it.url" :href="it.url" target="_blank" rel="noopener noreferrer nofollow" class="ml-auto text-primary" :aria-label="t('content.story_open_source')"><UIcon name="i-lucide-external-link" /></a>
                </div>
                <p v-if="it.title" class="mt-1 text-sm font-medium">{{ it.title }}</p>
                <p class="mt-1 whitespace-pre-line text-sm text-muted">{{ it.excerpt }}</p>
                <UButton v-if="(opened.items?.length || 0) > 1" class="mt-1" size="xs" color="neutral" variant="ghost" icon="i-lucide-split" :label="t('content.story_split')" @click="split(it)" />
              </div>
            </div>

            <div class="space-y-3 border-t border-default pt-3">
              <div class="flex flex-wrap items-center gap-2">
                <h4 class="text-sm font-semibold uppercase tracking-wide text-muted">{{ t('content.story_ai') }}</h4>
                <UButton size="xs" color="neutral" variant="outline" icon="i-lucide-gauge" :loading="busyStep === 'score'" :disabled="!!busyStep" :label="t('content.story_ai_score')" @click="ai('score')" />
                <UButton size="xs" color="neutral" variant="outline" icon="i-lucide-list-checks" :loading="busyStep === 'facts'" :disabled="!!busyStep" :label="t('content.story_ai_facts')" @click="ai('facts')" />
              </div>
              <p v-if="busyStep" class="text-sm text-muted">{{ t('content.story_ai_running_' + busyStep) }}</p>
              <p v-else-if="opened.ai_error" class="text-sm text-error">{{ opened.ai_error }}</p>
              <p v-if="opened.score != null" class="text-sm"><b>{{ t('content.story_score', { n: opened.score }) }}</b><template v-if="opened.score_reason"> — {{ opened.score_reason }}</template></p>

              <div v-if="facts.length || newFact" class="space-y-2">
                <div v-for="(f, i) in facts" :key="f.id || i" class="flex items-start gap-2 rounded-lg border border-default p-2" :class="{ 'opacity-60': !f.included }">
                  <input v-model="f.included" type="checkbox" class="mt-1.5" :aria-label="t('content.fact_include')">
                  <div class="min-w-0 flex-1">
                    <textarea v-model="f.text" :class="CM_FIELD" rows="2" />
                    <p v-if="f.quote" class="mt-1 text-xs text-muted">«{{ f.quote }}»</p>
                    <UBadge v-if="!f.verified" color="warning" variant="subtle" size="sm" :label="t('content.fact_unverified')" />
                    <UBadge v-else-if="f.edited" color="neutral" variant="outline" size="sm" :label="t('content.fact_edited')" />
                  </div>
                  <UButton size="xs" color="neutral" variant="ghost" icon="i-lucide-trash-2" :aria-label="t('content.delete')" @click="facts.splice(i, 1)" />
                </div>
                <UInput v-model="newFact" class="w-full" :placeholder="t('content.fact_add_ph')" maxlength="600" />
                <div class="flex flex-wrap items-center gap-2">
                  <UButton size="sm" color="neutral" variant="outline" :loading="aiBusy === 'save'" :disabled="!!busyStep || aiBusy === 'save'" :label="t('content.save')" @click="saveFacts" />
                  <UButton size="sm" icon="i-lucide-pen-line" :loading="busyStep === 'draft'" :disabled="!!busyStep || !includedFacts" :label="t('content.story_ai_draft', { n: includedFacts })" @click="ai('draft')" />
                </div>
                <p class="text-xs text-muted">{{ t('content.story_ai_hint') }}</p>
              </div>

              <div v-if="opened.checks?.length" class="space-y-1">
                <p v-for="c in opened.checks" :key="c.code" class="flex items-start gap-2 text-sm" :class="c.ok ? 'text-muted' : 'text-error'">
                  <UIcon :name="c.ok ? 'i-lucide-check' : 'i-lucide-triangle-alert'" class="mt-0.5 shrink-0" />
                  <span>{{ t('content.check_' + c.code + (c.ok ? '_ok' : '_fail')) }}<template v-if="c.detail">: {{ c.detail }}</template></span>
                </p>
                <div v-if="opened.publication_id" class="flex flex-wrap items-center gap-2 rounded-lg border border-success/40 bg-success/5 p-3">
                  <UIcon name="i-lucide-circle-check" class="text-success" />
                  <span class="text-sm font-medium">{{ t('content.story_draft_ready') }}</span>
                  <UButton size="xs" icon="i-lucide-pen-line" :label="t('content.story_draft_open')" @click="reopenDraft" />
                  <NuxtLink class="text-sm text-primary underline" :to="'/admin/content/plan?pub=' + opened.publication_id">{{ t('content.story_open_plan') }}</NuxtLink>
                </div>
              </div>
            </div>

            <div v-if="mergeable.length" class="flex flex-wrap items-center gap-2 border-t border-default pt-3">
              <select v-model="mergeWith" :class="CM_FIELD" class="min-w-0 flex-1"><option value="">{{ t('content.story_merge_pick') }}</option><option v-for="m in mergeable" :key="m.id" :value="m.id">{{ m.title }}</option></select>
              <UButton color="neutral" variant="outline" icon="i-lucide-merge" :disabled="!mergeWith" :label="t('content.story_merge')" @click="merge" />
            </div>
          </div>
        </UCard>
      </div>
    </template>
  </ConfigsContentFrame>
</template>
