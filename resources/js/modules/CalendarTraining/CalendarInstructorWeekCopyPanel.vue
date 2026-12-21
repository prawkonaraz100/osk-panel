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
const sourceMonday = ref(mondayOf(today))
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
const selectedPlans = computed(() => plans.value.filter(item => item.conflicts.length === 0 && !item.blocked))
const skippedCount = computed(() => conflictPlans.value.filter(item => item.skip).length)
const readyCount = computed(() => selectedPlans.value.length)
const canSave = computed(() => prepared.value && !saving.value && readyCount.value > 0 && skippedCount.value === conflictPlans.value.length)
const targetMonday = computed(() => addDays(sourceMonday.value, 7))

function mondayOf(value: string): string {
  const date = new Date(value + 'T12:00:00Z')
  const offset = (date.getUTCDay() + 6) % 7
  date.setUTCDate(date.getUTCDate() - offset)
  return date.toISOString().slice(0, 10)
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
async function loadWeek(): Promise<void> {
  if (!sourceMonday.value || !instructorId.value) {
    error.value = 'Wybierz poniedziałek tygodnia źródłowego i instruktora.'
    return
  }
  if (mondayOf(sourceMonday.value) !== sourceMonday.value) {
    error.value = 'Tydzień źródłowy musi zaczynać się w poniedziałek.'
    return
  }
  loading.value = true
  clearPreview()
  lessons.value = []
  try {
    const nextMonday = addDays(sourceMonday.value, 7)
    const from = zonedInstant(sourceMonday.value + 'T00:00', props.organizationTimezone)
    const to = zonedInstant(nextMonday + 'T00:00', props.organizationTimezone)
    if (!from || !to) throw new Error('Nie można wyznaczyć granic tygodnia w strefie czasowej OSK.')
    const params = new URLSearchParams({ from, to, staff_id: instructorId.value, 'event_type[]': 'driving_lesson' })
    const result = await api<Lesson[]>('/api/v1/calendar/events?' + params.toString())
    lessons.value = result.data.filter(item =>
      item.source_kind === 'training_session'
      && item.event_type === 'driving_lesson'
      && item.status === 'planned'
      && localMinute(item.starts_at, props.organizationTimezone).slice(0, 10) >= sourceMonday.value
      && localMinute(item.starts_at, props.organizationTimezone).slice(0, 10) < nextMonday
      && item.instructor_id === instructorId.value
      && Boolean(item.course_enrollment_id),
    ).sort((a, b) => a.starts_at.localeCompare(b.starts_at))
    if (lessons.value.length > 50) {
      lessons.value = []
      throw new Error('Tydzień zawiera ponad 50 jazd. Podziel kopiowanie na mniejsze zakresy.')
    }
    if (!lessons.value.length) notice.value = 'W tym tygodniu instruktor nie ma zaplanowanych jazd praktycznych do skopiowania.'
    else notice.value = 'Źródło: ' + lessons.value.length + ' jazd. Cel: tydzień od ' + targetMonday.value + '.'
  } catch (caught) {
    error.value = message(caught)
  } finally {
    loading.value = false
  }
}
function targetInterval(lesson: Lesson): { starts_at: string; ends_at: string } {
  const localStart = localMinute(lesson.starts_at, props.organizationTimezone)
  const sourceDate = localStart.slice(0, 10)
  const targetDate = addDays(sourceDate, 7)
  const start = zonedInstant(targetDate + 'T' + localStart.slice(11, 16), props.organizationTimezone)
  if (!start) throw new Error('Docelowa godzina nie istnieje lub jest niejednoznaczna w strefie czasowej OSK.')
  const sourceLocalEnd = localMinute(lesson.ends_at, props.organizationTimezone)
  const targetEndDate = addDays(sourceLocalEnd.slice(0, 10), 7)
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
      : 'Wszystkie jazdy przeszły kontrolę. Potwierdź zapis, aby utworzyć kopie w następnym tygodniu.'
  } catch (caught) {
    error.value = message(caught)
    plans.value = []
    prepared.value = false
  } finally {
    checking.value = false
  }
}
async function copyWeek(): Promise<void> {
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
    class="calendar-card instructor-week-copy"
    aria-labelledby="instructor-week-copy-title"
    role="dialog"
    aria-modal="true"
    tabindex="-1"
    data-testid="calendar-instructor-week-copy"
  >
    <header>
      <div>
        <h2 id="instructor-week-copy-title">
          Kopiowanie tygodnia instruktora
        </h2>
        <p>
          Skopiuj zaplanowane jazdy na następny tydzień. Kursanci, pojazdy i godziny OSK pozostają przypisane;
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
    <div class="instructor-week-copy-fields">
      <label>
        Poniedziałek tygodnia źródłowego
        <input
          v-model="sourceMonday"
          type="date"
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
        :disabled="loading || checking || saving || !sourceMonday || !instructorId"
        @click="loadWeek"
      >
        {{ loading ? 'Pobieranie…' : 'Pobierz tydzień' }}
      </button>
      <p>
        Cel: {{ targetMonday }} – {{ addDays(targetMonday, 6) }} · {{ organizationTimezone }}
      </p>
    </div>
    <p
      v-if="lessons.length"
      class="instructor-week-copy-count"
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
      {{ checking ? 'Sprawdzanie konfliktów…' : 'Sprawdź cały tydzień' }}
    </button>
    <p
      v-if="notice"
      role="status"
      class="instructor-week-copy-notice"
    >
      {{ notice }}
    </p>
    <p
      v-if="error"
      role="alert"
      class="instructor-week-copy-error"
    >
      {{ error }}
    </p>
    <div
      v-if="prepared"
      class="instructor-week-copy-preview"
      aria-live="polite"
    >
      <h3>
        Podgląd tygodnia przed zapisem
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
        @click="copyWeek"
      >
        {{ saving ? 'Zapisywanie…' : 'Zapisz ' + readyCount + ' jazd do następnego tygodnia' }}
      </button>
    </div>
  </section>
</template>

<style scoped>
.instructor-week-copy{margin:0 0 18px;padding:18px;border:1px solid #e5e7eb;border-radius:14px;background:#fff}
.instructor-week-copy header{display:flex;justify-content:space-between;gap:14px;align-items:flex-start}
.instructor-week-copy h2{margin:0;font-size:18px}
.instructor-week-copy p,.instructor-week-copy span{color:#596273;font-size:13px}
.instructor-week-copy-fields{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;align-items:end}
.instructor-week-copy-fields label{display:grid;gap:5px;font-size:12px;font-weight:700;color:#374151}
.instructor-week-copy-fields input,.instructor-week-copy-fields select{min-width:0;min-height:40px;padding:7px 9px;border:1px solid #d1d5db;border-radius:8px;background:#fff;font:inherit}
.instructor-week-copy-preview{margin-top:16px;padding:14px;border:1px solid #e5e7eb;border-radius:10px}
.instructor-week-copy-preview ul{display:grid;gap:10px;padding-left:22px}
.instructor-week-copy-preview li{display:grid;gap:4px;font-size:13px}
.instructor-week-copy-preview .conflict,.instructor-week-copy-error{color:#991b1b}
.instructor-week-copy-notice{color:#365314}
.instructor-week-copy-count{font-weight:700}
.skip-decision{display:flex;gap:8px;align-items:center;font-weight:700}
@media(max-width:760px){.instructor-week-copy-fields{grid-template-columns:1fr}.instructor-week-copy header{align-items:flex-start}}
</style>
