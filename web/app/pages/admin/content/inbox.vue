<script setup lang="ts">
import { CM_INBOX_COUNTERS, CM_ITEM, CM_ITEMS, CM_RETRACT_ITEM, CM_SOURCES } from '../../../graphql/content/documents'

// «Входящие»: материалы, принятые от источников и введённые вручную. Фаза 1: список принятого; сюжеты и обработка — дальше.
// Работа редактора (content.manage); права проверяет бэкенд.
definePageMeta({ layout: 'admin', middleware: ['auth'] })

interface Item {
  id: string; source_id: number; source_name: string; external_id: string; kind: string; title?: string | null; excerpt: string
  body?: string | null; language?: string | null; url?: string | null; origin_name: string; origin_type?: string | null
  collection_method: string; published_at?: string | null; received_at: string; state: string; skip_reason?: string | null
  is_test: boolean; media_count: number; tags: string[]; forwarded_from?: string | null
}

const { t, locale } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()
const { confirmDialog } = useConfirmDialog()

const PER_PAGE = 30
const tab = ref<'live' | 'test' | 'retracted'>('live')
const sourceId = ref('')
const search = ref('')
const page = ref(1)
const items = ref<Item[]>([])
const total = ref(0)
const sources = ref<{ id: string; name: string; channel: string }[]>([])
const counters = ref({ received: 0, test: 0, sources_active: 0, sources_silent: 0 })
const loading = ref(false)
const opened = ref<Item | null>(null)
const adding = ref(false)
let timer: ReturnType<typeof setTimeout> | null = null

const pages = computed(() => Math.max(1, Math.ceil(total.value / PER_PAGE)))

async function load() {
  loading.value = true
  try {
    const vars: Record<string, unknown> = { page: page.value, per_page: PER_PAGE, search: search.value.trim() || null, source_id: sourceId.value ? Number(sourceId.value) : null }
    if (tab.value === 'retracted') vars.state = 'retracted'
    else vars.is_test = tab.value === 'test'
    const res = await ws.query(CM_ITEMS, vars)
    items.value = res.contentItems.data
    total.value = res.contentItems.total
    counters.value = (await ws.query(CM_INBOX_COUNTERS)).contentInboxCounters
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) } finally { loading.value = false }
}

onMounted(async () => {
  try { sources.value = (await ws.query(CM_SOURCES)).contentSources } catch { /* список источников — удобство, не обязательное */ }
  await load()
})
watch([tab, sourceId], () => { page.value = 1; load() })
watch(page, load)
watch(search, () => {
  if (timer) clearTimeout(timer)
  timer = setTimeout(() => { page.value = 1; load() }, 300)
})

/** Время с бэкенда — UTC без указания пояса. */
function when(v?: string | null): string {
  if (!v) return ''
  const d = new Date(v.replace(' ', 'T') + 'Z')
  return Number.isNaN(d.getTime()) ? v : new Intl.DateTimeFormat(String(locale.value), { dateStyle: 'medium', timeStyle: 'short' }).format(d)
}
const sourceLabel = (name: string, channel?: string) => channel === 'manual' || name === 'Ручной ввод' ? t('content.src_manual_name') : name
const stateColor = (s: string) => s === 'error' ? 'error' : s === 'retracted' ? 'neutral' : s === 'duplicate' || s === 'skipped' ? 'warning' : 'success'

async function open(item: Item) {
  opened.value = item
  try { opened.value = (await ws.query(CM_ITEM, { id: item.id })).contentItem } catch { /* остаётся краткая карточка */ }
}

async function retract(item: Item) {
  if (!await confirmDialog({ title: t('content.inbox_retract_confirm'), color: 'error' })) return
  try {
    await ws.mutate(CM_RETRACT_ITEM, { id: item.id })
    toast.add({ title: t('content.inbox_retracted'), color: 'success' })
    opened.value = null
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
</script>

<template>
  <ConfigsContentFrame title-key="content.nav_inbox" no-select no-all always>
    <template #actions>
      <UButton v-if="ws.canManage.value" icon="i-lucide-plus" :label="t('content.inbox_add')" @click="adding = true" />
    </template>

    <UCard v-if="!ws.canManage.value"><p class="py-6 text-center text-muted">{{ t('content.denied') }}</p></UCard>
    <template v-else>
      <p class="max-w-3xl text-sm text-muted">{{ t('content.inbox_intro') }}</p>

      <div class="grid gap-3 sm:grid-cols-3">
        <UCard :ui="{ body: 'p-3 sm:p-4' }"><div class="text-2xl font-bold text-highlighted">{{ counters.received }}</div><div class="text-xs text-muted">{{ t('content.inbox_c_received') }}</div></UCard>
        <UCard :ui="{ body: 'p-3 sm:p-4' }"><div class="text-2xl font-bold text-highlighted">{{ counters.test }}</div><div class="text-xs text-muted">{{ t('content.inbox_c_test') }}</div></UCard>
        <UCard :ui="{ body: 'p-3 sm:p-4' }">
          <div class="text-2xl font-bold" :class="counters.sources_silent ? 'text-warning' : 'text-highlighted'">{{ counters.sources_silent }}</div>
          <div class="text-xs text-muted">{{ t('content.inbox_c_silent') }}</div>
        </UCard>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <div class="inline-flex overflow-hidden rounded-lg border border-default">
          <button
            v-for="k in (['live', 'test', 'retracted'] as const)" :key="k" type="button"
            class="px-3 py-1.5 text-sm" :class="tab === k ? 'bg-primary text-inverted' : 'bg-default text-muted hover:bg-elevated'"
            @click="tab = k"
          >{{ t('content.inbox_tab_' + k) }}</button>
        </div>
        <select v-model="sourceId" :class="CM_FIELD" class="!w-auto min-w-44">
          <option value="">{{ t('content.inbox_all_sources') }}</option>
          <option v-for="s in sources" :key="s.id" :value="s.id">{{ sourceLabel(s.name, s.channel) }}</option>
        </select>
        <UInput v-model="search" class="min-w-56 flex-1" icon="i-lucide-search" :placeholder="t('content.inbox_search_ph')" />
      </div>

      <p v-if="loading && !items.length" class="py-10 text-center text-muted">{{ t('content.loading') }}</p>
      <UCard v-else-if="!items.length"><p class="py-8 text-center text-muted">{{ t('content.inbox_empty') }}</p></UCard>
      <UCard v-else :ui="{ body: 'p-0 sm:p-0' }">
        <button
          v-for="it in items" :key="it.id" type="button"
          class="flex w-full items-start gap-3 border-b border-default px-4 py-3 text-left last:border-0 hover:bg-elevated/60"
          @click="open(it)"
        >
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
              <b class="truncate font-semibold text-highlighted">{{ it.title || t('content.inbox_untitled') }}</b>
              <UBadge v-if="it.is_test" color="warning" variant="subtle" size="sm" :label="t('content.inbox_test_badge')" />
            </div>
            <p class="line-clamp-2 text-sm text-muted">{{ it.excerpt }}</p>
            <p class="mt-1 text-xs text-muted">{{ sourceLabel(it.source_name, it.collection_method === 'manual' ? 'manual' : undefined) }} · {{ it.origin_name }} · {{ when(it.received_at) }}</p>
          </div>
          <UBadge :color="stateColor(it.state)" variant="subtle" size="sm" :label="t('content.inbox_state_' + it.state)" />
        </button>
      </UCard>

      <div v-if="total > PER_PAGE" class="flex items-center justify-between text-sm text-muted">
        <span>{{ t('content.inbox_total', { n: total }) }}</span>
        <div class="flex items-center gap-2">
          <UButton size="xs" color="neutral" variant="outline" icon="i-lucide-chevron-left" :disabled="page <= 1" :aria-label="t('content.inbox_page', { n: page - 1, total: pages })" @click="page--" />
          <span>{{ t('content.inbox_page', { n: page, total: pages }) }}</span>
          <UButton size="xs" color="neutral" variant="outline" icon="i-lucide-chevron-right" :disabled="page >= pages" :aria-label="t('content.inbox_page', { n: page + 1, total: pages })" @click="page++" />
        </div>
      </div>
    </template>

    <ConfigsContentExpandableModal v-if="opened" :title="opened.title || t('content.inbox_untitled')" @close="opened = null">
      <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-2">
          <UBadge :color="stateColor(opened.state)" variant="subtle" :label="t('content.inbox_state_' + opened.state)" />
          <UBadge v-if="opened.skip_reason" color="neutral" variant="outline" :label="t('content.skip_' + opened.skip_reason)" />
          <UBadge v-if="opened.is_test" color="warning" variant="subtle" :label="t('content.inbox_test_badge')" />
          <UBadge color="neutral" variant="outline" :label="t('content.item_kind_' + opened.kind)" />
          <UBadge v-if="opened.language" color="neutral" variant="outline" :label="opened.language" />
        </div>
        <dl class="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-[auto_minmax(0,1fr)]">
          <dt class="text-muted">{{ t('content.item_from') }}</dt><dd>{{ sourceLabel(opened.source_name, opened.collection_method === 'manual' ? 'manual' : undefined) }}</dd>
          <dt class="text-muted">{{ t('content.item_origin') }}</dt><dd>{{ opened.origin_name }}</dd>
          <template v-if="opened.forwarded_from"><dt class="text-muted">{{ t('content.item_forwarded') }}</dt><dd>{{ opened.forwarded_from }}</dd></template>
          <template v-if="opened.published_at"><dt class="text-muted">{{ t('content.item_published') }}</dt><dd>{{ when(opened.published_at) }}</dd></template>
          <dt class="text-muted">{{ t('content.item_received') }}</dt><dd>{{ when(opened.received_at) }}</dd>
        </dl>
        <!-- Текст недоверенный: выводим только как текст (не v-html), переводы строк сохраняем стилем. -->
        <div class="max-h-[50vh] overflow-y-auto whitespace-pre-wrap break-words rounded-lg border border-default bg-elevated/40 p-3 text-sm">{{ opened.body || opened.excerpt }}</div>
        <div class="flex flex-wrap gap-2">
          <UButton
            v-if="opened.url && /^https?:\/\//i.test(opened.url)" :to="opened.url" target="_blank" rel="noopener noreferrer nofollow"
            color="neutral" variant="outline" icon="i-lucide-external-link" :label="t('content.inbox_open_original')"
          />
          <UButton v-if="opened.state !== 'retracted'" color="error" variant="ghost" icon="i-lucide-undo-2" :label="t('content.inbox_retract')" @click="retract(opened)" />
        </div>
      </div>
    </ConfigsContentExpandableModal>

    <ConfigsContentManualItemModal v-if="adding" @close="adding = false" @added="load" />
  </ConfigsContentFrame>
</template>
