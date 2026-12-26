<script setup lang="ts">
import PrivateViews from '../ResourcesCore/PrivateViews.vue'
import { onMounted, ref } from 'vue'
import { api, ApiError } from '../ResourcesCore/api'

type Part = { minimum_minutes: number; remaining_minutes: number; exam_required: boolean; training_required: boolean }
type Row = {
  course_id: string
  version: number
  student_id: string
  student_name: string
  category: string
  stage: string
  location_id: string | null
  lead_instructor_id: string | null
  started_at: string
  interrupted_at: string | null
  unfinished_count: number
  oldest_unfinished_end: string | null
  unfinished_instructor_id: string | null
  last_attendance: string | null
  next_lesson: string | null
  theory_attempts: number
  practical_attempts: number
  hours: null | {
    totals: { theory_minutes: number; practical_minutes: number }
    assessment: { theory: Part; practical: Part; blockers: string[]; exemption_basis_code: string | null }
  }
}
type Result = { data: Row[]; meta: { page: number; last_page: number; total: number } }
defineProps<{
  categories: { code: string }[]
  stages: { value: string; label: string; blocked?: boolean }[]
  locations: { id: string; name: string }[]
  instructors: { id: string; first_name: string; last_name: string }[]
  instructorMap: Map<string, string>
  locationMap: Map<string, string>
  stageLabel: (value: string) => string
}>()
const parts = [
  { key: 'theory', label: 'Teoria', minutes: 'theory_minutes', attempts: 'theory_attempts' },
  { key: 'practical', label: 'Praktyka', minutes: 'practical_minutes', attempts: 'practical_attempts' },
] as const
const segmentDefaults = { exam_result: '', course_balance: '', contact_on: '' }
const filters = ref({
  ...segmentDefaults,
  location_id: '', lead_instructor_id: '', category: '', training_stage: '', without_next_lesson: false,
  progress_condition: '', no_attendance_since: '', next_lesson_by: '',
})
const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Warsaw' }).format(new Date())
const report = ref<Result | null>(null)
const error = ref('')
const loading = ref(false)
const date = new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Warsaw' })
const coursePermissions = new Set((document.querySelector<HTMLMetaElement>('meta[name="course-permissions"]')?.content ?? '').split(','))
const canEditCourses = coursePermissions.has('courses.edit')
const selectedCourseIds = ref<string[]>([])
const selectedInstructorId = ref('')
const pendingInstructorId = ref('')
const confirmingAssignment = ref(false)
const assigning = ref(false)
const assignmentMessage = ref('')
const assignmentFailures = ref<Array<{ student: string; message: string }>>([])

function duration(minutes: number): string {
  return Math.floor(minutes / 60) + ' godz. ' + minutes % 60 + ' min'
}

async function load(page = 1): Promise<void> {
  selectedCourseIds.value = []
  confirmingAssignment.value = false
  assignmentMessage.value = ''
  assignmentFailures.value = []
  const params = new URLSearchParams({ course_progress: 'true', page: String(page), per_page: '10' })
  for (const [key, value] of Object.entries(filters.value)) {
    if (key === 'next_lesson_by' && filters.value.without_next_lesson) continue
    if (value) params.set(key, String(value))
  }
  error.value = ''
  report.value = null
  loading.value = true
  try {
    report.value = (await api<Result>('/api/v1/students?' + params.toString())).data
  } catch (caught: unknown) {
    if (caught instanceof ApiError && caught.status === 422) {
      error.value = 'Sprawdź daty. Początek okresu bez obecności nie może przypadać w przyszłości.'
      return
    }
    error.value = caught instanceof ApiError && caught.status === 403
      ? 'Brak dostępu do pełnego raportu postępów. Sprawdź uprawnienia do wyników egzaminów, finansów i zapytań dla wybranych filtrów.'
      : 'Nie udało się pobrać raportu. Spróbuj ponownie.'
  } finally {
    loading.value = false
  }
}

onMounted(() => { void load() })

function restoreView(value: typeof filters.value) {
  filters.value = { ...segmentDefaults, ...value }
  void load()
}

function toggleCurrentPage(event: Event): void {
  const checked = (event.target as HTMLInputElement).checked
  selectedCourseIds.value = checked ? (report.value?.data.map(row => row.course_id) ?? []) : []
  confirmingAssignment.value = false
}

function prepareAssignment(): void {
  if (!selectedInstructorId.value || selectedCourseIds.value.length === 0) return
  pendingInstructorId.value = selectedInstructorId.value
  confirmingAssignment.value = true
}

function cancelAssignment(): void {
  confirmingAssignment.value = false
  pendingInstructorId.value = ''
}

async function assignSelectedCourses(): Promise<void> {
  const selectedRows = report.value?.data.filter(row => selectedCourseIds.value.includes(row.course_id)) ?? []
  if (!canEditCourses || !pendingInstructorId.value || selectedRows.length === 0 || assigning.value) return

  assigning.value = true
  const failures: Array<{ student: string; message: string }> = []
  let succeeded = 0

  for (const row of selectedRows) {
    try {
      await api<{ id: string; version: number }>(`/api/v1/course-enrollments/${row.course_id}`, {
        method: 'PATCH',
        headers: { 'If-Match': `"v${row.version}"` },
        body: JSON.stringify({ lead_instructor_id: pendingInstructorId.value }),
      })
      succeeded += 1
    } catch (caught: unknown) {
      const message = caught instanceof ApiError && caught.status === 403
        ? 'Brak uprawnienia do edycji tego kursu.'
        : caught instanceof ApiError && caught.status === 409
          ? 'Kurs zmienił się od czasu pobrania raportu. Odśwież raport i zweryfikuj przypisanie.'
          : 'Nie udało się zapisać przypisania. Wymagana ręczna weryfikacja.'
      failures.push({ student: row.student_name, message })
    }
  }

  const page = report.value?.meta.page ?? 1
  selectedCourseIds.value = []
  confirmingAssignment.value = false
  pendingInstructorId.value = ''
  await load(page)
  assignmentMessage.value = `Zapisano przypisanie dla ${succeeded} z ${selectedRows.length} kursów.`
  assignmentFailures.value = failures
  assigning.value = false
}
</script>

<template>
  <section
    class="table-card progress-report"
    aria-label="Raport postępów"
  >
    <h3>{{ filters.progress_condition === 'interrupted' ? 'Kursy przerwane' : 'Postępy na aktywnych kursach' }}</h3>
    <p>Godziny zegarowe · terminy według czasu w Polsce · ostatnia obecność na zakończonych zajęciach</p>
    <PrivateViews
      area="progress"
      label="postępy"
      :filters="filters"
      :busy="loading"
      :can-view-team="false"
      :can-manage-team="false"
      @apply="restoreView"
    />
    <fieldset
      :disabled="loading"
      @input="report = null; selectedCourseIds = []; confirmingAssignment = false"
      @change="report = null; selectedCourseIds = []; confirmingAssignment = false"
    >
      <label>Oddział
        <select v-model="filters.location_id">
          <option value="">
            Wszystkie
          </option>
          <option
            v-for="item in locations"
            :key="item.id"
            :value="item.id"
          >
            {{ item.name }}
          </option>
        </select>
      </label>
      <label>Instruktor prowadzący
        <select v-model="filters.lead_instructor_id">
          <option value="">
            Wszystkie
          </option>
          <option
            v-for="item in instructors"
            :key="item.id"
            :value="item.id"
          >
            {{ item.first_name + ' ' + item.last_name }}
          </option>
        </select>
      </label>
      <label>Kategoria
        <select v-model="filters.category">
          <option value="">
            Wszystkie
          </option>
          <option
            v-for="item in categories"
            :key="item.code"
            :value="item.code"
          >
            {{ item.code }}
          </option>
        </select>
      </label>
      <label>Etap
        <select v-model="filters.training_stage">
          <option value="">
            Wszystkie
          </option>
          <option
            v-for="item in stages.filter(stage => !stage.blocked)"
            :key="item.value"
            :value="item.value"
          >
            {{ item.label }}
          </option>
        </select>
      </label>
      <label>Stan kursu
        <select v-model="filters.progress_condition">
          <option value="">
            Wszystkie aktywne
          </option>
          <option value="no_attendance">
            Bez potwierdzonej obecności
          </option>
          <option value="unfinished">
            Zajęcia po terminie bez zamknięcia
          </option>
          <option value="requirements">
            Wymagania do weryfikacji
          </option>
          <option value="interrupted">
            Kursy przerwane
          </option>
        </select>
      </label>
      <label>Wynik egzaminu wewnętrznego
        <select v-model="filters.exam_result">
          <option value="">Dowolny</option>
          <option value="theory_passed">Teoria zdana</option>
          <option value="theory_failed">Teoria niezdana bez zdanej poprawki</option>
          <option value="practical_passed">Praktyka zdana</option>
          <option value="practical_failed">Praktyka niezdana bez zdanej poprawki</option>
        </select>
      </label>
      <label>Saldo kursu
        <select v-model="filters.course_balance">
          <option value="">Dowolne</option>
          <option value="outstanding">Pozostało do zapłaty</option>
          <option value="settled">Rozliczony</option>
          <option value="uncharged">Bez aktywnych naliczeń</option>
        </select>
      </label>
      <label>Planowany kontakt z zapytania kursanta (czas szkoły)
        <input
          v-model="filters.contact_on"
          type="date"
        >
      </label>
      <label>Bez potwierdzonej obecności od
        <input
          v-model="filters.no_attendance_since"
          type="date"
          :max="today"
        >
      </label>
      <label>Następna jazda do
        <input
          v-model="filters.next_lesson_by"
          type="date"
          :disabled="filters.without_next_lesson"
        >
      </label>
      <label>
        <input
          v-model="filters.without_next_lesson"
          type="checkbox"
        >
        Bez zaplanowanej jazdy
      </label>
      <button
        type="button"
        class="button primary"
        @click="load()"
      >
        Pokaż raport
      </button>
    </fieldset>
    <p v-if="loading">
      Pobieranie postępów…
    </p>
    <p
      v-if="error"
      role="alert"
    >
      {{ error }}
    </p>
    <template v-if="report">
      <p v-if="!report.data.length">
        {{ filters.progress_condition === 'interrupted' ? 'Brak przerwanych kursów dla wybranych filtrów.' : 'Brak aktywnych kursów dla wybranych filtrów.' }}
      </p>
      <section
        v-if="canEditCourses && report.data.length"
        class="bulk-course-assignment"
        aria-label="Masowe przypisanie instruktora prowadzącego"
      >
        <p>
          Możesz zaznaczyć kursy tylko z tej strony raportu. Każdy zapis jest osobnym poleceniem i podlega aktualnej wersji kursu oraz uprawnieniom.
        </p>
        <label>
          Nowy instruktor prowadzący
          <select
            v-model="selectedInstructorId"
            :disabled="assigning || confirmingAssignment"
          >
            <option value="">
              Wybierz aktywnego instruktora
            </option>
            <option
              v-for="item in instructors"
              :key="item.id"
              :value="item.id"
            >
              {{ item.first_name + ' ' + item.last_name }}
            </option>
          </select>
        </label>
        <p>
          Zaznaczono kursów: {{ selectedCourseIds.length }}
        </p>
        <button
          v-if="!confirmingAssignment"
          type="button"
          class="button primary"
          :disabled="assigning || !selectedInstructorId || selectedCourseIds.length === 0"
          @click="prepareAssignment"
        >
          Przygotuj przypisanie
        </button>
        <div
          v-else
          class="bulk-confirmation"
        >
          <p>
            Potwierdź przypisanie instruktora {{ instructors.find(item => item.id === pendingInstructorId)?.first_name }} {{ instructors.find(item => item.id === pendingInstructorId)?.last_name }} do {{ selectedCourseIds.length }} wybranych kursów.
          </p>
          <button
            type="button"
            class="button primary"
            :disabled="assigning"
            @click="assignSelectedCourses"
          >
            {{ assigning ? 'Zapisywanie…' : 'Potwierdź przypisanie' }}
          </button>
          <button
            type="button"
            class="button ghost"
            :disabled="assigning"
            @click="cancelAssignment"
          >
            Anuluj
          </button>
        </div>
        <p
          v-if="assignmentMessage"
          role="status"
        >
          {{ assignmentMessage }}
        </p>
        <ul
          v-if="assignmentFailures.length"
          class="bulk-failures"
          aria-label="Kursy wymagające ręcznej weryfikacji"
        >
          <li
            v-for="(failure, index) in assignmentFailures"
            :key="failure.student + ':' + index"
          >
            {{ failure.student }} — {{ failure.message }}
          </li>
        </ul>
      </section>
      <div
        v-if="report.data.length"
        class="report-scroll"
      >
        <table class="student-table">
          <caption>Kursy: {{ report.meta.total }} · strona {{ report.meta.page }} z {{ report.meta.last_page }}</caption>
          <thead>
            <tr>
              <th v-if="canEditCourses">
                <input
                  type="checkbox"
                  aria-label="Zaznacz wszystkie kursy na tej stronie"
                  :checked="report.data.length > 0 && report.data.every(row => selectedCourseIds.includes(row.course_id))"
                  @change="toggleCurrentPage"
                >
              </th>
              <th>Kursant i etap</th>
              <th>Oddział i prowadzący</th>
              <th>Realizacja i braki</th>
              <th>Obecność i następna jazda</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in report.data"
              :key="row.course_id"
            >
              <td v-if="canEditCourses">
                <input
                  v-model="selectedCourseIds"
                  type="checkbox"
                  :value="row.course_id"
                  :aria-label="`Zaznacz kurs ${row.student_name}`"
                  @change="confirmingAssignment = false"
                >
              </td>
              <td>
                <a :href="`/kursanci/${row.student_id}?progress_course=${row.course_id}`">{{ row.student_name }} · {{ row.category }}</a>
                <div>{{ stageLabel(row.stage) }}</div>
                <div>Rozpoczęcie: {{ date.format(new Date(row.started_at)) }}</div>
                <strong v-if="row.interrupted_at">Przerwano: {{ date.format(new Date(row.interrupted_at)) }}</strong>
              </td>
              <td>
                {{ row.location_id ? locationMap.get(row.location_id) ?? 'Oddział niedostępny' : 'Bez oddziału' }}
                <div>{{ row.lead_instructor_id ? instructorMap.get(row.lead_instructor_id) ?? 'Dane niedostępne' : 'Bez prowadzącego' }}</div>
              </td>
              <td>
                <template v-if="row.hours">
                  <div
                    v-for="part in parts"
                    :key="part.key"
                  >
                    <strong>{{ part.label }} · {{ duration(row.hours.totals[part.minutes]) }}</strong>
                    <span v-if="row.hours.assessment[part.key].training_required">
                      z {{ duration(row.hours.assessment[part.key].minimum_minutes) }} · pozostało {{ duration(row.hours.assessment[part.key].remaining_minutes) }}
                    </span>
                    <span v-else> · szkolenie niewymagane</span>
                    <div>
                      Egzamin {{ !row.hours.assessment[part.key].exam_required ? 'niewymagany' : row.hours.assessment.blockers.includes(part.key + '_exam') ? 'do zaliczenia' : 'zdany' }} · próby: {{ row[part.attempts] }}
                    </div>
                  </div>
                  <small v-if="row.hours.assessment.exemption_basis_code">Zwolnienie: {{ row.hours.assessment.exemption_basis_code }}</small>
                </template>
                <strong v-else>Sprawdź profil wymagań kursu</strong>
              </td>
              <td>
                <div v-if="row.oldest_unfinished_end">
                  <strong>Zajęcia po terminie bez zamknięcia: {{ row.unfinished_count }}</strong>
                  <div>Najwcześniejszy planowany koniec: {{ date.format(new Date(row.oldest_unfinished_end)) }}</div>
                  <div>Instruktor tych zajęć: {{ row.unfinished_instructor_id ? instructorMap.get(row.unfinished_instructor_id) ?? 'Dane niedostępne' : 'Bez prowadzącego' }}</div>
                </div>
                Ostatnia obecność: {{ row.last_attendance ? date.format(new Date(row.last_attendance)) : 'brak' }}
                <div>{{ row.next_lesson ? 'Następna jazda: ' + date.format(new Date(row.next_lesson)) : 'Brak zaplanowanej jazdy' }}</div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="report.meta.last_page > 1">
        <button
          type="button"
          :disabled="report.meta.page === 1"
          @click="load(report.meta.page - 1)"
        >
          Poprzednia
        </button>
        <button
          type="button"
          :disabled="report.meta.page === report.meta.last_page"
          @click="load(report.meta.page + 1)"
        >
          Następna
        </button>
      </div>
    </template>
  </section>
</template>

<style scoped>
.progress-report { padding: 1rem; margin-bottom: 1rem; }
.bulk-course-assignment { display: flex; flex-wrap: wrap; align-items: end; gap: .75rem; margin: 1rem 0; padding: .75rem; border: 1px solid #cbd5e1; border-radius: .5rem; }
.bulk-course-assignment p { flex-basis: 100%; margin: 0; }
.bulk-confirmation { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.bulk-failures { flex-basis: 100%; margin: 0; }
fieldset { display: flex; flex-wrap: wrap; align-items: end; gap: .75rem; border: 0; padding: 0; }
select, input[type='date'] { display: block; max-width: 16rem; padding: .5rem; border: 1px solid #aebac8; border-radius: .4rem; }
.report-scroll { overflow-x: auto; }
table { min-width: 850px; }
caption { padding: .75rem; text-align: left; }
td { vertical-align: top; white-space: normal; }
td > div { margin-top: .4rem; }
</style>
