<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api } from '../ResourcesCore/api'

type Template = {
  id: string
  name: string
  channel: 'email' | 'sms' | 'phone' | 'other'
  subject: string | null
  body: string
  placeholders: string[]
  version: number
}

const rows = ref<Template[]>([])
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const draft = ref<{
  id: string
  name: string
  channel: Template['channel']
  subject: string
  body: string
  version: number
} | null>(null)
const preview = ref<{ subject: string | null; body: string } | null>(null)
const values = ref<Record<string, string>>({})
const editing = ref(false)
const props = defineProps<{ canManage: boolean }>()
const allowlist = [
  'first_name',
  'last_name',
  'phone',
  'email',
  'requested_category',
  'organization_name',
  'lead_status',
  'next_follow_up_at',
]

async function load() {
  loading.value = true
  error.value = ''

  try {
    rows.value = (await api<{ data: Template[] }>('/api/v1/crm/communication-templates')).data.data
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się pobrać szablonów.'
  } finally {
    loading.value = false
  }
}

function edit(row?: Template) {
  editing.value = !!row
  draft.value = row
    ? {
        id: row.id,
        name: row.name,
        channel: row.channel,
        subject: row.subject ?? '',
        body: row.body,
        version: row.version,
      }
    : {
        id: '',
        name: '',
        channel: 'email',
        subject: '',
        body: '',
        version: 0,
      }
  preview.value = null
  values.value = {}
}

async function save() {
  const current = draft.value
  if (!current) return

  busy.value = true
  error.value = ''

  try {
    const payload = {
      name: current.name,
      channel: current.channel,
      subject: current.channel === 'email' ? current.subject || null : null,
      body: current.body,
      version: current.version,
    }
    await api('/api/v1/crm/communication-templates' + (editing.value ? '/' + current.id : ''), {
      method: editing.value ? 'PATCH' : 'POST',
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify(payload),
    })
    notice.value = 'Zapisano szablon.'
    draft.value = null
    preview.value = null
    await load()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zapisać szablonu.'
  } finally {
    busy.value = false
  }
}

async function renderPreview() {
  const current = draft.value
  if (!current) return

  busy.value = true
  error.value = ''

  try {
    preview.value = (await api<{ subject: string | null; body: string }>('/api/v1/crm/communication-templates/preview', {
      method: 'POST',
      body: JSON.stringify({
        subject: current.subject || null,
        body: current.body,
        values: values.value,
      }),
    })).data
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się przygotować podglądu.'
  } finally {
    busy.value = false
  }
}

async function archive(row: Template) {
  if (!window.confirm('Zarchiwizować szablon „' + row.name + '”?')) return

  busy.value = true
  error.value = ''

  try {
    await api('/api/v1/crm/communication-templates/' + row.id + '/archive', {
      method: 'POST',
      body: JSON.stringify({ version: row.version }),
    })
    await load()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zarchiwizować.'
  } finally {
    busy.value = false
  }
}

onMounted(load)
</script>

<template>
  <section
    class="sales-card"
    aria-label="Szablony komunikacji CRM"
    data-testid="crm-communication-templates"
  >
    <h2>
      Szablony komunikacji
    </h2>
    <p>
      To wyłącznie edytor treści i podgląd. Nie wysyła SMS, e-maili ani powiadomień push i nie łączy się z dostawcami.
    </p>
    <p
      v-if="error"
      role="alert"
    >
      {{ error }}
    </p>
    <p
      v-if="notice"
      role="status"
    >
      {{ notice }}
    </p>
    <button
      v-if="props.canManage"
      type="button"
      class="button primary"
      :disabled="busy"
      @click="edit()"
    >
      Nowy szablon
    </button>
    <p v-if="loading">
      Wczytywanie…
    </p>
    <ul>
      <li
        v-for="row in rows"
        :key="row.id"
      >
        {{ row.name }} · {{ row.channel }} · v{{ row.version }}
        <template v-if="props.canManage">
          <button
            type="button"
            :disabled="busy"
            @click="edit(row)"
          >
            Edytuj
          </button>
          <button
            type="button"
            :disabled="busy"
            @click="archive(row)"
          >
            Archiwizuj
          </button>
        </template>
      </li>
    </ul>
    <form
      v-if="draft"
      class="sales-fields"
      @submit.prevent="save"
    >
      <label>
        Nazwa
        <input
          v-model="draft.name"
          maxlength="120"
          required
        >
      </label>
      <label>
        Kanał szablonu
        <select v-model="draft.channel">
          <option value="email">E-mail (treść)</option>
          <option value="sms">SMS (treść)</option>
          <option value="phone">Telefon (skrypt)</option>
          <option value="other">Inny</option>
        </select>
      </label>
      <label v-if="draft.channel === 'email'">
        Temat
        <input
          v-model="draft.subject"
          maxlength="200"
        >
      </label>
      <label>
        Treść
        <textarea
          v-model="draft.body"
          maxlength="10000"
          rows="7"
          required
        />
      </label>
      <p>
        Dozwolone placeholdery:
        <code
          v-for="placeholder in allowlist"
          :key="placeholder"
        >
          &#123;&#123;{{ placeholder }}&#125;&#125;
        </code>
      </p>
      <div
        v-for="placeholder in allowlist"
        :key="placeholder"
      >
        <label>
          {{ placeholder }}
          <input
            v-model="values[placeholder]"
            maxlength="500"
          >
        </label>
      </div>
      <button
        type="button"
        class="button ghost"
        :disabled="busy || !draft.body.trim()"
        @click="renderPreview"
      >
        Podgląd
      </button>
      <button
        type="submit"
        class="button primary"
        :disabled="busy || !draft.name.trim() || !draft.body.trim()"
      >
        Zapisz szablon
      </button>
      <button
        type="button"
        class="button ghost"
        :disabled="busy"
        @click="draft = null; preview = null"
      >
        Anuluj
      </button>
    </form>
    <section
      v-if="preview"
      aria-label="Podgląd szablonu"
    >
      <h3>
        Podgląd — bez wysyłki
      </h3>
      <strong>
        {{ preview.subject }}
      </strong>
      <pre>
        {{ preview.body }}
      </pre>
    </section>
  </section>
</template>

<style scoped>
.sales-fields {
  display: grid;
  gap: .7rem;
}

.sales-fields label {
  display: grid;
  gap: .3rem;
}

textarea {
  max-width: 100%;
  padding: .5rem;
}

pre {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
