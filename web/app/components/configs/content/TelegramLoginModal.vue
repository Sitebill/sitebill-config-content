<script setup lang="ts">
import { CM_TG_ACCEPT, CM_TG_CONSENT, CM_TG_LOGIN, CM_TG_LOGIN_RESULT } from '../../../graphql/content/documents'

// Мастер «Подключить Telegram-аккаунт» (docs/NODE_PROTOCOL.md §10): согласие → данные приложения и телефон → код → (пароль).
// Телефон, код и пароль уходят узлу командой и стираются, как только узел ответил; сессия сохраняется в фабрике как секрет.
const props = defineProps<{ nodes: { id: string; name: string }[] }>()
const emit = defineEmits<{ close: []; saved: [] }>()

const { t, te } = useI18n()
const ws = useContentWorkspace()
const toast = useToast()

const step = ref<'loading' | 'consent' | 'start' | 'code' | 'password' | 'done'>('loading')
const agree = ref(false)
const busy = ref(false)
const error = ref('')
const f = reactive({ node: props.nodes[0]?.id || '', name: 'telegram-main', api_id: '', api_hash: '', phone: '', code: '', password: '' })

onMounted(async () => {
  try { step.value = (await ws.query(CM_TG_CONSENT)).contentTelegramConsent ? 'start' : 'consent' } catch (e) { toast.add({ title: ws.errorText(e), color: 'error' }); emit('close') }
})

async function accept() {
  busy.value = true
  try { await ws.mutate(CM_TG_ACCEPT); step.value = 'start' } catch (e) { error.value = ws.errorText(e) } finally { busy.value = false }
}

const sleep = (ms: number) => new Promise(r => setTimeout(r, ms))

// Команда доходит до узла с его очередным heartbeat (до 30 с), поэтому ждём ответа опросом.
async function send(kind: 'start' | 'code' | 'password') {
  busy.value = true
  error.value = ''
  try {
    const vars: Record<string, unknown> = { id: f.node, step: kind, secret_name: f.name.trim() }
    if (kind === 'start') Object.assign(vars, { api_id: f.api_id.trim(), api_hash: f.api_hash.trim(), phone: f.phone.trim() })
    if (kind === 'code') vars.code = f.code.trim()
    if (kind === 'password') vars.password = f.password
    const id = (await ws.mutate(CM_TG_LOGIN, vars)).contentNodeTelegramLogin.command_id
    for (let i = 0; i < 60; i++) {
      await sleep(1500)
      const r = (await ws.query(CM_TG_LOGIN_RESULT, { command_id: id })).contentTelegramLoginResult
      if (r.status !== 'done') continue
      if (r.result === 'code_sent') { step.value = 'code'; return }
      if (r.result === 'need_password') { step.value = 'password'; return }
      if (r.result === 'ok') { step.value = 'done'; emit('saved'); return }
      error.value = t('content.tg_err_' + (te('content.tg_err_' + r.result) ? r.result : 'error'), { n: r.detail || '' })
      if (['bad_code', 'bad_password'].includes(r.result)) return
      step.value = 'start'
      return
    }
    error.value = t('content.tg_err_timeout')
  } catch (e) { error.value = ws.errorText(e) } finally { busy.value = false }
}
</script>

<template>
  <ConfigsContentExpandableModal :title="t('content.tg_title')" @close="emit('close')">
    <p v-if="step === 'loading'" class="py-6 text-center text-muted">{{ t('content.loading') }}</p>

    <div v-else-if="step === 'consent'" class="space-y-3">
      <p class="text-sm">{{ t('content.tg_consent_text') }}</p>
      <ul class="list-disc space-y-1 pl-5 text-sm text-muted">
        <li>{{ t('content.tg_consent_1') }}</li><li>{{ t('content.tg_consent_2') }}</li><li>{{ t('content.tg_consent_3') }}</li>
      </ul>
      <label class="flex items-start gap-2 text-sm"><input v-model="agree" type="checkbox" class="mt-1">{{ t('content.tg_consent_check') }}</label>
      <p v-if="error" class="text-sm text-error">{{ error }}</p>
      <UButton :disabled="!agree" :loading="busy" :label="t('content.tg_consent_accept')" @click="accept" />
    </div>

    <form v-else-if="step === 'start'" class="space-y-3" @submit.prevent="send('start')">
      <p class="text-sm text-muted">{{ t('content.tg_start_intro') }}</p>
      <details class="rounded-lg border border-default bg-elevated/40 p-3 text-sm">
        <summary class="cursor-pointer font-medium">{{ t('content.tg_help_title') }}</summary>
        <ol class="mt-2 list-decimal space-y-1.5 pl-5 text-muted">
          <li>{{ t('content.tg_help_1') }}</li>
          <li>{{ t('content.tg_help_2') }} <a href="https://my.telegram.org" target="_blank" rel="noopener" class="text-primary underline">my.telegram.org</a> {{ t('content.tg_help_2b') }}</li>
          <li>{{ t('content.tg_help_3') }}</li>
          <li>{{ t('content.tg_help_4') }}</li>
          <li>{{ t('content.tg_help_5') }}</li>
        </ol>
      </details>
      <UFormField :label="t('content.tg_node')"><select v-model="f.node" :class="CM_FIELD"><option v-for="n in nodes" :key="n.id" :value="n.id">{{ n.name }}</option></select></UFormField>
      <UFormField :label="t('content.tg_secret_name')" :hint="t('content.tg_secret_hint')"><UInput v-model="f.name" class="w-full" maxlength="120" /></UFormField>
      <div class="grid gap-3 sm:grid-cols-2">
        <UFormField label="api_id"><UInput v-model="f.api_id" class="w-full" inputmode="numeric" autocomplete="off" /></UFormField>
        <UFormField label="api_hash"><UInput v-model="f.api_hash" class="w-full" autocomplete="off" /></UFormField>
      </div>
      <UFormField :label="t('content.tg_phone')" :hint="t('content.tg_phone_hint')"><UInput v-model="f.phone" class="w-full" type="tel" placeholder="+7..." autocomplete="off" /></UFormField>
      <p v-if="error" class="text-sm text-error">{{ error }}</p>
      <UButton type="submit" :loading="busy" :disabled="!f.node || !f.name || !f.api_id || !f.api_hash || !f.phone" :label="t('content.tg_send_code')" />
      <p v-if="busy" class="text-xs text-muted">{{ t('content.tg_waiting') }}</p>
    </form>

    <form v-else-if="step === 'code'" class="space-y-3" @submit.prevent="send('code')">
      <p class="text-sm text-muted">{{ t('content.tg_code_intro') }}</p>
      <UFormField :label="t('content.tg_code')"><UInput v-model="f.code" class="w-full" inputmode="numeric" autocomplete="one-time-code" maxlength="8" /></UFormField>
      <p v-if="error" class="text-sm text-error">{{ error }}</p>
      <UButton type="submit" :loading="busy" :disabled="f.code.trim().length < 4" :label="t('content.tg_confirm')" />
    </form>

    <form v-else-if="step === 'password'" class="space-y-3" @submit.prevent="send('password')">
      <p class="text-sm text-muted">{{ t('content.tg_password_intro') }}</p>
      <UFormField :label="t('content.tg_password')"><UInput v-model="f.password" class="w-full" type="password" autocomplete="off" /></UFormField>
      <p v-if="error" class="text-sm text-error">{{ error }}</p>
      <UButton type="submit" :loading="busy" :disabled="!f.password" :label="t('content.tg_confirm')" />
    </form>

    <div v-else class="space-y-3">
      <p class="text-sm">{{ t('content.tg_done', { name: f.name }) }}</p>
      <UButton :label="t('content.close')" @click="emit('close')" />
    </div>
  </ConfigsContentExpandableModal>
</template>
