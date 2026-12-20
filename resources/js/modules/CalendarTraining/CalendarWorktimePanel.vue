<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api } from '../ResourcesCore/api'
import { addCalendarDays, groupEntriesByLocalDate, localMinute, mondayOfWeek, organizationLocalDate, zonedInstant } from './calendar-worktime-time.js'

type Entry = {
  id: string
  staff_profile_id: string
  staff_name: string
  starts_at: string
  ends_at: string
  elapsed_minutes: number
  break_minutes: number
  net_minutes: number
  status: 'recorded' | 'voided'
  version: number
  voided_at: string | null
}
type Result = {
  from: string
  to: string
  timezone: string
  data: Entry[]
  summary: { elapsed_minutes: number; break_minutes: number; net_minutes: number }
}
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const timezone = ref('Europe/Warsaw')
const from = ref('')
const to = ref('')
const staffId = ref('')
const result = ref<Result | null>(null)
const canManage = ref(false)
const staffOptions = ref<Array<{ id: string; first_name: string; last_name: string }>>([])
const form = ref({ staff_profile_id: '', starts_at: '', ends_at: '', break_minutes: 0 })
const editing = ref<Entry | null>(null)
const correctionReason = ref('operator_error')
const history = ref<Array<{ action: string; before: unknown; after: unknown; reason_code: string | null; created_at: string }>>([])
const historyEntry = ref<string | null>(null)
const hours = (minutes: number) => `${Math.floor(minutes / 60)} h ${minutes % 60} min`

const dayGroups = computed(() => groupEntriesByLocalDate(result.value?.data ?? [], timezone.value))
function formatDay(value: string): string {
  const [year, month, day] = value.split('-')
  return day + '.' + month + '.' + year
}
function navigateWeek(offset: number): void {
  const anchor = mondayOfWeek(from.value || organizationLocalDate(new Date(), timezone.value))
  from.value = addCalendarDays(anchor, offset * 7)
  to.value = addCalendarDays(from.value, 6)
  void load()
}
function currentWeek(): void {
  from.value = mondayOfWeek(organizationLocalDate(new Date(), timezone.value))
  to.value = addCalendarDays(from.value, 6)
  void load()
}
function localInput(value: string): string {
  return localMinute(value, timezone.value)
}
function format(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', {
    timeZone: timezone.value, dateStyle: 'short', timeStyle: 'short',
  }).format(new Date(value))
}
function intervalInstants(): { startsAt: string; endsAt: string } {
  const startsAt = zonedInstant(form.value.starts_at, timezone.value)
  const endsAt = zonedInstant(form.value.ends_at, timezone.value)
  if (!startsAt || !endsAt) {
    throw new Error(`Podaj jednoznaczne godziny w strefie ${timezone.value}. Nieistniejące lub powtórzone godziny zmiany czasu nie są akceptowane.`)
  }
  return { startsAt, endsAt }
}
async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const access = await api<{ can_view: boolean; can_manage: boolean; timezone: string }>('/api/v1/calendar/worktime/access')
    canManage.value = access.data.can_manage
    timezone.value = access.data.timezone
    if (!from.value || !to.value) {
      from.value = mondayOfWeek(organizationLocalDate(new Date(), timezone.value))
      to.value = addCalendarDays(from.value, 6)
    }
    const query = new URLSearchParams({ from: from.value, to: to.value })
    if (staffId.value.trim()) query.set('staff_id', staffId.value.trim())
    result.value = (await api<Result>(`/api/v1/calendar/worktime?${query}`)).data
    if (canManage.value && staffOptions.value.length === 0) {
      const staff = await api<{ data: Array<{ id: string; first_name: string; last_name: string }> }>('/api/v1/staff?per_page=100')
      staffOptions.value = staff.data.data
    }
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : 'Nie udało się pobrać ewidencji czasu pracy.'
  } finally {
    loading.value = false
  }
}
async function create(): Promise<void> {
  saving.value = true
  error.value = ''
  try {
    const interval = intervalInstants()
    await api('/api/v1/calendar/worktime', { method: 'POST', body: JSON.stringify({
      staff_profile_id: form.value.staff_profile_id,
      starts_at: interval.startsAt,
      ends_at: interval.endsAt,
      break_minutes: Number(form.value.break_minutes),
    }), idempotent: true })
    notice.value = 'Dodano przedział czasu pracy.'
    form.value = { staff_profile_id: '', starts_at: '', ends_at: '', break_minutes: 0 }
    await load()
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : 'Nie udało się dodać przedziału.'
  } finally {
    saving.value = false
  }
}
function beginCorrection(entry: Entry): void {
  editing.value = entry
  form.value = { staff_profile_id: entry.staff_profile_id, starts_at: localInput(entry.starts_at), ends_at: localInput(entry.ends_at), break_minutes: entry.break_minutes }
}
async function saveCorrection(): Promise<void> {
  if (!editing.value) return
  saving.value = true
  error.value = ''
  try {
    const interval = intervalInstants()
    await api(`/api/v1/calendar/worktime/${editing.value.id}`, {
      method: 'PATCH',
      headers: { 'If-Match': `"v${editing.value.version}"` },
      body: JSON.stringify({
        starts_at: interval.startsAt,
        ends_at: interval.endsAt,
        break_minutes: Number(form.value.break_minutes),
        reason_code: correctionReason.value,
      }),
    })
    editing.value = null
    notice.value = 'Zapisano korektę i historię audytową.'
    await load()
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : 'Nie udało się skorygować wpisu.'
  } finally {
    saving.value = false
  }
}
async function voidEntry(entry: Entry): Promise<void> {
  if (!window.confirm('Unieważnić ten wpis? Operacja jest terminalna i pozostawi historię.')) return
  saving.value = true
  error.value = ''
  try {
    await api(`/api/v1/calendar/worktime/${entry.id}/void`, {
      method: 'POST',
      headers: { 'If-Match': `"v${entry.version}"` },
      body: JSON.stringify({ reason_code: 'entered_in_error' }),
    })
    notice.value = 'Wpis unieważniono. Pozostaje widoczny w historii.'
    await load()
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : 'Nie udało się unieważnić wpisu.'
  } finally {
    saving.value = false
  }
}
async function showHistory(entry: Entry): Promise<void> {
  historyEntry.value = entry.id
  try {
    history.value = (await api<{ history: typeof history.value }>(`/api/v1/calendar/worktime/${entry.id}/history`)).data.history
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : 'Nie udało się pobrać historii.'
  }
}
const summary = computed(() => result.value ? ({ ...result.value.summary, recorded_count: result.value.data.filter((entry) => entry.status === 'recorded').length, voided_count: result.value.data.filter((entry) => entry.status === 'voided').length }) : null)
onMounted(load)
</script>


<template>
  <section
    class="worktime-panel"
    aria-labelledby="worktime-heading"
  >
    <header class="worktime-header">
      <div>
        <p class="eyebrow">
          Kalendarz · Personel
        </p>
        <h2 id="worktime-heading">
          Czas pracy
        </h2>
        <p>
          Operacyjne zestawienie zakończonych przedziałów pracy. Wszystkie daty i godziny są w strefie OSK: <strong>{{ timezone }}</strong>.
        </p>
      </div>
      <nav
        class="worktime-week-navigation"
        aria-label="Nawigacja tygodnia czasu pracy"
      >
        <button
          type="button"
          class="button"
          :disabled="loading"
          @click="navigateWeek(-1)"
        >
          Poprzedni tydzień
        </button>
        <strong>{{ from }} – {{ to }}</strong>
        <button
          type="button"
          class="button"
          :disabled="loading"
          @click="navigateWeek(1)"
        >
          Następny tydzień
        </button>
        <button
          type="button"
          class="button"
          :disabled="loading"
          @click="currentWeek"
        >
          Bieżący tydzień
        </button>
      </nav>
      <div class="worktime-range">
        <label>
          Od
          <input
            v-model="from"
            type="date"
            @change="load"
          >
        </label>
        <label>
          Do
          <input
            v-model="to"
            type="date"
            @change="load"
          >
        </label>
        <label>
          Pracownik ID
          <input
            v-model="staffId"
            type="text"
            placeholder="Wszystkie osoby"
          >
        </label>
        <button
          type="button"
          class="button"
          :disabled="loading"
          @click="load"
        >
          Filtruj
        </button>
      </div>
    </header>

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

    <div
      v-if="summary"
      class="worktime-summary"
    >
      <div>
        <span>Czas całkowity</span>
        <strong>{{ hours(summary.elapsed_minutes) }}</strong>
      </div>
      <div>
        <span>Przerwy</span>
        <strong>{{ hours(summary.break_minutes) }}</strong>
      </div>
      <div>
        <span>Czas netto</span>
        <strong>{{ hours(summary.net_minutes) }}</strong>
      </div>
      <div>
        <span>Wpisy</span>
        <strong>{{ summary.recorded_count }} aktywne · {{ summary.voided_count }} unieważnione</strong>
      </div>
    </div>

    <form
      v-if="canManage"
      class="worktime-entry-form"
      @submit.prevent="editing ? saveCorrection() : create()"
    >
      <h3>
        {{ editing ? 'Korekta wpisu' : 'Dodaj zakończony przedział pracy' }}
      </h3>
      <p class="worktime-timezone-note">
        Godziny wpisuj według czasu OSK ({{ timezone }}), niezależnie od strefy urządzenia. Godziny nieistniejące lub powtórzone podczas zmiany czasu wymagają wyboru innej, jednoznacznej godziny.
      </p>
      <label>
        Pracownik
        <select
          v-model="form.staff_profile_id"
          required
          :disabled="!!editing"
        >
          <option
            value=""
            disabled
          >
            Wybierz pracownika
          </option>
          <option
            v-for="person in staffOptions"
            :key="person.id"
            :value="person.id"
          >
            {{ person.first_name }} {{ person.last_name }}
          </option>
        </select>
      </label>
      <label>
        Od
        <input
          v-model="form.starts_at"
          type="datetime-local"
          required
        >
      </label>
      <label>
        Do
        <input
          v-model="form.ends_at"
          type="datetime-local"
          required
        >
      </label>
      <label>
        Przerwy (min)
        <input
          v-model.number="form.break_minutes"
          type="number"
          min="0"
          required
        >
      </label>
      <label v-if="editing">
        Powód korekty
        <select v-model="correctionReason">
          <option value="operator_error">Błąd operatora</option>
          <option value="source_document">Dokument źródłowy</option>
          <option value="supervisor_review">Weryfikacja przełożonego</option>
        </select>
      </label>
      <div class="worktime-actions">
        <button
          class="button primary"
          type="submit"
          :disabled="saving"
        >
          {{ editing ? 'Zapisz korektę' : 'Dodaj wpis' }}
        </button>
        <button
          v-if="editing"
          class="button"
          type="button"
          @click="editing = null"
        >
          Anuluj korektę
        </button>
      </div>
    </form>

    <div
      v-if="loading"
      role="status"
    >
      Ładowanie ewidencji…
    </div>
    <table
      v-else-if="result?.data.length"
      class="worktime-ledger-table"
    >
      <thead>
        <tr>
          <th>Pracownik</th>
          <th>Od</th>
          <th>Do</th>
          <th>Przerwy</th>
          <th>Netto</th>
          <th>Status</th>
          <th>Historia / akcje</th>
        </tr>
      </thead>
      <tbody
        v-for="group in dayGroups"
        :key="group.date"
        data-testid="worktime-day-group"
        :data-work-date="group.date"
      >
        <tr class="worktime-day-heading">
          <th
            colspan="7"
            scope="rowgroup"
          >
            <time :datetime="group.date">{{ formatDay(group.date) }}</time>
            <span>
              {{ hours(group.elapsed_minutes) }} całkowitego ·
              {{ hours(group.break_minutes) }} przerw ·
              {{ hours(group.net_minutes) }} netto ·
              {{ group.recorded_count }} aktywne · {{ group.voided_count }} unieważnione
            </span>
          </th>
        </tr>
        <tr
          v-for="entry in group.entries"
          :key="entry.id"
        >
          <td>{{ entry.staff_name }}</td>
          <td>{{ format(entry.starts_at) }}</td>
          <td>{{ format(entry.ends_at) }}</td>
          <td>{{ hours(entry.break_minutes) }}</td>
          <td>{{ hours(entry.net_minutes) }}</td>
          <td>{{ entry.status }}</td>
          <td class="worktime-actions">
            <button
              type="button"
              class="button"
              @click="showHistory(entry)"
            >
              Historia
            </button>
            <button
              v-if="canManage && entry.status === 'recorded'"
              type="button"
              class="button"
              @click="beginCorrection(entry)"
            >
              Koryguj
            </button>
            <button
              v-if="canManage && entry.status === 'recorded'"
              type="button"
              class="button"
              @click="voidEntry(entry)"
            >
              Unieważnij
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="!loading">
      Brak wpisów w wybranym okresie.
    </p>

    <section
      v-if="historyEntry"
      class="worktime-history"
    >
      <h3>Historia wpisu</h3>
      <ol>
        <li
          v-for="(event, index) in history"
          :key="index"
        >
          <strong>{{ event.action }}</strong>
          · {{ format(event.created_at) }}
          <span v-if="event.reason_code">
            ({{ event.reason_code }})
          </span>
          <pre>{{ JSON.stringify({ before: event.before, after: event.after }, null, 2) }}</pre>
        </li>
      </ol>
      <button
        type="button"
        class="button"
        @click="historyEntry = null"
      >
        Zamknij historię
      </button>
    </section>
    <p class="worktime-disclaimer">
      Zestawienie ma charakter operacyjny. Nie stanowi modułu płacowego ani deklaracji zgodności ustawowej.
    </p>
  </section>
</template>

<style scoped>
.worktime-panel { display:grid; gap:1rem; padding:1rem; }
.worktime-header,.worktime-range,.worktime-week-navigation,.worktime-summary,.worktime-actions { display:flex; flex-wrap:wrap; gap:.75rem; align-items:center; }
.worktime-week-navigation { justify-content:flex-start; }
.worktime-week-navigation strong { min-width:190px; text-align:center; font-variant-numeric:tabular-nums; }
.worktime-ledger-table { width:100%; border-collapse:collapse; }
.worktime-day-heading th { padding:.85rem .65rem; background:#f8fafc; text-align:left; border-top:1px solid #dfe4ea; }
.worktime-day-heading span { display:block; margin-top:.25rem; color:#64748b; font-size:.85rem; font-weight:400; }
.worktime-header { justify-content:space-between; }
.worktime-range label,.worktime-entry-form label { display:grid; gap:.25rem; }
.worktime-summary { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); }
.worktime-summary > div,.worktime-entry-form,.worktime-history { padding:1rem; border:1px solid #e5e7eb; border-radius:10px; }
.worktime-summary strong { display:block; font-size:1.15rem; }
.worktime-entry-form { display:flex; flex-wrap:wrap; gap:.75rem; align-items:end; }
.worktime-entry-form h3,.worktime-timezone-note { width:100%; }
.worktime-timezone-note { margin:0; color:#64748b; font-size:.85rem; }
.worktime-entry-form input,.worktime-range input,.worktime-entry-form select { min-width:150px; padding:.45rem; }
.worktime-actions { min-width:180px; }
.worktime-history pre { white-space:pre-wrap; font-size:.8rem; }
.worktime-disclaimer { color:#6b7280; font-size:.85rem; }
</style>
