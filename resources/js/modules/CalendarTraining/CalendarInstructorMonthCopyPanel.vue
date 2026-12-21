<script setup lang="ts">
import { computed, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { localMinute, zonedInstant } from './warsawTime'

type Instructor = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Student = { id: string; first_name: string; last_name: string }
type Vehicle = { id: string; registration_number: string; make: string; model: string }
type Lesson = {
  source_id: string
  source_kind: string
  event_type: string
  course_enrollment_id: string | null
  name: string | null
  starts_at: string
  ends_at: string
  instructor_id: string | null
  vehicle_id: string | null
  location_id: string | null
  custom_meeting_place: string | null
  student_id: string | null
  status: string
}
type Conflict = { resource: string; source_kind: string; starts_at: string; ends_at: string }
type Plan = {
  source: Lesson
  starts_at: string
  ends_at: string
  available: boolean
  conflicts: Conflict[]
  blocked: boolean
  warnings: Array<{ resource: string; message: string }>
  skip: boolean
}
const props = defineProps<{ organizationTimezone: string; instructors: Instructor[]; students: Student[]; vehicles: Vehicle[] }>()
const emit = defineEmits<{ close: []; saved: [count: number] }>()
const today = localMinute(new Date().toISOString(), props.organizationTimezone).slice(0, 10)
const sourceMonth = ref(today.slice(0, 7))
const instructorId = ref('')
const lessons = ref<Lesson[]>([])
const plans = ref<Plan[]>([])
const loading = ref(false)
const checking = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const prepared = ref(false)
const copiedCount = ref(0)
const activeInstructors = computed(() => props.instructors.filter(item => !item.archived_at))
const conflictPlans = computed(() => plans.value.filter(item => !item.available || item.conflicts.length > 0 || item.blocked))
const selectedPlans = computed(() => plans.value.filter(item => item.available && item.conflicts.length === 0 && !item.blocked))
const skippedCount = computed(() => conflictPlans.value.filter(item => item.skip).length)
const readyCount = computed(() => selectedPlans.value.length)
const canSave = computed(() => prepared.value && !saving.value && readyCount.value > 0 && skippedCount.value === conflictPlans.value.length)
const targetMonth = computed(() => addMonths(sourceMonth.value + '-01', 1))

function firstOfMonth(value: string): string { return value.slice(0, 7) + '-01' }
function addMonths(value: string, count: number): string {
  const [year, month] = value.slice(0, 7).split('-').map(Number)
  return new Date(Date.UTC(year, month - 1 + count, 1)).toISOString().slice(0, 10)
}
function daysInMonth(value: string): number {
  const [year, month] = value.slice(0, 7).split('-').map(Number)
  return new Date(Date.UTC(year, month, 0)).getUTCDate()
}
function addDays(value: string, count: number): string {
  const date = new Date(value + 'T12:00:00Z')
  date.setUTCDate(date.getUTCDate() + count)
  return date.toISOString().slice(0, 10)
}
function message(caught: unknown): string {
  if (caught instanceof ApiError) return Object.values(caught.fields).flat()[0] ?? caught.message
  return caught instanceof Error ? caught.message : 'Nie udało się wykonać operacji.'
}
function studentLabel(id: string | null): string {
  if (!id) return 'Nieprzypisany kursant'
  const item = props.students.find(candidate => candidate.id === id)
  return item ? item.first_name + ' ' + item.last_name : 'Kursant spoza załadowanej listy'
}
function vehicleLabel(id: string | null): string {
  if (!id) return 'Bez pojazdu'
  const item = props.vehicles.find(candidate => candidate.id === id)
  return item ? item.make + ' ' + item.model + ' · ' + item.registration_number : 'Pojazd spoza załadowanej listy'
}
function conflictLabels(plan: Plan): string[] {
  const labels: Record<string, string> = {
    student: 'Kursant', instructor: 'Instruktor', vehicle: 'Pojazd',
    location: 'Miejsce', instructor_absence: 'Nieobecność instruktora',
    published_availability: 'Dostępność',
  }
  const values = plan.conflicts.map(item => labels[item.resource] ?? item.resource)
  if (plan.blocked) values.push('Blokada wymaganych dokumentów')
  return [...new Set(values)]
}
function clearPreview(): void {
  plans.value = []
  prepared.value = false
  notice.value = ''
  error.value = ''
}
async function loadMonth(): Promise<void> {
  if (!sourceMonth.value || !instructorId.value) {
    error.value = 'Wybierz miesiąc źródłowy i instruktora.'
    return
  }
  if (firstOfMonth(sourceMonth.value) !== sourceMonth.value) {
    error.value = 'Miesiąc źródłowy musi zaczynać się w poniedziałek.'
    return
  }
  loading.value = true
  clearPreview()
  lessons.value = []
  try {
    const nextMonth = addMonths(sourceMonth.value + '-01', 1)
    const from = zonedInstant(sourceMonth.value + '-01T00:00', props.organizationTimezone)
    const to = zonedInstant(nextMonth + 'T00:00', props.organizationTimezone)
    if (!from || !to) throw new Error('Nie można wyznaczyć granic miesiąca w strefie czasowej OSK.')
    const params = new URLSearchParams({ from, to, staff_id: instructorId.value, 'event_type[]': 'driving_lesson' })
    const result = await api<Lesson[]>('/api/v1/calendar/events?' + params.toString())
    lessons.value = result.data.filter(item =>
      item.source_kind === 'training_session'
      && item.event_type === 'driving_lesson'
      && item.status === 'planned'
      && localMinute(item.starts_at, props.organizationTimezone).slice(0, 10) >= sourceMonth.value + '-01'
      && localMinute(item.starts_at, props.organizationTimezone).slice(0, 10) < nextMonth
      && item.instructor_id === instructorId.value
      && Boolean(item.course_enrollment_id),
    ).sort((a, b) => a.starts_at.localeCompare(b.starts_at))
    if (lessons.value.length > 50) {
      lessons.value = []
      throw new Error('Miesiąc zawiera ponad 50 jazd. Podziel kopiowanie na mniejsze zakresy.')
    }
    if (!lessons.value.length) notice.value = 'W tym miesiącu instruktor nie ma zaplanowanych jazd praktycznych do skopiowania.'
    else notice.value = 'Źródło: ' + lessons.value.length + ' jazd. Cel: miesiąc od ' + targetMonth.value + '.'
  } catch (caught) {
    error.value = message(caught)
  } finally {
    loading.value = false
  }
}
function targetInterval(lesson: Lesson): { starts_at: string; ends_at: string } {
  const localStart = localMinute(lesson.starts_at, props.organizationTimezone)
  const sourceDate = localStart.slice(0, 10)
  const targetDate = addMonths(sourceDate, 1).slice(0, 7) + '-' + sourceDate.slice(8, 10)
  if (Number(targetDate.slice(8, 10)) > daysInMonth(targetDate)) throw new Error('Dzień jazdy nie występuje w miesiącu docelowym. Nie przesuwamy automatycznie terminu.')
  const start = zonedInstant(targetDate + 'T' + localStart.slice(11, 16), props.organizationTimezone)
  if (!start) throw new Error('Docelowa godzina nie istnieje lub jest niejednoznaczna w strefie czasowej OSK.')
  const sourceLocalEnd = localMinute(lesson.ends_at, props.organizationTimezone)
  const targetEndDate = addMonths(sourceLocalEnd.slice(0, 10), 1).slice(0, 7) + '-' + sourceLocalEnd.slice(8, 10)
  if (Number(targetEndDate.slice(8, 10)) > daysInMonth(targetEndDate)) throw new Error('Dzień zakończenia jazdy nie występuje w miesiącu docelowym.')
  const end = zonedInstant(targetEndDate + 'T' + sourceLocalEnd.slice(11, 16), props.organizationTimezone)
  if (!end || new Date(end).getTime() <= new Date(start).getTime()) {
    throw new Error('Docelowa godzina zakończenia nie istnieje lub jest nieprawidłowa w strefie czasowej OSK.')
  }
  return { starts_at: start, ends_at: end }
}
async function preview(): Promise<void> {
  if (checking.value || !lessons.value.length) return
  checking.value = true
  clearPreview()
  try {
    const checked: Plan[] = []
    for (const lesson of lessons.value) {
      const interval = targetInterval(lesson)
      const response = await api<{
        available: boolean
        conflicts: Conflict[]
        blocked: boolean
        document_checks?: { warnings?: Array<{ resource: string; message: string }> }
      }>('/api/v1/calendar/driving-lessons/preflight', {
        method: 'POST',
        body: JSON.stringify({
          course_enrollment_id: lesson.course_enrollment_id,
          ...interval,
          instructor_id: instructorId.value,
          vehicle_id: lesson.vehicle_id,
          location_id: lesson.location_id,
        }),
      })
      checked.push({
        source: lesson, ...interval, available: response.data.available, conflicts: response.data.conflicts,
        blocked: response.data.blocked, warnings: response.data.document_checks?.warnings ?? [], skip: false,
      })
    }
    plans.value = checked
    prepared.value = true
    notice.value = conflictPlans.value.length
      ? 'Podgląd gotowy. Konfliktowe pozycje są domyślnie niezaznaczone do pominięcia; wybierz jawnie każdą pozycję, którą chcesz pominąć.'
      : 'Wszystkie jazdy przeszły kontrolę. Potwierdź zapis, aby utworzyć kopie w następnym miesiącu.'
  } catch (caught) {
    error.value = message(caught)
    plans.value = []
    prepared.value = false
  } finally {
    checking.value = false
  }
}
async function copyMonth(): Promise<void> {
  if (!canSave.value) return
  saving.value = true
  error.value = ''
  copiedCount.value = 0
  try {
    const result = await api<{ count: number }>('/api/v1/calendar/driving-lessons/bulk-copy', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({
        lessons: selectedPlans.value.map(plan => ({
          course_enrollment_id: plan.source.course_enrollment_id,
          display_name: plan.source.name,
          starts_at: plan.starts_at,
          ends_at: plan.ends_at,
          instructor_id: instructorId.value,
          vehicle_id: plan.source.vehicle_id,
          location_id: plan.source.location_id,
          custom_meeting_place: plan.source.custom_meeting_place,
        })),
      }),
    })
    copiedCount.value = result.data.count
    notice.value = 'Zapisano ' + copiedCount.value + ' jazd. Pominięto jawnie: ' + skippedCount.value + '. Zapis wybranych pozycji był atomowy.'
    emit('saved', copiedCount.value)
    prepared.value = false
  } catch (caught) {
    error.value = message(caught) + ' Nie zapisano żadnej wybranej jazdy. Odśwież źródło i wykonaj podgląd ponownie.'
    prepared.value = false
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section
    class="calendar-card instructor-month-copy"
    aria-labelledby="instructor-month-copy-title"
    data-testid="calendar-instructor-month-copy"
  >
    <header>
      <div>
        <h2 id="instructor-month-copy-title">
          Kopiowanie miesiąca instruktora
        </h2>
        <p>
          Skopiuj zaplanowane jazdy na następny miesiąc. Kursanci, pojazdy i godziny OSK pozostają przypisane;
          nic nie zapisuje się bez potwierdzenia.
        </p>
      </div>
      <button
        class="button ghost"
        type="button"
        :disabled="loading || checking || saving"
        @click="emit('close')"
      >
        Zamknij
      </button>
    </header>
    <div class="instructor-month-copy-fields">
      <label>
        Poniedziałek miesiąca źródłowego
        <input
          v-model="sourceMonth"
          type="month"
          :disabled="loading || checking || saving"
          @change="clearPreview"
        >
      </label>
      <label>
        Instruktor
        <select
          v-model="instructorId"
          :disabled="loading || checking || saving"
          @change="clearPreview"
        >
          <option value="">
            Wybierz instruktora
          </option>
          <option
            v-for="item in activeInstructors"
            :key="item.id"
            :value="item.id"
          >
            {{ item.first_name }} {{ item.last_name }}
          </option>
        </select>
      </label>
      <button
        class="button ghost"
        type="button"
        :disabled="loading || checking || saving || !sourceMonth || !instructorId"
        @click="loadMonth"
      >
        {{ loading ? 'Pobieranie…' : 'Pobierz miesiąc' }}
      </button>
      <p>
        Cel: {{ targetMonth }} – {{ addDays(addMonths(targetMonth, 1), -1) }} · {{ organizationTimezone }}
      </p>
    </div>
    <p
      v-if="lessons.length"
      class="instructor-month-copy-count"
    >
      Znaleziono {{ lessons.length }} zaplanowanych jazd do skopiowania.
    </p>
    <button
      v-if="lessons.length && !prepared"
      class="button primary"
      type="button"
      :disabled="checking || saving"
      @click="preview"
    >
      {{ checking ? 'Sprawdzanie konfliktów…' : 'Sprawdź cały miesiąc' }}
    </button>
    <p
      v-if="notice"
      role="status"
      class="instructor-month-copy-notice"
    >
      {{ notice }}
    </p>
    <p
      v-if="error"
      role="alert"
      class="instructor-month-copy-error"
    >
      {{ error }}
    </p>
    <div
      v-if="prepared"
      class="instructor-month-copy-preview"
      aria-live="polite"
    >
      <h3>
        Podgląd miesiąca przed zapisem
      </h3>
      <p>
        Pozycje konfliktowe można pominąć wyłącznie po zaznaczeniu decyzji operatora.
        Pozostałe zostaną zapisane razem w jednej transakcji.
      </p>
      <ul>
        <li
          v-for="(plan, index) in plans"
          :key="plan.source.source_id"
        >
          <strong>
            {{ index + 1 }}. {{ plan.source.name || 'Jazda praktyczna' }}
          </strong>
          <span>
            Kursant: {{ studentLabel(plan.source.student_id) }} · Pojazd: {{ vehicleLabel(plan.source.vehicle_id) }}
          </span>
          <span>
            {{ localMinute(plan.starts_at, organizationTimezone).replace('T', ' ') }}–{{ localMinute(plan.ends_at, organizationTimezone).slice(11, 16) }}
            · Instruktor: {{ activeInstructors.find(item => item.id === instructorId)?.first_name }}
            {{ activeInstructors.find(item => item.id === instructorId)?.last_name }}
          </span>
          <span
            v-if="!plan.available || plan.conflicts.length || plan.blocked"
            class="conflict"
          >
            Konflikt/blokada: {{ conflictLabels(plan).join(', ') || 'Termin niedostępny' }}
          </span>
          <span v-else>
            Bez konfliktu w chwili kontroli
          </span>
          <span v-if="plan.warnings.length">
            Ostrzeżenia: {{ plan.warnings.map(item => item.message).join('; ') }}
          </span>
          <label
            v-if="!plan.available || plan.conflicts.length || plan.blocked"
            class="skip-decision"
          >
            <input
              v-model="plan.skip"
              type="checkbox"
              :disabled="saving"
            >
            Pomiń tę konfliktową jazdę
          </label>
        </li>
      </ul>
      <p
        v-if="conflictPlans.length && skippedCount < conflictPlans.length"
        class="conflict"
      >
        Aby kontynuować, jawnie zdecyduj o pominięciu każdej konfliktowej pozycji.
      </p>
      <p
        v-if="readyCount === 0"
        class="conflict"
      >
        Brak bezkonfliktowych jazd do zapisania.
      </p>
      <button
        class="button primary"
        type="button"
        :disabled="!canSave"
        @click="copyMonth"
      >
        {{ saving ? 'Zapisywanie…' : 'Zapisz ' + readyCount + ' jazd do następnego miesiąca' }}
      </button>
    </div>
  </section>
</template>

<style scoped>
.instructor-month-copy{margin:0 0 18px;padding:18px;border:1px solid #e5e7eb;border-radius:14px;background:#fff}
.instructor-month-copy header{display:flex;justify-content:space-between;gap:14px;align-items:flex-start}
.instructor-month-copy h2{margin:0;font-size:18px}
.instructor-month-copy p,.instructor-month-copy span{color:#596273;font-size:13px}
.instructor-month-copy-fields{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;align-items:end}
.instructor-month-copy-fields label{display:grid;gap:5px;font-size:12px;font-weight:700;color:#374151}
.instructor-month-copy-fields input,.instructor-month-copy-fields select{min-width:0;min-height:40px;padding:7px 9px;border:1px solid #d1d5db;border-radius:8px;background:#fff;font:inherit}
.instructor-month-copy-preview{margin-top:16px;padding:14px;border:1px solid #e5e7eb;border-radius:10px}
.instructor-month-copy-preview ul{display:grid;gap:10px;padding-left:22px}
.instructor-month-copy-preview li{display:grid;gap:4px;font-size:13px}
.instructor-month-copy-preview .conflict,.instructor-month-copy-error{color:#991b1b}
.instructor-month-copy-notice{color:#365314}
.instructor-month-copy-count{font-weight:700}
.skip-decision{display:flex;gap:8px;align-items:center;font-weight:700}
@media(max-width:760px){.instructor-month-copy-fields{grid-template-columns:1fr}.instructor-month-copy header{align-items:flex-start}}
</style>
