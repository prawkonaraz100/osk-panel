<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { localMinute, zonedInstant } from './warsawTime'

type Interval = { starts_at: string; ends_at: string }
type Instructor = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Vehicle = { id: string; make: string; model: string; registration_number: string; archived_at: string | null }
type Location = { id: string; name: string; archived_at: string | null }
type Draft = { start: string; end: string; original?: Interval }
type Conflict = { kind: string; id: string; starts_at: string; ends_at: string; status: string | null }
type LessonResolution = {
  training_session_id: string
  version: number
  start: string
  end: string
  instructor_id: string
  vehicle_id: string | null
  location_id: string | null
  name: string | null
  original_starts_at: string
  original_ends_at: string
}

const props = defineProps<{
  instructors: Instructor[]
  vehicles: Vehicle[]
  locations: Location[]
  disabled: boolean
  organizationTimezone: string
  initialInstructorId?: string | null
}>()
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
const resolvedLessons = ref<LessonResolution[]>([])
const resolutionBlocked = ref('')
const resolutionReady = computed(() => previewKey.value !== ''
  && conflicts.value.length > 0
  && resolutionBlocked.value === ''
  && resolvedLessons.value.length === conflicts.value.filter(item => item.kind === 'driving_lesson').length)
const activeInstructors = computed(() => props.instructors.filter(item => item.archived_at === null))
const activeVehicles = computed(() => props.vehicles.filter(item => item.archived_at === null))
const activeLocations = computed(() => props.locations.filter(item => item.archived_at === null))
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
  resolvedLessons.value = []
  resolutionBlocked.value = ''
  previewKey.value = ''
  notice.value = ''
}
async function previewConflicts(): Promise<void> {
  if (!rows.value.length) {
    error.value = 'Dodaj co najmniej jedną nieobecność przed sprawdzeniem kolizji.'
    return
  }
  previewBusy.value = true
  error.value = ''
  clearPreview()
  try {
    const combined = new Map<string, Conflict>()
    let truncated = false
    for (const row of rows.value) {
      const from = instant(row.start, row.original?.starts_at)
      const to = instant(row.end, row.original?.ends_at)
      if (!from || !to || Date.parse(from) >= Date.parse(to)) {
        throw new Error('Wprowadź poprawne przedziały czasu. Koniec musi być późniejszy niż początek.')
      }
      const query = new URLSearchParams({ preview: '1', from, to })
      const { data } = await api<{ conflicts: Conflict[]; truncated: boolean }>(path() + '?' + query.toString())
      truncated = truncated || data.truncated
      for (const item of data.conflicts) combined.set(item.kind + ':' + item.id, item)
    }
    conflicts.value = [...combined.values()].sort((a, b) => a.starts_at.localeCompare(b.starts_at))
    previewKey.value = JSON.stringify(rows.value)
    if (truncated) {
      resolutionBlocked.value = 'Podgląd przekroczył limit 100 kolizji dla co najmniej jednego przedziału. Zawęź nieobecność i sprawdź ponownie.'
    } else if (conflicts.value.some(item => item.kind !== 'driving_lesson')) {
      resolutionBlocked.value = 'W przedziale są także wydarzenia, zajęcia grupowe lub opublikowane terminy. Tych pozycji nie przenosimy w tym planie; rozwiąż je osobno.'
    } else if (conflicts.value.length > 20) {
      resolutionBlocked.value = 'Plan obejmuje więcej niż 20 jazd. Podziel nieobecność na mniejsze zakresy.'
    } else if (conflicts.value.length > 0) {
      resolvedLessons.value = await Promise.all(conflicts.value.map(async item => {
        const { data } = await api<{
          source_id: string
          version: number
          starts_at: string
          ends_at: string
          instructor_id: string
          vehicle_id: string | null
          location_id: string | null
          name: string | null
        }>('/api/v1/calendar/driving-lessons/' + encodeURIComponent(item.id))
        return {
          training_session_id: data.source_id,
          version: data.version,
          start: localMinute(data.starts_at, props.organizationTimezone),
          end: localMinute(data.ends_at, props.organizationTimezone),
          instructor_id: data.instructor_id,
          vehicle_id: data.vehicle_id,
          location_id: data.location_id,
          name: data.name,
          original_starts_at: data.starts_at,
          original_ends_at: data.ends_at,
        }
      }))
      notice.value = 'Znaleziono jazdy. Wybierz dla każdej nowy termin i zasoby, a następnie zatwierdź cały plan razem z nieobecnością.'
    } else {
      notice.value = 'Brak kolizji w zapisanych przedziałach. Możesz zapisać nieobecności.'
    }
  } catch (cause) {
    if (cause instanceof Error && !(cause instanceof ApiError)) error.value = cause.message
    else failure(cause)
    clearPreview()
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

async function resolveAndSave(): Promise<void> {
  if (busy.value || props.disabled || !loadedId.value || loadedId.value !== instructorId.value || !resolutionReady.value) return
  error.value = ''
  notice.value = ''
  const intervals: Interval[] = []
  for (const row of rows.value) {
    const start = instant(row.start, row.original?.starts_at)
    const end = instant(row.end, row.original?.ends_at)
    if (!start || !end || Date.parse(start) >= Date.parse(end)) {
      error.value = 'Wprowadź poprawne przedziały czasu. Koniec musi być późniejszy niż początek.'
      return
    }
    intervals.push({ starts_at: start, ends_at: end })
  }
  const updates = []
  for (const lesson of resolvedLessons.value) {
    const startsAt = localMinute(lesson.original_starts_at, props.organizationTimezone) === lesson.start
      ? lesson.original_starts_at
      : zonedInstant(lesson.start, props.organizationTimezone)
    const endsAt = localMinute(lesson.original_ends_at, props.organizationTimezone) === lesson.end
      ? lesson.original_ends_at
      : zonedInstant(lesson.end, props.organizationTimezone)
    if (!startsAt || !endsAt || Date.parse(startsAt) >= Date.parse(endsAt) || !lesson.instructor_id) {
      error.value = 'Każda jazda wymaga poprawnego terminu i instruktora.'
      return
    }
    updates.push({
      training_session_id: lesson.training_session_id,
      version: lesson.version,
      starts_at: startsAt.replace('.000Z', '+00:00'),
      ends_at: endsAt.replace('.000Z', '+00:00'),
      instructor_id: lesson.instructor_id,
      vehicle_id: lesson.vehicle_id,
      location_id: lesson.location_id,
    })
  }
  if (!window.confirm('Przenieść wszystkie wskazane jazdy i zapisać nieobecności w jednej transakcji? Żadna zmiana nie zostanie wykonana częściowo.')) return
  setBusy(true)
  try {
    const { data } = await api<{ intervals: Interval[]; rescheduled_count: number }>('/api/v1/instructors/' + encodeURIComponent(instructorId.value) + '/absences/resolve', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({ intervals, updates }),
    })
    accept(data.intervals)
    clearPreview()
    notice.value = 'Zapisano nieobecność i atomowo przeplanowano ' + data.rescheduled_count + ' jazd.'
  } catch (cause) {
    failure(cause)
    if (!(cause instanceof ApiError && cause.status === 409)) loadedId.value = ''
  } finally {
    setBusy(false)
  }
}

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
    clearPreview()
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
          <p
            v-if="resolutionBlocked"
            role="alert"
          >
            {{ resolutionBlocked }}
          </p>
          <section
            v-if="resolvedLessons.length"
            class="absence-resolution-plan"
          >
            <h4>Plan przełożenia jazd</h4>
            <p>Każda zmiana jest jawna. Zapis jazd i nieobecności nastąpi razem albo nie nastąpi wcale.</p>
            <article
              v-for="lesson in resolvedLessons"
              :key="lesson.training_session_id"
              class="absence-resolution-row"
            >
              <strong>{{ lesson.name || 'Jazda praktyczna' }} · {{ lesson.training_session_id.slice(0, 8) }}</strong>
              <label>
                Nowy początek
                <input
                  v-model="lesson.start"
                  type="datetime-local"
                  required
                >
              </label>
              <label>
                Nowy koniec
                <input
                  v-model="lesson.end"
                  type="datetime-local"
                  required
                >
              </label>
              <label>
                Instruktor
                <select
                  v-model="lesson.instructor_id"
                  data-testid="absence-resolution-instructor"
                  required
                >
                  <option
                    v-for="person in activeInstructors"
                    :key="person.id"
                    :value="person.id"
                  >
                    {{ person.first_name }} {{ person.last_name }}
                  </option>
                </select>
              </label>
              <label>
                Pojazd
                <select v-model="lesson.vehicle_id">
                  <option :value="null">Bez pojazdu</option>
                  <option
                    v-for="vehicle in activeVehicles"
                    :key="vehicle.id"
                    :value="vehicle.id"
                  >
                    {{ vehicle.make }} {{ vehicle.model }} · {{ vehicle.registration_number }}
                  </option>
                </select>
              </label>
              <label>
                Lokalizacja
                <select v-model="lesson.location_id">
                  <option :value="null">Bez zarządzanej lokalizacji</option>
                  <option
                    v-for="location in activeLocations"
                    :key="location.id"
                    :value="location.id"
                  >
                    {{ location.name }}
                  </option>
                </select>
              </label>
            </article>
          </section>
        </section>
        <button
          type="button"
          :disabled="rows.length >= 100"
          @click="rows.push({ start: '', end: '' }); clearPreview()"
        >
          Dodaj nieobecność
        </button>
        <button
          type="button"
          :disabled="busy || previewBusy || !rows.length"
          @click="previewConflicts"
        >
          {{ previewBusy ? 'Sprawdzanie kolizji…' : 'Sprawdź kolizje wszystkich nieobecności' }}
        </button>
        <button
          class="button primary"
          type="submit"
          :disabled="!dirty || (previewKey !== '' && conflicts.length > 0)"
        >
          Zapisz nieobecności
        </button>
        <button
          v-if="resolutionReady"
          class="button primary"
          type="button"
          :disabled="busy || previewBusy"
          @click="resolveAndSave"
        >
          Przenieś jazdy i zapisz nieobecności atomowo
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
.absence-resolution-plan { border: 1px solid #dfe3e8; border-radius: 8px; padding: 12px; margin: 12px 0; }
.absence-resolution-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; padding: 10px 0; border-top: 1px solid #e5e7eb; }
.absence-resolution-row strong { grid-column: 1 / -1; }
.absence-resolution-row label { display: grid; gap: 5px; font-size: 12px; }
.absence-resolution-row input, .absence-resolution-row select { min-width: 0; min-height: 40px; }
@media (max-width: 560px) { .absence-resolution-row { grid-template-columns: 1fr; } .absence-resolution-row strong { grid-column: 1; } }
</style>
