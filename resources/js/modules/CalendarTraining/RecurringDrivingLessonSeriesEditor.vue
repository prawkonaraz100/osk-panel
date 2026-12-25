<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { zonedInstant } from './warsawTime'

type Student = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Instructor = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Vehicle = { id: string; make: string; model: string; registration_number: string; archived_at: string | null }
type Location = { id: string; name: string; archived_at: string | null }
type Course = { id: string; training_type: string; driving_category_code: string; training_stage: string; cancelled_at: string | null }
type Props = { students: Student[]; instructors: Instructor[]; vehicles: Vehicle[]; locations: Location[]; organizationTimezone: string }
const props = defineProps<Props>()
const emit = defineEmits<{ created: [] }>()
const open = ref(false)
const studentId = ref('')
const courseId = ref('')
const courses = ref<Course[]>([])
const date = ref('')
const time = ref('10:00')
const duration = ref(60)
const weeks = ref(4)
const weekdays = ref<number[]>([])
const weekdaysTouched = ref(false)
const weekdayOptions = [
  { value: 1, label: 'Pon' },
  { value: 2, label: 'Wt' },
  { value: 3, label: 'Śr' },
  { value: 4, label: 'Czw' },
  { value: 5, label: 'Pt' },
  { value: 6, label: 'Sob' },
  { value: 7, label: 'Niedz' },
]
const occurrenceDates = computed(() => {
  if (!date.value || weekdays.value.length === 0) return []
  const [year, month, day] = date.value.split('-').map(Number)
  const first = new Date(Date.UTC(year, month - 1, day))
  const firstWeekday = first.getUTCDay() || 7
  const monday = new Date(Date.UTC(year, month - 1, day - firstWeekday + 1))
  const selected = [...weekdays.value].sort((a, b) => a - b)
  const dates: string[] = []
  for (let week = 0; week < weeks.value; week++) {
    for (const weekday of selected) {
      const occurrence = new Date(monday.getTime() + (week * 7 + weekday - 1) * 86_400_000)
      const localDate = [occurrence.getUTCFullYear(), String(occurrence.getUTCMonth() + 1).padStart(2, '0'), String(occurrence.getUTCDate()).padStart(2, '0')].join('-')
      if (localDate >= date.value) dates.push(localDate)
    }
  }
  return dates
})
const instructorId = ref('')
const vehicleId = ref('')
const locationId = ref('')
const loadingCourses = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
type SeriesPreflightResponse = { available: boolean; blocked: boolean; conflicts: Array<{ resource: string; starts_at: string; ends_at: string }>; document_checks: { blocked: boolean; blockers: Array<{ message: string }>; warnings: Array<{ message: string }> } }
type SeriesPreflightRow = SeriesPreflightResponse & { date: string }
const previewRows = ref<SeriesPreflightRow[]>([])
const previewBusy = ref(false)
const previewSignature = ref('')
const activeCourses = computed(() => courses.value.filter(course => !course.cancelled_at))
watch(() => props.organizationTimezone, timezone => {
  date.value = new Intl.DateTimeFormat('sv-SE', { timeZone: timezone }).format(new Date())
}, { immediate: true })
function weekdayForDate(value: string): number | null {
  if (value.length !== 10 || value[4] !== '-' || value[7] !== '-') return null
  return new Date(value + 'T00:00:00Z').getUTCDay() || 7
}
function defaultWeekdays(value: string): number[] {
  const weekday = weekdayForDate(value)
  return weekday === null ? [] : [weekday]
}
watch(date, value => {
  if (!weekdaysTouched.value && value) weekdays.value = defaultWeekdays(value)
})
// The timezone watcher above initializes date before this watcher is registered.
// Seed the default weekday explicitly so opening the form on the already-selected
// date never leaves the weekday set empty.
if (date.value) weekdays.value = defaultWeekdays(date.value)

function reset(): void {
  studentId.value = ''
  courseId.value = ''
  courses.value = []
  time.value = '10:00'
  duration.value = 60
  weeks.value = 4
  weekdaysTouched.value = false
  weekdays.value = defaultWeekdays(date.value)
  instructorId.value = ''
  vehicleId.value = ''
  locationId.value = ''
  error.value = ''
  notice.value = ''
}
let courseRequestSequence = 0

async function loadCourses(event: Event): Promise<void> {
  const selectedStudentId = (event.currentTarget as HTMLSelectElement).value
  const requestSequence = ++courseRequestSequence
  studentId.value = selectedStudentId
  courseId.value = ''
  courses.value = []
  error.value = ''
  if (!selectedStudentId) {
    loadingCourses.value = false
    return
  }

  loadingCourses.value = true
  try {
    const result = await api<Course[]>(`/api/v1/students/${encodeURIComponent(selectedStudentId)}/course-enrollments`)
    if (requestSequence !== courseRequestSequence) return
    courses.value = result.data
    if (activeCourses.value.length === 1) courseId.value = activeCourses.value[0].id
  } catch (cause) {
    if (requestSequence === courseRequestSequence) {
      error.value = cause instanceof ApiError ? cause.message : 'Nie udało się pobrać aktywnych kursów.'
    }
  } finally {
    if (requestSequence === courseRequestSequence) loadingCourses.value = false
  }
}
function localEnd(): string | null {
  const [year, month, day] = date.value.split('-').map(Number)
  const [hour, minute] = time.value.split(':').map(Number)
  if (![year, month, day, hour, minute].every(Number.isFinite)) return null
  const end = new Date(Date.UTC(year, month - 1, day, hour, minute) + duration.value * 60_000)
  if (end.getUTCFullYear() !== year || end.getUTCMonth() !== month - 1 || end.getUTCDate() !== day) return null
  return [end.getUTCFullYear(), String(end.getUTCMonth() + 1).padStart(2, '0'), String(end.getUTCDate()).padStart(2, '0')].join('-')
    + 'T' + String(end.getUTCHours()).padStart(2, '0') + ':' + String(end.getUTCMinutes()).padStart(2, '0')
}
function currentSignature(): string {
  return JSON.stringify([studentId.value, courseId.value, date.value, time.value, duration.value, weeks.value, [...weekdays.value].sort((a, b) => a - b), instructorId.value, vehicleId.value, locationId.value])
}
watch([studentId, courseId, date, time, duration, weeks, weekdays, instructorId, vehicleId, locationId], () => {
  previewRows.value = []
  previewSignature.value = ''
})

function localEndForDate(localDate: string): string | null {
  const [year, month, day] = localDate.split('-').map(Number)
  const [hour, minute] = time.value.split(':').map(Number)
  if (![year, month, day, hour, minute].every(Number.isFinite)) return null
  const end = new Date(Date.UTC(year, month - 1, day, hour, minute) + duration.value * 60_000)
  if (end.getUTCFullYear() !== year || end.getUTCMonth() !== month - 1 || end.getUTCDate() !== day) return null
  return [end.getUTCFullYear(), String(end.getUTCMonth() + 1).padStart(2, '0'), String(end.getUTCDate()).padStart(2, '0')].join('-')
    + 'T' + String(end.getUTCHours()).padStart(2, '0') + ':' + String(end.getUTCMinutes()).padStart(2, '0')
}

async function previewSeries(): Promise<void> {
  if (busy.value || previewBusy.value || !courseId.value || !instructorId.value) return
  error.value = ''
  notice.value = ''
  previewRows.value = []
  previewSignature.value = ''
  if (!localEndForDate(date.value) || duration.value < 15 || duration.value > 240
    || !Number.isInteger(duration.value) || weeks.value < 2 || weeks.value > 12 || !Number.isInteger(weeks.value)
    || weekdays.value.length === 0 || !weekdays.value.includes(new Date(date.value + 'T00:00:00Z').getUTCDay() || 7)) {
    error.value = 'Sprawdź datę, godzinę, długość 15–240 minut i liczbę 2–12 tygodni.'
    return
  }
  previewBusy.value = true
  const rows: SeriesPreflightRow[] = []
  try {
    for (const occurrenceDate of occurrenceDates.value) {
      const endCivil = localEndForDate(occurrenceDate)
      const startsAt = zonedInstant(occurrenceDate + 'T' + time.value, props.organizationTimezone)
      const endsAt = endCivil ? zonedInstant(endCivil, props.organizationTimezone) : null
      if (!startsAt || !endsAt) throw new Error('Termin wypada w niejednoznacznej lub nieistniejącej godzinie lokalnej. Zaplanuj tę datę osobno.')
      const result = await api<SeriesPreflightResponse>('/api/v1/calendar/driving-lessons/preflight', {
        method: 'POST',
        body: JSON.stringify({
          course_enrollment_id: courseId.value,
          starts_at: startsAt,
          ends_at: endsAt,
          instructor_id: instructorId.value,
          vehicle_id: vehicleId.value || null,
          location_id: locationId.value || null,
        }),
      })
      rows.push({ date: occurrenceDate, ...result.data })
      previewRows.value = [...rows]
    }
    previewSignature.value = currentSignature()
    if (rows.every(row => row.available && !row.blocked && !row.document_checks.blocked)) {
      notice.value = 'Wszystkie terminy są obecnie dostępne. Zapis ponownie sprawdzi konflikty atomowo.'
    } else {
      error.value = 'Co najmniej jeden termin ma konflikt lub blokadę. Cała seria pozostaje niezapisana.'
    }
  } catch (cause) {
    previewRows.value = rows
    error.value = cause instanceof ApiError ? cause.message : cause instanceof Error ? cause.message : 'Nie udało się sprawdzić wszystkich terminów.'
  } finally {
    previewBusy.value = false
  }
}

async function submit(): Promise<void> {
  if (busy.value || !courseId.value || !instructorId.value) return
  if (previewSignature.value !== currentSignature() || previewRows.value.length !== occurrenceDates.value.length) {
    error.value = 'Najpierw sprawdź wszystkie terminy serii.'
    return
  }
  if (!previewRows.value.every(row => row.available && !row.blocked && !row.document_checks.blocked)) {
    error.value = 'Nie można zapisać serii: podgląd zawiera konflikt lub blokadę.'
    return
  }
  error.value = ''
  notice.value = ''
  const startsAt = zonedInstant(date.value + 'T' + time.value, props.organizationTimezone)
  const endCivil = localEnd()
  const endsAt = endCivil ? zonedInstant(endCivil, props.organizationTimezone) : null
  if (!startsAt || !endsAt || duration.value < 15 || duration.value > 240
    || !Number.isInteger(duration.value) || weeks.value < 2 || weeks.value > 12 || !Number.isInteger(weeks.value)
    || weekdays.value.length === 0 || !weekdays.value.includes(new Date(date.value + 'T00:00:00Z').getUTCDay() || 7)) {
    error.value = 'Sprawdź datę, godzinę, długość 15–240 minut i liczbę 2–12 tygodni. Godzina nie może być niejednoznaczna ani nieistniejąca.'
    return
  }
  busy.value = true
  try {
    const { data } = await api<{ created: unknown[]; weeks: number }>('/api/v1/calendar/driving-lessons/series', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({
        course_enrollment_id: courseId.value,
        starts_at: startsAt,
        ends_at: endsAt,
        weeks: weeks.value,
        weekdays: [...weekdays.value].sort((a, b) => a - b),
        instructor_id: instructorId.value,
        vehicle_id: vehicleId.value || null,
        location_id: locationId.value || null,
      }),
    })
    notice.value = 'Utworzono ' + data.created.length + ' jazd w serii. Wszystkie terminy zostały zapisane atomowo.'
    emit('created')
    open.value = false
    reset()
  } catch (cause) {
    error.value = cause instanceof ApiError
      ? Object.values(cause.fields).flat()[0] ?? cause.message
      : 'Nie udało się utworzyć serii. Żadna jazda nie została zapisana.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="recurring-series">
    <button
      type="button"
      class="button"
      data-testid="open-recurring-series"
      @click="open = true"
    >
      Zaplanuj cykliczne jazdy
    </button>
    <div
      v-if="open"
      class="series-backdrop"
      role="presentation"
    >
      <section
        class="series-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="recurring-series-title"
      >
        <header>
          <h2 id="recurring-series-title">
            Cykliczne jazdy kursanta
          </h2>
          <button
            type="button"
            :disabled="busy || previewBusy"
            aria-label="Zamknij"
            @click="open = false"
          >
            ×
          </button>
        </header>
        <p>
          Utworzy jazdy praktyczne w wybrane dni tygodnia przez 2–12 tygodni, o tej samej godzinie w strefie {{ props.organizationTimezone }}.
          Cała seria zapisuje się albo nie zapisuje wcale. Konflikt dowolnego terminu blokuje całą serię.
        </p>
        <form
          data-testid="recurring-series-form"
          @submit.prevent="submit"
        >
          <label>
            Kursant
            <select
              v-model="studentId"
              data-testid="recurring-series-student"
              required
              :disabled="busy || previewBusy"
              @change="loadCourses"
            >
              <option value="">
                Wybierz kursanta
              </option>
              <option
                v-for="student in props.students.filter(item => !item.archived_at)"
                :key="student.id"
                :value="student.id"
              >
                {{ student.first_name }} {{ student.last_name }}
              </option>
            </select>
          </label>
          <label>
            Kurs
            <select
              v-model="courseId"
              aria-label="Kurs"
              required
              :disabled="busy || loadingCourses || !studentId"
            >
              <option value="">
                Wybierz aktywny kurs
              </option>
              <option
                v-for="course in activeCourses"
                :key="course.id"
                :value="course.id"
              >
                {{ course.driving_category_code }} · {{ course.training_type === 'basic' ? 'Podstawowy' : 'Uzupełniający' }} · {{ course.training_stage }}
              </option>
            </select>
          </label>
          <label>
            Instruktor
            <select
              v-model="instructorId"
              required
              :disabled="busy || previewBusy"
            >
              <option value="">
                Wybierz instruktora
              </option>
              <option
                v-for="item in props.instructors.filter(resource => !resource.archived_at)"
                :key="item.id"
                :value="item.id"
              >
                {{ item.first_name }} {{ item.last_name }}
              </option>
            </select>
          </label>
          <label>
            Data pierwszej jazdy
            <input
              v-model="date"
              type="date"
              required
              :disabled="busy || previewBusy"
            >
          </label>
          <fieldset
            class="weekday-picker"
            :disabled="busy || previewBusy"
          >
            <legend>Dni tygodnia (data pierwszej jazdy musi być zaznaczona)</legend>
            <label
              v-for="option in weekdayOptions"
              :key="option.value"
            >
              <input
                type="checkbox"
                :value="option.value"
                :checked="weekdays.includes(option.value)"
                @change="event => {
                  weekdaysTouched = true
                  const checked = (event.target as HTMLInputElement).checked
                  weekdays = checked
                    ? [...weekdays, option.value].sort((a, b) => a - b)
                    : weekdays.filter(day => day !== option.value)
                }"
              >
              {{ option.label }}
            </label>
          </fieldset>
          <label>
            Godzina rozpoczęcia
            <input
              v-model="time"
              type="time"
              required
              :disabled="busy || previewBusy"
            >
          </label>
          <label>
            Czas trwania (min)
            <input
              v-model.number="duration"
              type="number"
              min="15"
              max="240"
              step="15"
              required
              :disabled="busy || previewBusy"
            >
          </label>
          <label>
            Liczba tygodni
            <input
              v-model.number="weeks"
              type="number"
              min="2"
              max="12"
              step="1"
              required
              :disabled="busy || previewBusy"
            >
          </label>
          <label>
            Pojazd (opcjonalnie)
            <select
              v-model="vehicleId"
              :disabled="busy || previewBusy"
            >
              <option value="">
                Bez przypisanego pojazdu
              </option>
              <option
                v-for="item in props.vehicles.filter(resource => !resource.archived_at)"
                :key="item.id"
                :value="item.id"
              >
                {{ item.make }} {{ item.model }} · {{ item.registration_number }}
              </option>
            </select>
          </label>
          <label>
            Lokalizacja (opcjonalnie)
            <select
              v-model="locationId"
              :disabled="busy || previewBusy"
            >
              <option value="">
                Bez przypisanej lokalizacji
              </option>
              <option
                v-for="item in props.locations.filter(resource => !resource.archived_at)"
                :key="item.id"
                :value="item.id"
              >
                {{ item.name }}
              </option>
            </select>
          </label>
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
          <section
            v-if="previewRows.length"
            data-testid="recurring-series-preview"
            aria-live="polite"
          >
            <h3>
              Kontrola terminów ({{ previewRows.filter(row => row.available && !row.blocked && !row.document_checks.blocked).length }}/{{ occurrenceDates.length }} dostępnych)
            </h3>
            <ul>
              <li
                v-for="row in previewRows"
                :key="row.date"
              >
                <strong>{{ row.date }}</strong> —
                {{ row.available && !row.blocked && !row.document_checks.blocked ? 'Dostępny' : 'Konflikt / blokada' }}
                <span
                  v-for="(conflict, index) in row.conflicts"
                  :key="index"
                >
                  {{ conflict.resource }} {{ conflict.starts_at }}–{{ conflict.ends_at }}
                </span>
                <span
                  v-for="(blocker, index) in row.document_checks.blockers"
                  :key="'b' + index"
                >
                  {{ blocker.message }}
                </span>
                <span
                  v-for="(warning, index) in row.document_checks.warnings"
                  :key="'w' + index"
                >
                  {{ warning.message }}
                </span>
              </li>
            </ul>
          </section>
          <footer>
            <button
              type="button"
              :disabled="busy || previewBusy"
              @click="open = false"
            >
              Anuluj
            </button>
            <button
              type="button"
              :disabled="busy || previewBusy || loadingCourses || !courseId || !instructorId"
              @click="previewSeries"
            >
              {{ previewBusy ? 'Sprawdzanie…' : 'Sprawdź terminy' }}
            </button>
            <button
              class="button primary"
              type="submit"
              :disabled="busy || previewBusy || loadingCourses || previewSignature !== currentSignature() || previewRows.length !== occurrenceDates.length || !previewRows.every(row => row.available && !row.blocked && !row.document_checks.blocked)"
            >
              {{ busy ? 'Zapisywanie…' : 'Utwórz całą serię' }}
            </button>
          </footer>
        </form>
      </section>
    </div>
  </section>
</template>

<style scoped>
.recurring-series { margin: 12px 0; }
.series-backdrop { position: fixed; inset: 0; z-index: 80; display: grid; place-items: center; padding: 16px; background: rgb(0 0 0 / 45%); }
.series-dialog { width: min(620px, 100%); max-height: 90vh; overflow: auto; padding: 20px; border-radius: 12px; background: white; color: #17212b; box-shadow: 0 12px 48px rgb(0 0 0 / 24%); }
.series-dialog header, .series-dialog footer { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
.series-dialog form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.series-dialog label { display: grid; gap: 5px; }
.weekday-picker { display: flex; flex-wrap: wrap; gap: 10px; border: 1px solid #ccd3da; border-radius: 8px; padding: 10px; }
.weekday-picker label { display: flex; align-items: center; gap: 5px; }
.weekday-picker input { width: auto; }
.series-dialog input, .series-dialog select { min-width: 0; width: 100%; }
.series-dialog form > p, .series-dialog form > section, .series-dialog footer { grid-column: 1 / -1; }
@media (max-width: 560px) { .series-dialog form { grid-template-columns: 1fr; } }
</style>
