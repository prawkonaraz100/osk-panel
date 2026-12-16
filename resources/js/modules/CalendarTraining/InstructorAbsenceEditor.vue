<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { localMinute, zonedInstant } from './warsawTime'

type Interval = { starts_at: string; ends_at: string }
type Instructor = { id: string; first_name: string; last_name: string }
type Draft = { start: string; end: string; original?: Interval }
type Conflict = { kind: string; id: string; starts_at: string; ends_at: string; status: string | null }

const props = defineProps<{ instructors: Instructor[]; disabled: boolean; organizationTimezone: string; initialInstructorId?: string | null }>()
const emit = defineEmits<{ busy: [value: boolean] }>()
const instructorId = ref('')
const loadedId = ref('')
const rows = ref<Draft[]>([])
const snapshot = ref('')
const busy = ref(false)
const error = ref('')
const notice = ref('')
const conflicts = ref<Conflict[]>([])
const previewKey = ref('')
const previewBusy = ref(false)
const dirty = computed(() => JSON.stringify(rows.value) !== snapshot.value)

function path(): string {
  return '/api/v1/instructors/' + encodeURIComponent(instructorId.value) + '/absences'
}
function setBusy(value: boolean): void {
  busy.value = value
  emit('busy', value)
}
function accept(intervals: Interval[]): void {
  rows.value = intervals.map(interval => ({
    start: localMinute(interval.starts_at, props.organizationTimezone), end: localMinute(interval.ends_at, props.organizationTimezone), original: interval,
  }))
  snapshot.value = JSON.stringify(rows.value)
}
function failure(cause: unknown): void {
  if (cause instanceof ApiError && cause.status === 422) {
    error.value = 'Nie zapisano nieobecności. Sprawdź daty i rozwiąż kolizje z istniejącymi terminami lub wydarzeniami.'
  } else {
    error.value = 'Nie udało się potwierdzić operacji. Wczytaj dane ponownie.'
  }
}
async function load(): Promise<void> {
  if (busy.value || props.disabled) return
  loadedId.value = ''
  rows.value = []
  snapshot.value = ''
  notice.value = ''
  error.value = ''
  if (!instructorId.value) return
  setBusy(true)
  try {
    const { data } = await api<{ intervals: Interval[] }>(path())
    accept(data.intervals)
    loadedId.value = instructorId.value
  } catch (cause) {
    failure(cause)
  } finally {
    setBusy(false)
  }
}
function clearPreview(): void {
  conflicts.value = []
  previewKey.value = ''
  notice.value = ''
}
async function previewConflicts(row: Draft, index: number): Promise<void> {
  const from = instant(row.start, row.original?.starts_at)
  const to = instant(row.end, row.original?.ends_at)
  if (!from || !to || Date.parse(from) >= Date.parse(to)) {
    error.value = 'Wprowadź poprawny przedział czasu przed sprawdzeniem kolizji.'
    return
  }
  previewBusy.value = true
  error.value = ''
  clearPreview()
  try {
    const query = new URLSearchParams({ preview: '1', from, to })
    const { data } = await api<{ conflicts: Conflict[]; truncated: boolean }>(path() + '?' + query.toString())
    conflicts.value = data.conflicts
    previewKey.value = String(index) + ':' + row.start + ':' + row.end
    if (data.truncated) notice.value = 'Pokazano pierwsze 100 kolizji. Zawęź przedział, aby zobaczyć pozostałe.'
    else notice.value = data.conflicts.length === 0 ? 'Brak istniejących kolizji w wybranym przedziale.' : 'Znaleziono istniejące terminy wymagające ręcznego rozwiązania.'
  } catch (cause) {
    failure(cause)
  } finally {
    previewBusy.value = false
  }
}
function conflictLabel(kind: string): string {
  if (kind === 'driving_lesson') return 'Jazda'
  if (kind === 'calendar_event') return 'Wydarzenie kalendarza'
  if (kind === 'group_training_session') return 'Zajęcia grupowe'
  if (kind === 'availability_booking') return 'Rezerwacja terminu'
  if (kind === 'available_slot') return 'Opublikowany wolny termin'
  return 'Zajęty zasób'
}
function instant(value: string, original?: string): string | null {
  if (original && localMinute(original, props.organizationTimezone) === value) return original
  return zonedInstant(value, props.organizationTimezone)?.replace('.000Z', '+00:00') ?? null
}
onMounted(() => {
  if (!props.initialInstructorId) return
  instructorId.value = props.initialInstructorId
  void load()
})

async function save(): Promise<void> {
  if (busy.value || props.disabled || !loadedId.value || loadedId.value !== instructorId.value || !dirty.value) return
  notice.value = ''
  error.value = ''
  const intervals: Interval[] = []
  for (const row of rows.value) {
    const start = instant(row.start, row.original?.starts_at)
    const end = instant(row.end, row.original?.ends_at)
    if (!start || !end || Date.parse(start) >= Date.parse(end)) {
      error.value = 'Wprowadź poprawne, jednoznaczne daty i godziny. Koniec musi być późniejszy niż początek.'
      return
    }
    intervals.push({ starts_at: start, ends_at: end })
  }
  if (!window.confirm('Zapisać zmiany nieobecności? Istniejące rezerwacje nie zostaną automatycznie anulowane.')) return
  setBusy(true)
  try {
    const { data } = await api<{ intervals: Interval[] }>(path(), {
      method: 'PUT',
      body: JSON.stringify({ intervals }),
    })
    accept(data.intervals)
    notice.value = 'Nieobecności zapisane.'
  } catch (cause) {
    failure(cause)
    if (!(cause instanceof ApiError && cause.status === 422)) loadedId.value = ''
  } finally {
    setBusy(false)
  }
}
</script>

<template>
  <section
    class="absence-editor"
    data-testid="instructor-absence-editor"
  >
    <h3>Urlopy i nieobecności</h3>
    <p>Godziny w strefie czasowej szkoły. Zapis blokuje nowe kolidujące terminy, ale nie anuluje istniejących rezerwacji.</p>
    <label>
      Instruktor nieobecności
      <select
        v-model="instructorId"
        :disabled="busy || disabled || (loadedId !== '' && dirty)"
        @change="load"
      >
        <option value="">
          Wybierz instruktora
        </option>
        <option
          v-for="item in instructors"
          :key="item.id"
          :value="item.id"
        >
          {{ item.first_name }} {{ item.last_name }}
        </option>
      </select>
    </label>
    <button
      type="button"
      :disabled="busy || disabled || !instructorId"
      @click="load"
    >
      Wczytaj nieobecności ponownie
    </button>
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
    <form
      v-if="loadedId && loadedId === instructorId"
      @submit.prevent="save"
    >
      <fieldset :disabled="busy || disabled">
        <p v-if="!rows.length">
          Brak zapisanych nieobecności.
        </p>
        <div
          v-for="(row, index) in rows"
          :key="index"
          class="absence-row"
          data-testid="absence-interval"
        >
          <label>
            Początek nieobecności
            <input
              v-model="row.start"
              type="datetime-local"
              required
              @input="clearPreview"
            >
          </label>
          <label>
            Koniec nieobecności
            <input
              v-model="row.end"
              type="datetime-local"
              required
              @input="clearPreview"
            >
          </label>
          <button
            type="button"
            @click="rows.splice(index, 1); clearPreview()"
          >
            Usuń nieobecność
          </button>
          <button
            type="button"
            :disabled="busy || previewBusy || !row.start || !row.end"
            @click="previewConflicts(row, index)"
          >
            {{ previewBusy ? 'Sprawdzanie…' : 'Sprawdź kolizje' }}
          </button>
        </div>
        <section
          v-if="previewKey !== ''"
          class="absence-conflicts"
          aria-live="polite"
        >
          <h4>Istniejące terminy w przedziale</h4>
          <p v-if="!conflicts.length">
            Nie znaleziono kolizji.
          </p>
          <ul v-else>
            <li
              v-for="item in conflicts"
              :key="item.kind + ':' + item.id"
            >
              <strong>{{ conflictLabel(item.kind) }}</strong>
              <span> · {{ new Intl.DateTimeFormat('pl-PL', { dateStyle: 'short', timeStyle: 'short', timeZone: props.organizationTimezone }).format(new Date(item.starts_at)) }}–{{ new Intl.DateTimeFormat('pl-PL', { dateStyle: 'short', timeStyle: 'short', timeZone: props.organizationTimezone }).format(new Date(item.ends_at)) }}</span>
              <span v-if="item.status"> · {{ item.status }}</span>
            </li>
          </ul>
          <p>
            Kolizje trzeba rozwiązać ręcznie w grafiku. Podgląd nie przesuwa ani nie anuluje zajęć.
          </p>
        </section>
        <button
          type="button"
          :disabled="rows.length >= 100"
          @click="rows.push({ start: '', end: '' })"
        >
          Dodaj nieobecność
        </button>
        <button
          class="button primary"
          type="submit"
          :disabled="!dirty"
        >
          Zapisz nieobecności
        </button>
      </fieldset>
    </form>
  </section>
</template>

<style scoped>
.absence-editor { border: 1px solid #dfe3e8; padding: 14px; margin: 12px 0; }
.absence-editor fieldset { border: 0; padding: 12px 0; }
.absence-row { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; margin-bottom: 12px; }
.absence-editor button { margin-right: 8px; }
</style>
