<script setup lang="ts">
import { CM_DELETE_DESTINATION, CM_DESTINATIONS, CM_SAVE_DESTINATION } from '../../../graphql/content/documents'

// «Назначения»: куда уходят готовые публикации — новости сайта или универсальный webhook (адрес, заголовки, шаблон тела).
// Значения заголовков хранятся зашифрованно и обратно не показываются: при правке их можно только заменить.
definePageMeta({ layout: 'admin', middleware: ['auth'] })

interface Dest {
  id: string; project_id?: string | null; name: string; type: string; mode: string; allow_auto_publish: boolean; active: boolean; url?: string | null; method?: string | null
  body?: string | null; body_format?: string | null; ref_path?: string | null; retract_url?: string | null; retract_method?: string | null; retract_body?: string | null
  locale?: string | null; category?: string | null; ai_label_text?: string | null; header_names: string[]
}

const VARS = ['title', 'body', 'body_html', 'slug', 'tags', 'link', 'sources', 'mode', 'id', 'external_ref']

const { t } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const list = ref<Dest[]>([])
const editing = ref<string | 'new' | null>(null)
const busy = ref(false)
const empty = () => ({ type: 'webhook', name: '', project_id: '', mode: 'draft', active: true, auto: false, url: '', method: 'POST', body: '', body_format: 'json', ref_path: '', retract_url: '', retract_method: 'DELETE', retract_body: '', locale: 'ru', category: '', ai_label_text: '', headers: '' })
const f = reactive(empty())
const keptHeaders = ref<string[]>([])

async function load() {
  try { list.value = (await ws.query(CM_DESTINATIONS)).contentDestinations } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
onMounted(load)

function open(d?: Dest) {
  Object.assign(f, empty(), d ? {
    type: d.type, name: d.name, project_id: d.project_id || '', mode: d.mode, active: d.active, auto: d.allow_auto_publish, url: d.url || '', method: d.method || 'POST', body: d.body || '', body_format: d.body_format || 'json',
    ref_path: d.ref_path || '', retract_url: d.retract_url || '', retract_method: d.retract_method || 'DELETE', retract_body: d.retract_body || '', locale: d.locale || 'ru', category: d.category || '', ai_label_text: d.ai_label_text || '',
  } : {})
  keptHeaders.value = d?.header_names || []
  editing.value = d ? d.id : 'new'
}

// Заголовки вводятся строками «Имя: значение»; пустое поле при правке оставляет прежние.
function parseHeaders(): { name: string; value: string }[] | null {
  const lines = f.headers.split('\n').map(l => l.trim()).filter(Boolean)
  if (!lines.length) return null
  return lines.map((l) => { const i = l.indexOf(':'); return { name: l.slice(0, i).trim(), value: l.slice(i + 1).trim() } }).filter(h => h.name && h.value)
}

async function save() {
  busy.value = true
  const input: Record<string, unknown> = { name: f.name, project_id: f.project_id || null, mode: f.mode, active: f.active, allow_auto_publish: f.auto }
  if (editing.value === 'new') input.type = f.type
  if (f.type === 'webhook') Object.assign(input, { url: f.url, method: f.method, body: f.body, body_format: f.body_format, ref_path: f.ref_path, retract_url: f.retract_url, retract_method: f.retract_method, retract_body: f.retract_body })
  else Object.assign(input, { locale: f.locale, category: f.category, ai_label_text: f.ai_label_text })
  const h = parseHeaders()
  if (h) input.headers = h
  try {
    await ws.mutate(CM_SAVE_DESTINATION, { id: editing.value === 'new' ? null : editing.value, input })
    toast.add({ title: t('content.dest_saved'), color: 'success' })
    editing.value = null
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) } finally { busy.value = false }
}

async function remove(d: Dest) {
  try {
    const deleted = (await ws.mutate(CM_DELETE_DESTINATION, { id: d.id })).contentDeleteDestination
    toast.add({ title: deleted ? t('content.dest_deleted') : t('content.dest_switched_off'), color: 'neutral' })
    await load()
  } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }) }
}
const projectName = (id?: string | null) => (id ? ws.projects.value.find(p => String(p.id) === String(id))?.name : '') || t('content.rep_all_projects')
</script>

<template>
  <ConfigsContentFrame title-key="content.nav_destinations" no-select no-all always>
    <UCard v-if="!ws.canManage.value"><p class="py-6 text-center text-muted">{{ t('content.denied') }}</p></UCard>
    <template v-else>
      <p class="max-w-3xl text-sm text-muted">{{ t('content.dest_intro') }}</p>
      <p class="flex max-w-3xl flex-wrap gap-1 text-xs"><code v-for="v in VARS" :key="v" class="rounded bg-elevated px-1.5 py-0.5">{{ '{' + '{' + v + '}' + '}' }}</code></p>
      <UButton v-if="!editing" class="w-fit" icon="i-lucide-plus" :label="t('content.dest_add')" @click="open()" />

      <UCard v-if="editing">
        <form class="space-y-3" @submit.prevent="save">
          <div class="grid gap-3 sm:grid-cols-3">
            <UFormField :label="t('content.dest_name')"><UInput v-model="f.name" class="w-full" maxlength="120" required /></UFormField>
            <UFormField :label="t('content.dest_type')">
              <select v-model="f.type" :class="CM_FIELD" :disabled="editing !== 'new'"><option value="webhook">{{ t('content.dest_type_webhook') }}</option><option value="site_news">{{ t('content.dest_type_site_news') }}</option></select>
            </UFormField>
            <UFormField :label="t('content.rep_project')">
              <select v-model="f.project_id" :class="CM_FIELD"><option value="">{{ t('content.rep_all_projects') }}</option><option v-for="p in ws.projects.value" :key="p.id" :value="String(p.id)">{{ p.name }}</option></select>
            </UFormField>
          </div>
          <div class="grid gap-3 sm:grid-cols-3">
            <UFormField :label="t('content.dest_mode')" :hint="t('content.dest_mode_hint')">
              <select v-model="f.mode" :class="CM_FIELD"><option value="draft">{{ t('content.dv_mode_draft') }}</option><option value="published">{{ t('content.dv_mode_published') }}</option></select>
            </UFormField>
            <label class="flex items-center gap-2 pt-6 text-sm"><input v-model="f.active" type="checkbox">{{ t('content.dest_active') }}</label>
            <label class="flex items-start gap-2 pt-6 text-sm"><input v-model="f.auto" type="checkbox" class="mt-1"><span>{{ t('content.dest_auto') }}<span class="block text-xs text-muted">{{ t('content.dest_auto_hint') }}</span></span></label>
          </div>

          <template v-if="f.type === 'webhook'">
            <div class="grid gap-3 sm:grid-cols-4">
              <UFormField class="sm:col-span-3" :label="t('content.dest_url')" :hint="t('content.dest_tpl_hint')"><UInput v-model="f.url" class="w-full" placeholder="https://…" /></UFormField>
              <UFormField :label="t('content.dest_method')"><select v-model="f.method" :class="CM_FIELD"><option>POST</option><option>PUT</option><option>PATCH</option></select></UFormField>
            </div>
            <UFormField :label="t('content.dest_headers')" :hint="keptHeaders.length ? t('content.dest_headers_kept', { names: keptHeaders.join(', ') }) : t('content.dest_headers_hint')">
              <textarea v-model="f.headers" :class="CM_FIELD" rows="2" placeholder="Authorization: Bearer …" autocomplete="off" />
            </UFormField>
            <UFormField :label="t('content.dest_body')" :hint="t('content.dest_body_hint')"><textarea v-model="f.body" :class="CM_FIELD" rows="4" placeholder="{&quot;title&quot;:&quot;{{title}}&quot;,&quot;text&quot;:&quot;{{body}}&quot;}" /></UFormField>
            <div class="grid gap-3 sm:grid-cols-3">
              <UFormField :label="t('content.dest_format')"><select v-model="f.body_format" :class="CM_FIELD"><option value="json">JSON</option><option value="text">{{ t('content.dest_format_text') }}</option></select></UFormField>
              <UFormField :label="t('content.dest_ref_path')" :hint="t('content.dest_ref_hint')"><UInput v-model="f.ref_path" class="w-full" placeholder="data.id" /></UFormField>
            </div>
            <div class="grid gap-3 sm:grid-cols-4">
              <UFormField class="sm:col-span-3" :label="t('content.dest_retract_url')" :hint="t('content.dest_retract_hint')"><UInput v-model="f.retract_url" class="w-full" placeholder="https://…/{{external_ref}}" /></UFormField>
              <UFormField :label="t('content.dest_method')"><select v-model="f.retract_method" :class="CM_FIELD"><option>DELETE</option><option>POST</option><option>PUT</option><option>PATCH</option></select></UFormField>
            </div>
          </template>
          <template v-else>
            <div class="grid gap-3 sm:grid-cols-3">
              <UFormField :label="t('content.rep_locale')"><select v-model="f.locale" :class="CM_FIELD"><option v-for="l in ['ru', 'en', 'sr', 'tg']" :key="l" :value="l">{{ l }}</option></select></UFormField>
              <UFormField :label="t('content.dest_category')"><UInput v-model="f.category" class="w-full" maxlength="100" /></UFormField>
              <UFormField :label="t('content.dest_ai_label')" :hint="t('content.dest_ai_label_hint')"><UInput v-model="f.ai_label_text" class="w-full" maxlength="200" /></UFormField>
            </div>
          </template>
          <div class="flex gap-2"><UButton type="submit" :loading="busy" :label="t('content.save')" /><UButton color="neutral" variant="ghost" :label="t('content.cancel')" @click="editing = null" /></div>
        </form>
      </UCard>

      <UCard v-if="list.length">
        <ul class="divide-y divide-default text-sm">
          <li v-for="d in list" :key="d.id" class="flex flex-wrap items-center gap-2 py-2">
            <b>{{ d.name }}</b>
            <UBadge color="neutral" variant="subtle" size="sm" :label="t('content.dest_type_' + d.type)" />
            <UBadge v-if="!d.active" color="warning" variant="subtle" size="sm" :label="t('content.dest_off')" />
            <span class="text-muted">{{ projectName(d.project_id) }} · {{ t('content.dv_mode_' + d.mode) }}<template v-if="d.header_names.length"> · {{ d.header_names.join(', ') }}</template></span>
            <span class="ml-auto flex gap-1">
              <UButton size="xs" color="neutral" variant="outline" :label="t('content.edit')" @click="open(d)" />
              <UButton size="xs" color="error" variant="ghost" icon="i-lucide-trash-2" :aria-label="t('content.dest_delete')" @click="remove(d)" />
            </span>
          </li>
        </ul>
      </UCard>
    </template>
  </ConfigsContentFrame>
</template>
