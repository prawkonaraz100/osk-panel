<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type Student = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Instructor = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Vehicle = { id: string; make: string; model: string; registration_number: string; archived_at: string | null }
type Location = { id: string; name: string; archived_at: string | null }
type Course = { id: string; driving_category_code: string; training_type: string; training_stage: string; completed_at?: string | null; interrupted_at?: string | null; cancelled_at?: string | null }
type Conflict = { resource: string; starts_at: string; ends_at: string }
type Candidate = { id: string; starts_at: string; ends_at: string; available: boolean; conflicts: Conflict[] }
type Preview = { proposal_token: string; candidates: Candidate[]; available_count: number; conflict_count: number; expires_in_seconds: number }
type ProposalCombination = { instructor: Instructor; vehicle: Vehicle | null; preview: Preview | null; error: string }

const props = defineProps<{ students: Student[]; instructors: Instructor[]; vehicles: Vehicle[]; locations: Location[]; initialStudentId?: string | null; organizationTimezone: string }>()
const emit = defineEmits<{ accepted: [] }>()
const studentId = ref('')
const courseId = ref('')
const instructorId = ref('')
const vehicleId = ref('')
const locationId = ref('')
const from = ref('')
const to = ref('')
watch(() => props.organizationTimezone, timezone => {
  from.value = todayInZone(timezone)
  to.value = addDays(from.value, 13)
}, { immediate: true })
const duration = ref(60)
const step = ref(30)
const courses = ref<Course[]>([])
const preview = ref<Preview | null>(null)
const selectedIds = ref<string[]>([])
const loadingCourses = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const comparisonMode = ref(false)
const comparisonInstructorIds = ref<string[]>([])
const comparisonVehicleIds = ref<string[]>([])
const comparisons = ref<ProposalCombination[]>([])
const selectedComparisonKey = ref('')
const comparing = ref(false)

const activeCourses = computed(() => courses.value.filter(course => !course.completed_at && !course.interrupted_at && !course.cancelled_at))
watch([courseId, from, to, duration, step, locationId], () => {
  if (!preview.value && comparisons.value.length === 0) return
  preview.value = null
  selectedIds.value = []
  comparisons.value = []
  selectedComparisonKey.value = ''
})

function todayInZone(timezone: string): string {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date())
  return [parts.find(part => part.type === 'year')?.value, parts.find(part => part.type === 'month')?.value, parts.find(part => part.type === 'day')?.value].join('-')
}
function addDays(value: string, count: number): string {
  const [year, month, day] = value.split('-').map(Number)
  const date = new Date(Date.UTC(year, month - 1, day + count))
  return [date.getUTCFullYear(), String(date.getUTCMonth() + 1).padStart(2, '0'), String(date.getUTCDate()).padStart(2, '0')].join('-')
}
function time(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', { hour: '2-digit', minute: '2-digit', timeZone: props.organizationTimezone }).format(new Date(value))
}
function dateTime(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: props.organizationTimezone }).format(new Date(value))
}
function resourceLabel(value: string): string {
  return ({ student: 'Kursant', instructor: 'Instruktor', vehicle: 'Pojazd', location: 'Lokalizacja', instructor_absence: 'Nieobecność instruktora' } as Record<string, string>)[value] ?? value
}
function failure(cause: unknown): void {
  error.value = cause instanceof ApiError ? Object.values(cause.fields).flat()[0] ?? cause.message : 'Nie udało się wykonać operacji.'
}
let courseLoadSequence = 0
async function loadCourses(): Promise<void> {
  const sequence = ++courseLoadSequence
  const requestedStudentId = studentId.value
  courseId.value = ''
  courses.value = []
  preview.value = null
  selectedIds.value = []
  error.value = ''
  if (!requestedStudentId) {
    loadingCourses.value = false
    return
  }
  loadingCourses.value = true
  try {
    const { data } = await api<Course[]>('/api/v1/students/' + encodeURIComponent(requestedStudentId) + '/course-enrollments')
    if (sequence !== courseLoadSequence || requestedStudentId !== studentId.value) return
    courses.value = data
    if (activeCourses.value.length === 1) courseId.value = activeCourses.value[0].id
  } catch (cause) {
    if (sequence === courseLoadSequence) failure(cause)
  } finally {
    if (sequence === courseLoadSequence) loadingCourses.value = false
  }
}
watch(
  [() => props.initialStudentId, () => props.students],
  ([value, students]) => {
    if (!value || !students.some(student => student.id === value)) return
    if (studentId.value === value) return
    studentId.value = value
    void loadCourses().then(() => {
      if (studentId.value !== value || loadingCourses.value) return
      if (activeCourses.value.length > 0) {
        notice.value = 'Kursant został wybrany z profilu CRM. Wybierz instruktora i sprawdź propozycje przed zapisem.'
      } else if (!error.value) {
        error.value = 'Wybrany kursant nie ma aktywnego kursu do planowania jazd.'
      }
    })
  },
  { immediate: true },
)

function proposalPayload(instructor: Instructor, selectedVehicleId: string | null = vehicleId.value || null) {
  return {
    course_enrollment_id: courseId.value,
    instructor_id: instructor.id,
    from: from.value,
    to: to.value,
    duration_minutes: duration.value,
    step_minutes: step.value,
    vehicle_id: selectedVehicleId,
    location_id: locationId.value || null,
  }
}
function validateProposalInputs(): boolean {
  if (!courseId.value) {
    error.value = 'Wybierz aktywny kurs.'
    return false
  }
  if (!from.value || !to.value || from.value > to.value
    || (Date.parse(to.value) - Date.parse(from.value)) / 86400000 > 13
    || !Number.isInteger(duration.value) || duration.value < 30 || duration.value > 180
    || !Number.isInteger(step.value) || step.value < 15 || step.value > 120 || step.value % 15 !== 0) {
    error.value = 'Wybierz zakres do 14 dni, czas 30–180 minut i krok 15–120 minut (wielokrotność 15).'
    return false
  }
  return true
}
function defaultCandidateIds(data: Preview): string[] {
  const defaults: Candidate[] = []
  for (const candidate of data.candidates.filter(item => item.available)) {
    if (defaults.length >= 4) break
    if (defaults.every(item => candidate.starts_at >= item.ends_at || candidate.ends_at <= item.starts_at)) defaults.push(candidate)
  }
  return defaults.map(candidate => candidate.id)
}
function setComparisonMode(enabled: boolean): void {
  comparisonMode.value = enabled
  if (enabled && comparisonInstructorIds.value.length === 0 && instructorId.value) comparisonInstructorIds.value = [instructorId.value]
  comparisons.value = []
  preview.value = null
  selectedIds.value = []
  selectedComparisonKey.value = ''
  error.value = ''
}
function invalidateComparisonSelection(): void {
  preview.value = null
  selectedIds.value = []
  comparisons.value = []
  selectedComparisonKey.value = ''
}
function toggleComparisonInstructor(id: string, checked: boolean): void {
  if (checked && !comparisonInstructorIds.value.includes(id)) comparisonInstructorIds.value = [...comparisonInstructorIds.value, id]
  else if (!checked) comparisonInstructorIds.value = comparisonInstructorIds.value.filter(value => value !== id)
  invalidateComparisonSelection()
}
function toggleComparisonVehicle(id: string, checked: boolean): void {
  if (checked && !comparisonVehicleIds.value.includes(id)) comparisonVehicleIds.value = [...comparisonVehicleIds.value, id]
  else if (!checked) comparisonVehicleIds.value = comparisonVehicleIds.value.filter(value => value !== id)
  invalidateComparisonSelection()
}
function invalidateForVehicleChange(): void {
  preview.value = null
  selectedIds.value = []
  comparisons.value = []
  selectedComparisonKey.value = ''
}
async function compareInstructors(): Promise<void> {
  if (busy.value || comparing.value || loadingCourses.value) return
  error.value = ''
  notice.value = ''
  preview.value = null
  selectedIds.value = []
  selectedComparisonKey.value = ''
  comparisons.value = []
  if (!validateProposalInputs()) return
  const selected = props.instructors.filter(item => comparisonInstructorIds.value.includes(item.id) && !item.archived_at)
  if (selected.length < 2 || selected.length > 8) {
    error.value = 'Wybierz od 2 do 8 aktywnych instruktorów do porównania.'
    return
  }
  const selectedVehicles = comparisonVehicleIds.value.length > 0
    ? props.vehicles.filter(item => comparisonVehicleIds.value.includes(item.id) && !item.archived_at)
    : [props.vehicles.find(item => item.id === vehicleId.value && !item.archived_at) ?? null]
  if (selectedVehicles.length > 4 || selected.length * selectedVehicles.length > 16) {
    error.value = 'Porównanie może obejmować maksymalnie 16 kombinacji (do 8 instruktorów i 4 pojazdów).'
    return
  }
  comparing.value = true
  try {
    const combinations = selected.flatMap(instructor => selectedVehicles.map(vehicle => ({ instructor, vehicle })))
    comparisons.value = await Promise.all(combinations.map(async ({ instructor, vehicle }) => {
      try {
        const { data } = await api<Preview>('/api/v1/calendar/driving-schedule-proposals/preview', {
          method: 'POST',
          body: JSON.stringify(proposalPayload(instructor, vehicle?.id ?? null)),
        })
        return { instructor, vehicle, preview: data, error: '' }
      } catch (cause) {
        const message = cause instanceof ApiError ? Object.values(cause.fields).flat()[0] ?? cause.message : 'Nie udało się sprawdzić dostępności.'
        return { instructor, vehicle, preview: null, error: message }
      }
    }))
    comparisons.value.sort((left, right) => (right.preview?.available_count ?? -1) - (left.preview?.available_count ?? -1)
      || (left.preview?.conflict_count ?? Number.MAX_SAFE_INTEGER) - (right.preview?.conflict_count ?? Number.MAX_SAFE_INTEGER)
      || (left.instructor.first_name + ' ' + left.instructor.last_name).localeCompare(right.instructor.first_name + ' ' + right.instructor.last_name, 'pl')
      || (left.vehicle?.registration_number ?? '').localeCompare(right.vehicle?.registration_number ?? '', 'pl'))
    notice.value = 'Porównanie jest tymczasowe. Nie utworzono jazd ani rezerwacji; wybierz jedną kombinację instruktora i pojazdu, aby przejrzeć jej terminy.'
  } finally {
    comparing.value = false
  }
}
function chooseComparedCombination(result: ProposalCombination): void {
  if (!result.preview) return
  instructorId.value = result.instructor.id
  vehicleId.value = result.vehicle?.id ?? ''
  selectedComparisonKey.value = result.instructor.id + ':' + (result.vehicle?.id ?? 'none')
  preview.value = result.preview
  selectedIds.value = defaultCandidateIds(result.preview)
  error.value = ''
  notice.value = 'Wybrano kombinację. Zaznacz terminy i jawnie zatwierdź ich zapis.'
}
async function generatePreview(): Promise<void> {
  if (busy.value || !courseId.value || !instructorId.value) return
  error.value = ''
  notice.value = ''
  preview.value = null
  selectedIds.value = []
  if (!validateProposalInputs()) return
  busy.value = true
  try {
    const { data } = await api<Preview>('/api/v1/calendar/driving-schedule-proposals/preview', {
      method: 'POST',
      body: JSON.stringify(proposalPayload(props.instructors.find(item => item.id === instructorId.value)!)),
    })
    preview.value = data
    selectedIds.value = defaultCandidateIds(data)
    notice.value = 'Podgląd jest tymczasowy. Żadne jazdy ani rezerwacje nie zostały zapisane.'
  } catch (cause) {
    failure(cause)
  } finally {
    busy.value = false
  }
}
function toggleCandidate(id: string, checked: boolean): void {
  if (checked) {
    const candidate = preview.value?.candidates.find(item => item.id === id)
    const overlaps = candidate && selectedIds.value.some(selectedId => {
      const selected = preview.value?.candidates.find(item => item.id === selectedId)
      return selected !== undefined && candidate.starts_at < selected.ends_at && candidate.ends_at > selected.starts_at
    })
    if (overlaps) {
      error.value = 'Wybrane propozycje nie mogą nakładać się w czasie.'
      return
    }
    error.value = ''
    if (selectedIds.value.length < 12 && !selectedIds.value.includes(id)) selectedIds.value = [...selectedIds.value, id]
  } else {
    selectedIds.value = selectedIds.value.filter(value => value !== id)
  }
}
async function accept(): Promise<void> {
  if (busy.value || !preview.value || selectedIds.value.length === 0) return
  error.value = ''
  notice.value = ''
  busy.value = true
  try {
    const { data } = await api<{ created: unknown[]; created_count: number }>('/api/v1/calendar/driving-schedule-proposals/accept', {
      method: 'POST', idempotent: true,
      body: JSON.stringify({ proposal_token: preview.value.proposal_token, candidate_ids: selectedIds.value }),
    })
    notice.value = 'Biuro zapisało ' + data.created_count + ' jazd po ponownej walidacji dostępności.'
    preview.value = null
    selectedIds.value = []
    emit('accepted')
  } catch (cause) {
    failure(cause)
    if (cause instanceof ApiError && cause.status === 409) notice.value = 'Dostępność zmieniła się od czasu podglądu. Wygeneruj nowy podgląd.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section
    id="driving-schedule-proposals"
    class="schedule-proposals"
    data-testid="driving-schedule-proposals"
  >
    <header>
      <div>
        <h2>Generator propozycji grafiku jazd</h2>
        <p>
          Wykorzystuje zapisany grafik instruktora oraz zajętość kursanta, instruktora, pojazdu i lokalizacji.
        </p>
      </div>
    </header>

    <p
      v-if="error"
      role="alert"
      class="message error"
    >
      {{ error }}
    </p>
    <p
      v-if="notice"
      role="status"
      class="message"
    >
      {{ notice }}
    </p>

    <form
      class="proposal-form"
      @submit.prevent="generatePreview"
    >
      <label>
        Kursant
        <select
          v-model="studentId"
          required
          :disabled="busy || loadingCourses"
          @change="loadCourses"
        >
          <option value="">Wybierz kursanta</option>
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
        Aktywny kurs
        <select
          v-model="courseId"
          required
          :disabled="busy || loadingCourses || !studentId"
        >
          <option value="">Wybierz kurs</option>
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
          data-testid="proposal-instructor-select"
          required
          :disabled="busy"
        >
          <option value="">Wybierz instruktora</option>
          <option
            v-for="item in props.instructors.filter(resource => !resource.archived_at)"
            :key="item.id"
            :value="item.id"
          >
            {{ item.first_name }} {{ item.last_name }}
          </option>
        </select>
      </label>
      <label class="comparison-toggle">
        <input
          type="checkbox"
          :checked="comparisonMode"
          :disabled="busy || comparing"
          @change="setComparisonMode(($event.target as HTMLInputElement).checked)"
        >
        Porównaj dostępność kilku instruktorów
      </label>
      <label>
        Od dnia
        <input
          v-model="from"
          type="date"
          required
          :disabled="busy"
        >
      </label>
      <label>
        Do dnia
        <input
          v-model="to"
          type="date"
          required
          :disabled="busy"
        >
      </label>
      <label>
        Czas jazdy (min)
        <input
          v-model.number="duration"
          type="number"
          min="30"
          max="180"
          step="15"
          required
          :disabled="busy"
        >
      </label>
      <label>
        Krok propozycji (min)
        <input
          v-model.number="step"
          type="number"
          min="15"
          max="120"
          step="15"
          required
          :disabled="busy"
        >
      </label>
      <label>
        Pojazd (opcjonalnie)
        <select
          v-model="vehicleId"
          :disabled="busy"
          @change="invalidateForVehicleChange"
        >
          <option value="">Bez pojazdu</option>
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
          :disabled="busy"
        >
          <option value="">Bez lokalizacji</option>
          <option
            v-for="item in props.locations.filter(resource => !resource.archived_at)"
            :key="item.id"
            :value="item.id"
          >
            {{ item.name }}
          </option>
        </select>
      </label>
      <button
        v-if="!comparisonMode"
        class="button primary"
        type="submit"
        :disabled="busy || loadingCourses || !courseId || !instructorId"
      >
        {{ busy ? 'Przygotowywanie…' : 'Generuj podgląd propozycji' }}
      </button>
    </form>

    <section
      v-if="comparisonMode"
      class="comparison-picker"
      data-testid="proposal-instructor-picker"
    >
      <p>Wybierz od 2 do 8 instruktorów. Każdy podgląd jest niezależny i nie zapisuje jazd.</p>
      <div class="comparison-options">
        <label
          v-for="item in props.instructors.filter(resource => !resource.archived_at)"
          :key="item.id"
        >
          <input
            type="checkbox"
            :checked="comparisonInstructorIds.includes(item.id)"
            :disabled="busy || comparing"
            @change="toggleComparisonInstructor(item.id, ($event.target as HTMLInputElement).checked)"
          >
          {{ item.first_name }} {{ item.last_name }}
        </label>
      </div>
      <fieldset
        class="comparison-vehicle-picker"
        data-testid="proposal-vehicle-picker"
      >
        <legend>Pojazdy do porównania (opcjonalnie)</legend>
        <p>Bez zaznaczenia użyty zostanie pojazd z głównego formularza albo brak pojazdu.</p>
        <label
          v-for="item in props.vehicles.filter(resource => !resource.archived_at)"
          :key="item.id"
        >
          <input
            type="checkbox"
            :checked="comparisonVehicleIds.includes(item.id)"
            :disabled="busy || comparing"
            @change="toggleComparisonVehicle(item.id, ($event.target as HTMLInputElement).checked)"
          >
          {{ item.make }} {{ item.model }} · {{ item.registration_number }}
        </label>
      </fieldset>
      <button
        class="button primary"
        type="button"
        :disabled="busy || comparing || loadingCourses || !courseId || comparisonInstructorIds.length < 2 || comparisonInstructorIds.length > 8 || comparisonVehicleIds.length > 4 || comparisonInstructorIds.length * Math.max(1, comparisonVehicleIds.length) > 16"
        @click="compareInstructors"
      >
        {{ comparing ? 'Porównywanie dostępności…' : 'Porównaj kombinacje zasobów' }}
      </button>
    </section>

    <section
      v-if="comparisons.length"
      class="comparison-results"
      data-testid="proposal-instructor-comparison"
      aria-live="polite"
    >
      <h3>Porównanie dostępności kombinacji</h3>
      <p>Wyniki są posortowane według liczby wolnych propozycji. Wybierz jedną parę instruktora i pojazdu, aby przejrzeć i zapisać wyłącznie jej terminy.</p>
      <article
        v-for="result in comparisons"
        :key="result.instructor.id + ':' + (result.vehicle?.id ?? 'none')"
        class="comparison-result"
        :data-instructor-id="result.instructor.id"
        :data-vehicle-id="result.vehicle?.id ?? ''"
        :class="{ selected: selectedComparisonKey === result.instructor.id + ':' + (result.vehicle?.id ?? 'none') }"
      >
        <div>
          <strong>{{ result.instructor.first_name }} {{ result.instructor.last_name }} · {{ result.vehicle ? result.vehicle.make + ' ' + result.vehicle.model + ' · ' + result.vehicle.registration_number : 'Bez pojazdu' }}</strong>
          <p v-if="result.preview">
            {{ result.preview.available_count }} wolnych · {{ result.preview.conflict_count }} konfliktowych
            <span v-if="result.preview.candidates.some(item => item.available)">
              · Najbliższy termin: {{ dateTime(result.preview.candidates.find(item => item.available)!.starts_at) }}
            </span>
          </p>
          <p
            v-else
            class="comparison-error"
          >
            {{ result.error }}
          </p>
        </div>
        <button
          class="button"
          type="button"
          :disabled="!result.preview || busy || comparing"
          @click="chooseComparedCombination(result)"
        >
          {{ selectedComparisonKey === result.instructor.id + ':' + (result.vehicle?.id ?? 'none') ? 'Wybrana kombinacja' : 'Użyj tej kombinacji' }}
        </button>
      </article>
    </section>

    <section
      v-if="preview"
      class="proposal-results"
      aria-live="polite"
    >
      <div class="summary">
        <strong>{{ preview.available_count }} wolnych propozycji</strong>
        <span>{{ preview.conflict_count }} z konfliktami</span>
        <span>Wybierz maksymalnie 12 terminów bez nakładania się.</span>
      </div>
      <p class="safety-note">
        To wyłącznie podgląd. Nie tworzy jazd, terminów dostępności ani rezerwacji.
        Zapis następuje dopiero po kliknięciu „Akceptuj i zapisz wybrane”.
        Serwer ponownie sprawdzi zasoby w jednej transakcji.
      </p>
      <ul class="candidate-list">
        <li
          v-for="candidate in preview.candidates"
          :key="candidate.id"
          :class="{ conflicted: !candidate.available }"
        >
          <label>
            <input
              type="checkbox"
              :checked="selectedIds.includes(candidate.id)"
              :disabled="busy || !candidate.available || (!selectedIds.includes(candidate.id) && selectedIds.length >= 12)"
              @change="toggleCandidate(candidate.id, ($event.target as HTMLInputElement).checked)"
            >
            <span>
              <strong>{{ dateTime(candidate.starts_at) }}–{{ time(candidate.ends_at) }}</strong>
              <small v-if="candidate.available">
                Wolny według aktualnych danych
              </small>
              <small v-else>
                Konflikt: {{ candidate.conflicts.map(item => resourceLabel(item.resource)).join(', ') }}
              </small>
            </span>
          </label>
        </li>
      </ul>
      <footer>
        <span>Wybrano {{ selectedIds.length }} / 12</span>
        <button
          class="button primary"
          type="button"
          :disabled="busy || selectedIds.length === 0"
          @click="accept"
        >
          {{ busy ? 'Zapisywanie…' : 'Akceptuj i zapisz wybrane' }}
        </button>
      </footer>
    </section>
  </section>
</template>

<style scoped>
.schedule-proposals{display:grid;gap:14px;margin:16px 0;padding:16px;border:1px solid #e5e7eb;border-radius:12px;background:#fff}
.schedule-proposals h2{margin:0;font-size:18px}.schedule-proposals p{margin:5px 0 0;color:#6b7280;font-size:12px}
.proposal-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;align-items:end}
.proposal-form label{display:grid;gap:5px;color:#4b5563;font-size:12px;font-weight:700}
.proposal-form input,.proposal-form select{min-height:40px;width:100%;box-sizing:border-box;border:1px solid #d1d5db;border-radius:8px;padding:7px;background:#fff;color:#1f2937;font:inherit}
.button{min-height:40px;border:1px solid #dfe2e6;border-radius:8px;padding:0 14px;font:inherit;font-weight:700;cursor:pointer}
.button.primary{border-color:#efc54f;background:#efc54f;color:#2b2515}.button:disabled{opacity:.55;cursor:wait}
.message{font-size:12px}.message.error{color:#991b1b}
.proposal-results{display:grid;gap:10px}.summary{display:flex;flex-wrap:wrap;gap:12px;align-items:center;font-size:12px}.summary span{color:#6b7280}
.safety-note{padding:10px;border-radius:8px;background:#faf8ef;color:#594b24!important}
.candidate-list{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:8px;max-height:360px;overflow:auto;margin:0;padding:0;list-style:none}
.candidate-list li{border:1px solid #e5e7eb;border-radius:8px;padding:9px}.candidate-list li.conflicted{background:#fff8f1;border-color:#f0d4b8}
.candidate-list label{display:flex;gap:9px;align-items:flex-start;font-size:12px}.candidate-list input{margin-top:3px}
.candidate-list span{display:grid;gap:4px}.candidate-list small{color:#6b7280}
.proposal-results footer{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;font-size:12px}
.comparison-toggle{display:flex!important;grid-auto-flow:column;justify-content:start;align-items:center;gap:8px!important;min-height:40px}
.comparison-toggle input,.comparison-options input{width:16px;min-height:16px}
.comparison-picker,.comparison-results{display:grid;gap:10px;padding:12px;border:1px solid #e5e7eb;border-radius:10px}
.comparison-picker>p,.comparison-results>p{margin:0}
.comparison-options{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px}
.comparison-vehicle-picker{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px;border:1px solid #e5e7eb;border-radius:8px;padding:10px}
.comparison-vehicle-picker legend{font-size:12px;font-weight:700;color:#4b5563}
.comparison-vehicle-picker p{grid-column:1/-1}
.comparison-vehicle-picker label{display:flex;align-items:center;gap:8px;font-size:12px}
.comparison-vehicle-picker input{width:16px;min-height:16px}
.comparison-options label{display:flex;align-items:center;gap:8px;font-size:12px}
.comparison-results h3{margin:0;font-size:15px}
.comparison-result{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:10px;border:1px solid #e5e7eb;border-radius:8px}
.comparison-result.selected{border-color:#b58a17;background:#fffdf5}
.comparison-result p{margin:4px 0 0}
.comparison-result .comparison-error{color:#991b1b}
@media(max-width:600px){.comparison-result{align-items:stretch;flex-direction:column}.comparison-result .button{width:100%}}
</style>
