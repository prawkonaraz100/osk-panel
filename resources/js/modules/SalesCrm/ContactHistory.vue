<script setup lang="ts">
import { ref, watch } from 'vue'
import { api } from '../ResourcesCore/api'
import { salesCrmReadFailure, type SalesCrmReadFailure } from './salesCrmErrors'
import { channels, directions, outcomes, reasons } from './contactLabels'
import { formatOrganizationDateTime, organizationLocalDateTimeToInstant, organizationLocalDateTimeValue } from './sales-crm-time.js'

type Entry = {
  id: string; occurred_at: string; recorded_at: string; actor_membership_id: string; is_self: boolean
  channel: string; direction: string; outcome: string; follow_up_at: string | null
  corrects_id: string | null; replaced_by: string | null; correction_reason: string | null
}
type History = { data: Entry[]; page: number; last_page: number; total: number }
const props = defineProps<{
  leadId: string; version: number; busy: boolean; editable: boolean; withdrawn: boolean
  members: { id: string; label: string }[]
  organizationTimezone: string
}>()
const emit = defineEmits<{ record: [payload: Record<string, unknown>] }>()
const open = ref(false)
const history = ref<History>()
const loading = ref(false)
const error = ref<SalesCrmReadFailure | null>(null)
const draft = ref<ReturnType<typeof form>>()
const draftError = ref('')
const time = (value: string) => formatOrganizationDateTime(value, props.organizationTimezone)
function form(entry?: Entry) {
  draftError.value = ''
  const defaultOccurredAt = new Date()
  defaultOccurredAt.setSeconds(0, 0)
  return {
    occurred: organizationLocalDateTimeValue(entry?.occurred_at ?? defaultOccurredAt.toISOString(), props.organizationTimezone),
    channel: entry?.channel ?? '', direction: entry?.direction ?? '', outcome: entry?.outcome ?? '',
    next: entry?.follow_up_at ? organizationLocalDateTimeValue(entry.follow_up_at, props.organizationTimezone) : '', schedule: false,
    previous: entry?.id ?? '', reason: '',
  }
}
let sequence = 0
let failedPage = 1
async function read(page = 1) {
  const request = ++sequence
  error.value = null
  failedPage = page
  loading.value = true
  history.value = undefined
  try {
    const result = await api<History>('/api/v1/sales/leads/' + props.leadId + '/contacts?page=' + page)
    if (request === sequence) history.value = result.data
  } catch (caught: unknown) {
    if (request === sequence) error.value = salesCrmReadFailure(caught, 'historii kontaktów')
  } finally {
    if (request === sequence) loading.value = false
  }
}
watch(() => props.leadId, () => {
  sequence++
  history.value = undefined
  error.value = null
  draft.value = undefined
  if (open.value) void read()
})
watch(() => props.version, () => {
  draft.value = undefined
  draftError.value = ''
  if (open.value) void read()
})
function save() {
  const d = draft.value
  if (!d) return
  const occurredAt = organizationLocalDateTimeToInstant(d.occurred, props.organizationTimezone)
  if (!occurredAt) {
    draftError.value = 'Podany czas zdarzenia nie istnieje lub występuje dwukrotnie w strefie czasowej OSK. Wybierz jednoznaczną godzinę.'
    return
  }
  const followUpAt = d.next ? organizationLocalDateTimeToInstant(d.next, props.organizationTimezone) : null
  if (d.next && !followUpAt) {
    draftError.value = 'Dalszy termin nie istnieje lub występuje dwukrotnie w strefie czasowej OSK. Wybierz jednoznaczną godzinę.'
    return
  }
  draftError.value = ''
  emit('record', {
    occurred_at: occurredAt, channel: d.channel, direction: d.direction, outcome: d.outcome,
    follow_up_at: followUpAt,
    schedule: !!followUpAt && d.schedule, corrects_id: d.previous || null, correction_reason: d.reason || null,
  })
}
function operator(row: Entry) {
  return row.is_self ? 'Ty' : props.members.find(m => m.id === row.actor_membership_id)?.label ?? 'Operator ' + row.actor_membership_id.slice(-8)
}
</script>

<template>
  <section
    aria-label="Historia kontaktów"
    :aria-busy="loading"
  >
    <button
      type="button"
      class="button ghost"
      :aria-expanded="open"
      :disabled="busy || loading"
      @click="open = !open; if (open) read()"
    >
      Historia kontaktów
    </button>
    <template v-if="open">
      <p>Wpisy od najnowszego zapisu. Wszystkie czasy są prezentowane i wprowadzane w strefie czasowej OSK: {{ props.organizationTimezone }}. Otwarcie telefonu lub poczty nie zapisuje kontaktu.</p>
      <p v-if="loading">
        Wczytywanie…
      </p>
      <div
        v-if="error"
        class="notice error"
      >
        <p role="alert">
          {{ error.message }}
        </p>
        <button
          v-if="error.retryable"
          type="button"
          :disabled="loading || busy"
          @click="read(failedPage)"
        >
          Ponów odczyt historii
        </button>
      </div>
      <button
        v-if="editable && history && !draft"
        type="button"
        class="button primary"
        :disabled="busy"
        @click="draft = form()"
      >
        Dodaj wpis kontaktu
      </button>
      <form
        v-if="draft && editable"
        @submit.prevent="save"
      >
        <p
          v-if="draftError"
          role="alert"
          class="notice error"
        >
          {{ draftError }}
        </p>
        <fieldset :disabled="busy">
          <legend>{{ draft.previous ? 'Korekta wpisu ' + draft.previous.slice(-8) : 'Nowy wpis' }}</legend>
          <label>Czas zdarzenia
            <input
              v-model="draft.occurred"
              type="datetime-local"
              step="1"
              required
              @input="draftError = ''"
            >
          </label>
          <label>Kanał zdarzenia
            <select
              v-model="draft.channel"
              required
            >
              <option value="">Wybierz</option>
              <option
                v-for="(label, code) in channels"
                :key="code"
                :value="code"
              >
                {{ label }}
              </option>
            </select>
          </label>
          <label>Kierunek
            <select
              v-model="draft.direction"
              required
            >
              <option value="">Wybierz</option>
              <option
                v-for="(label, code) in directions"
                :key="code"
                :value="code"
              >
                {{ label }}
              </option>
            </select>
          </label>
          <label>Wynik kontaktu
            <select
              v-model="draft.outcome"
              required
            >
              <option value="">Wybierz</option>
              <option
                v-for="(label, code) in outcomes"
                :key="code"
                :value="code"
              >
                {{ label }}
              </option>
            </select>
          </label>
          <label v-if="draft.previous">Powód korekty
            <select
              v-model="draft.reason"
              required
            >
              <option value="">Wybierz</option>
              <option
                v-for="(label, code) in reasons"
                :key="code"
                :value="code"
              >
                {{ label }}
              </option>
            </select>
          </label>
          <label>Dalszy termin po zdarzeniu
            <input
              v-model="draft.next"
              type="datetime-local"
              step="1"
              @input="draftError = ''"
            >
          </label>
          <label v-if="draft.next && !withdrawn">
            <input
              v-model="draft.schedule"
              type="checkbox"
            >
            Ustaw też jako bieżący termin zapytania
          </label>
          <button
            type="submit"
            class="button primary"
          >
            Zapisz wpis
          </button>
          <button
            type="button"
            @click="draft = undefined; draftError = ''"
          >
            Porzuć wpis
          </button>
        </fieldset>
      </form>
      <template v-if="history">
        <p v-if="!history.total">
          Brak wpisów kontaktu.
        </p>
        <ol>
          <li
            v-for="row in history.data"
            :key="row.id"
          >
            <strong>{{ time(row.occurred_at) }} · {{ outcomes[row.outcome] }}</strong>
            <div>{{ channels[row.channel] }} · {{ directions[row.direction] }}</div>
            <div v-if="row.follow_up_at">
              Dalszy termin: {{ time(row.follow_up_at) }}
            </div>
            <small>Wpis {{ row.id.slice(-8) }} · {{ operator(row) }} · zapisano {{ time(row.recorded_at) }}</small>
            <div v-if="row.corrects_id && row.correction_reason">
              Korekta wpisu {{ row.corrects_id.slice(-8) }} · {{ reasons[row.correction_reason] }}
            </div>
            <div v-if="row.replaced_by">
              Zastąpiono wpisem {{ row.replaced_by.slice(-8) }}
            </div>
            <button
              v-else-if="editable && !draft"
              type="button"
              :disabled="busy"
              @click="draft = form(row)"
            >
              Skoryguj wpis
            </button>
          </li>
        </ol>
        <div v-if="history.last_page > 1">
          <button
            type="button"
            :disabled="busy || !!draft || history.page === 1"
            @click="read(history.page - 1)"
          >
            Nowsze wpisy
          </button>
          {{ history.page }} / {{ history.last_page }}
          <button
            type="button"
            :disabled="busy || !!draft || history.page === history.last_page"
            @click="read(history.page + 1)"
          >
            Starsze wpisy
          </button>
        </div>
      </template>
    </template>
  </section>
</template>

<style scoped>
fieldset, li { display: grid; gap: 0.6rem; margin-block: 0.75rem; min-width: 0; }
fieldset label { display: grid; gap: 0.3rem; }
input, select { min-width: 0; max-width: 100%; padding: 0.45rem; }
</style>
