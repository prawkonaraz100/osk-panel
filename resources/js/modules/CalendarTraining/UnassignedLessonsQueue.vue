<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type Lesson = {
  id: string
  source_id: string
  source_kind: string
  course_enrollment_id: string | null
  event_type: 'general_event' | 'driving_lesson' | 'individual_theory_session' | 'group_theory_session' | 'important_date'
  name: string | null
  starts_at: string
  ends_at: string
  student_id: string | null
  instructor_id: string | null
  vehicle_id: string | null
  location_id: string | null
  custom_meeting_place: string | null
  status: string
  version: number
  all_day?: boolean
  source_date?: string
  important_date_kind?: string
}

type Student = { id: string; first_name: string; last_name: string }
type Instructor = { id: string; first_name: string; last_name: string }
type Vehicle = { id: string; registration_number: string; make: string; model: string }
type AssignmentPreview = {
  state: 'pending' | 'available' | 'conflict' | 'error'
  conflicts: Array<{ resource: string; starts_at: string; ends_at: string }>
  blockers: Array<{ message: string }>
  warnings: Array<{ message: string }>
  error: string
}

const props = defineProps<{
  events: Lesson[]
  students: Student[]
  instructors: Instructor[]
  vehicles: Vehicle[]
  organizationTimezone: string
}>()

const emit = defineEmits<{ edit: [lesson: Lesson]; saved: [count: number] }>()

const selectedIds = ref<string[]>([])
const lessonAssignments = ref<Record<string, { instructor_id: string; vehicle_id: string }>>({})
const busy = ref(false)
const previewLoading = ref(false)
const previewSequence = ref(0)
const previews = ref<Record<string, AssignmentPreview>>({})
const assignmentError = ref('')
const assignmentNotice = ref('')

const lessons = computed(() => props.events
  .filter(lesson => lesson.source_kind === 'training_session'
    && lesson.event_type === 'driving_lesson'
    && lesson.status === 'planned'
    && (!lesson.instructor_id || !lesson.vehicle_id))
  .sort((left, right) => left.starts_at.localeCompare(right.starts_at)
    || left.source_id.localeCompare(right.source_id)))

const missingInstructorCount = computed(() => lessons.value.filter(lesson => !lesson.instructor_id).length)
const missingVehicleCount = computed(() => lessons.value.filter(lesson => !lesson.vehicle_id).length)

function studentName(id: string | null): string {
  if (!id) return 'Nieprzypisany kursant'
  const student = props.students.find(item => item.id === id)
  return student ? student.first_name + ' ' + student.last_name : 'Kursant'
}

function instructorName(id: string | null): string {
  if (!id) return 'Brak instruktora'
  const instructor = props.instructors.find(item => item.id === id)
  return instructor ? instructor.first_name + ' ' + instructor.last_name : 'Instruktor spoza bieżącej listy'
}

function vehicleName(id: string | null): string {
  if (!id) return 'Brak pojazdu'
  const vehicle = props.vehicles.find(item => item.id === id)
  return vehicle ? vehicle.registration_number + ' · ' + vehicle.make + ' ' + vehicle.model : 'Pojazd spoza bieżącej listy'
}

function localDateTime(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', {
    weekday: 'short',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: props.organizationTimezone,
  }).format(new Date(value))
}

function missingLabel(lesson: Lesson): string {
  if (!lesson.instructor_id && !lesson.vehicle_id) return 'Brak instruktora i pojazdu'
  return !lesson.instructor_id ? 'Brak instruktora' : 'Brak pojazdu'
}

function toggleSelection(id: string, checked: boolean): void {
  if (checked && !selectedIds.value.includes(id) && selectedIds.value.length < 20) {
    selectedIds.value = [...selectedIds.value, id]
  } else if (!checked) {
    selectedIds.value = selectedIds.value.filter(value => value !== id)
  }
}

function assignmentFor(lesson: Lesson): { instructor_id: string; vehicle_id: string } {
  return lessonAssignments.value[lesson.source_id] ?? {
    instructor_id: lesson.instructor_id ?? '',
    vehicle_id: lesson.vehicle_id ?? '',
  }
}

function updateLessonAssignment(lesson: Lesson, field: 'instructor_id' | 'vehicle_id', value: string): void {
  const current = assignmentFor(lesson)
  lessonAssignments.value = {
    ...lessonAssignments.value,
    [lesson.source_id]: { ...current, [field]: value },
  }
}

const selectedLessons = computed(() => lessons.value.filter(lesson => selectedIds.value.includes(lesson.source_id)))
const assignmentReady = computed(() => selectedLessons.value.length >= 2
  && selectedLessons.value.length <= 20
  && selectedLessons.value.every(lesson => Boolean(assignmentFor(lesson).instructor_id)
    && Boolean(assignmentFor(lesson).vehicle_id)
    && previews.value[lesson.source_id]?.state === 'available'))

watch([selectedIds, lessonAssignments], () => { void refreshPreviews() }, { deep: true })

async function refreshPreviews(): Promise<void> {
  const sequence = ++previewSequence.value
  previews.value = {}
  assignmentError.value = ''
  const snapshot = selectedLessons.value.map(lesson => ({
    lesson,
    assignment: assignmentFor(lesson),
  }))
  if (snapshot.length < 2 || snapshot.some(item => !item.assignment.instructor_id || !item.assignment.vehicle_id)) {
    previewLoading.value = false
    return
  }
  previewLoading.value = true
  previews.value = Object.fromEntries(snapshot.map(({ lesson }) => [lesson.source_id, {
    state: 'pending', conflicts: [], blockers: [], warnings: [], error: '',
  }]))
  await Promise.all(snapshot.map(async ({ lesson, assignment }) => {
    try {
      const result = await api<{
        available: boolean
        conflicts: AssignmentPreview['conflicts']
        document_checks: { blockers: AssignmentPreview['blockers']; warnings: AssignmentPreview['warnings'] }
      }>('/api/v1/calendar/driving-lessons/' + encodeURIComponent(lesson.source_id) + '/reschedule-preflight', {
        method: 'POST',
        body: JSON.stringify({
          starts_at: lesson.starts_at,
          ends_at: lesson.ends_at,
          instructor_id: assignment.instructor_id,
          vehicle_id: assignment.vehicle_id,
          location_id: lesson.location_id,
        }),
      })
      if (sequence !== previewSequence.value) return
      const blocked = result.data.conflicts.length > 0
        || result.data.document_checks.blockers.length > 0
        || !result.data.available
      previews.value = {
        ...previews.value,
        [lesson.source_id]: {
          state: blocked ? 'conflict' : 'available',
          conflicts: result.data.conflicts,
          blockers: result.data.document_checks.blockers,
          warnings: result.data.document_checks.warnings,
          error: '',
        },
      }
    } catch (caught) {
      if (sequence !== previewSequence.value) return
      previews.value = {
        ...previews.value,
        [lesson.source_id]: {
          state: 'error',
          conflicts: [],
          blockers: [],
          warnings: [],
          error: caught instanceof ApiError ? caught.message : 'Nie udało się sprawdzić dostępności.',
        },
      }
    }
  }))
  if (sequence === previewSequence.value) previewLoading.value = false
}

async function assignSelected(): Promise<void> {
  if (busy.value || !assignmentReady.value) return
  const count = selectedLessons.value.length
  if (!window.confirm(`Przydzielić zasoby do ${count} jazd? Każda jazda otrzyma wskazane w swoim wierszu zasoby. Wszystkie zmiany zapiszą się atomowo.`)) return
  busy.value = true
  assignmentError.value = ''
  assignmentNotice.value = ''
  try {
    const result = await api<{ count: number }>('/api/v1/calendar/driving-lessons/bulk-assign', {
      method: 'POST',
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({
        assignments: selectedLessons.value.map(lesson => ({
          training_session_id: lesson.source_id,
          version: lesson.version,
          ...assignmentFor(lesson),
          location_id: lesson.location_id,
        })),
      }),
    })
    selectedIds.value = []
    lessonAssignments.value = {}
    assignmentNotice.value = `Przydzielono zasoby do ${result.data.count} jazd. Wszystkie zmiany zapisano atomowo.`
    emit('saved', result.data.count)
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [409, 412, 428].includes(caught.status)) {
      assignmentError.value = 'Grafik lub wersja jednej z jazd zmieniły się albo zasób jest zajęty. Żadna pozycja nie została zmieniona; odśwież kalendarz.'
    } else if (caught instanceof ApiError) {
      assignmentError.value = Object.values(caught.fields).flat()[0] ?? caught.message
    } else {
      assignmentError.value = caught instanceof Error ? caught.message : 'Nie udało się zbiorczo przydzielić zasobów.'
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section
    class="unassigned-lesson-queue"
    data-testid="unassigned-lesson-queue"
    aria-labelledby="unassigned-lesson-title"
  >
    <header class="unassigned-queue-heading">
      <div>
        <span class="section-kicker">Porządkowanie grafiku</span>
        <h2 id="unassigned-lesson-title">
          Jazdy do przydzielenia
        </h2>
        <p>Zaplanowane jazdy bez pełnego przydziału zasobów w widocznym tygodniu.</p>
      </div>
      <div
        class="unassigned-queue-summary"
        aria-live="polite"
      >
        <div>
          <strong data-testid="unassigned-total">{{ lessons.length }}</strong>
          <span>Do uzupełnienia</span>
        </div>
        <div>
          <strong data-testid="unassigned-instructor-count">{{ missingInstructorCount }}</strong>
          <span>Bez instruktora</span>
        </div>
        <div>
          <strong data-testid="unassigned-vehicle-count">{{ missingVehicleCount }}</strong>
          <span>Bez pojazdu</span>
        </div>
      </div>
    </header>

    <div
      v-if="lessons.length"
      class="unassigned-bulk-assignment"
      data-testid="unassigned-bulk-assignment"
    >
      <div class="unassigned-bulk-controls">
        <p>Wybierz 2–20 jazd i ustaw instruktora oraz pojazd osobno w każdym wierszu. Najpierw zobaczysz podgląd dostępności i dokumentów dla każdej jazdy; serwer ponownie sprawdzi cały pakiet przed atomowym zapisem.</p>
        <button
          class="button primary"
          type="button"
          :disabled="busy || previewLoading || !assignmentReady"
          @click="assignSelected"
        >
          {{ busy ? 'Przydzielanie…' : previewLoading ? 'Sprawdzanie dostępności…' : `Zapisz przydziały (${selectedIds.length}/20)` }}
        </button>
      </div>
      <p
        v-if="assignmentError"
        class="flash error"
        role="alert"
      >
        {{ assignmentError }}
      </p>
      <p
        v-if="assignmentNotice"
        class="flash success"
        role="status"
      >
        {{ assignmentNotice }}
      </p>
    </div>
    <div
      v-if="lessons.length"
      class="unassigned-queue-list"
    >
      <article
        v-for="lesson in lessons"
        :key="lesson.source_id"
        class="unassigned-lesson-card"
        data-testid="unassigned-lesson-card"
        :data-lesson-id="lesson.source_id"
      >
        <label class="unassigned-select">
          <input
            type="checkbox"
            :checked="selectedIds.includes(lesson.source_id)"
            :disabled="busy || (!selectedIds.includes(lesson.source_id) && selectedIds.length >= 20)"
            @change="toggleSelection(lesson.source_id, !selectedIds.includes(lesson.source_id))"
          >
          Wybierz
        </label>
        <div class="unassigned-lesson-time">
          <strong>{{ localDateTime(lesson.starts_at) }}</strong>
          <span>{{ localDateTime(lesson.ends_at) }}</span>
        </div>
        <div class="unassigned-lesson-details">
          <strong>{{ lesson.name?.trim() || 'Jazda praktyczna' }}</strong>
          <span>Kursant: {{ studentName(lesson.student_id) }}</span>
          <span>Obecnie: {{ instructorName(lesson.instructor_id) }}</span>
          <span>Obecnie: {{ vehicleName(lesson.vehicle_id) }}</span>
          <label>
            Przydziel instruktor
            <select
              :value="assignmentFor(lesson).instructor_id"
              :disabled="busy || !selectedIds.includes(lesson.source_id)"
              @change="updateLessonAssignment(lesson, 'instructor_id', ($event.target as HTMLSelectElement).value)"
            >
              <option value="">Wybierz instruktora</option>
              <option
                v-for="item in instructors"
                :key="item.id"
                :value="item.id"
              >
                {{ item.first_name }} {{ item.last_name }}
              </option>
            </select>
          </label>
          <label>
            Przydziel pojazd
            <select
              :value="assignmentFor(lesson).vehicle_id"
              :disabled="busy || !selectedIds.includes(lesson.source_id)"
              @change="updateLessonAssignment(lesson, 'vehicle_id', ($event.target as HTMLSelectElement).value)"
            >
              <option value="">Wybierz pojazd</option>
              <option
                v-for="item in vehicles"
                :key="item.id"
                :value="item.id"
              >
                {{ item.registration_number }} · {{ item.make }} {{ item.model }}
              </option>
            </select>
          </label>
        </div>
        <div
          v-if="selectedIds.includes(lesson.source_id)"
          class="unassigned-assignment-preview"
          :data-preview-state="previews[lesson.source_id]?.state ?? 'not-started'"
        >
          <p
            v-if="previews[lesson.source_id]?.state === 'pending'"
            role="status"
          >
            Sprawdzanie dostępności zasobów i dokumentów…
          </p>
          <p
            v-else-if="previews[lesson.source_id]?.state === 'available'"
            role="status"
          >
            Dostępność potwierdzona. Brak konfliktów i blokad dokumentów.
          </p>
          <div
            v-else-if="previews[lesson.source_id]?.state === 'conflict'"
            role="alert"
          >
            <strong>Nie można przydzielić tej jazdy w wybranym zestawie.</strong>
            <p
              v-for="(conflict, index) in previews[lesson.source_id].conflicts"
              :key="'conflict-' + index"
            >
              Konflikt: {{ conflict.resource }} · {{ localDateTime(conflict.starts_at) }}–{{ localDateTime(conflict.ends_at) }}
            </p>
            <p
              v-for="(blocker, index) in previews[lesson.source_id].blockers"
              :key="'blocker-' + index"
            >
              {{ blocker.message }}
            </p>
            <p
              v-for="(warning, index) in previews[lesson.source_id].warnings"
              :key="'warning-' + index"
            >
              {{ warning.message }}
            </p>
          </div>
          <p
            v-else-if="previews[lesson.source_id]?.state === 'error'"
            role="alert"
          >
            {{ previews[lesson.source_id].error }} Nie można zatwierdzić pakietu bez udanego podglądu.
          </p>
        </div>
        <div class="unassigned-lesson-action">
          <span class="unassigned-missing-label">{{ missingLabel(lesson) }}</span>
          <button
            class="button primary"
            type="button"
            :aria-label="'Uzupełnij przydział: ' + (lesson.name?.trim() || 'Jazda praktyczna')"
            @click="emit('edit', lesson)"
          >
            Uzupełnij przydział
          </button>
        </div>
      </article>
    </div>

    <div
      v-else
      class="unassigned-queue-empty"
      role="status"
      data-testid="unassigned-lesson-empty"
    >
      <strong>Wszystkie zaplanowane jazdy mają wymagane przydziały.</strong>
      <p>Jeśli dodasz jazdę bez instruktora lub pojazdu, pojawi się tutaj po odświeżeniu kalendarza.</p>
    </div>

    <p class="unassigned-queue-note">
      Wybór zasobów jest niezależny dla każdej jazdy. Zaznaczenie i ustawienie wierszy niczego nie zapisuje; dopiero jedno jawne zatwierdzenie zapisuje całą paczkę albo wycofuje ją w całości.
    </p>
  </section>
</template>

<style scoped>
.unassigned-lesson-queue { display: grid; gap: 16px; padding: 16px; border: 1px solid #dfe3e8; border-radius: 12px; background: #fff; }
.unassigned-queue-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 18px; flex-wrap: wrap; }
.unassigned-queue-heading h2 { margin: 3px 0 5px; font-size: 19px; }
.unassigned-queue-heading p { margin: 0; color: #64748b; font-size: 13px; }
.unassigned-queue-summary { display: flex; flex-wrap: wrap; gap: 8px; }
.unassigned-queue-summary > div { display: grid; min-width: 108px; gap: 2px; padding: 9px 12px; border: 1px solid #e2e8f0; border-radius: 9px; background: #f8fafc; }
.unassigned-queue-summary strong { font-size: 20px; font-variant-numeric: tabular-nums; }
.unassigned-queue-summary span { color: #64748b; font-size: 11px; }
.unassigned-queue-list { display: grid; gap: 8px; }
.unassigned-lesson-card { display: grid; grid-template-columns: auto minmax(150px, .8fr) minmax(220px, 1.4fr) minmax(180px, .8fr); align-items: center; gap: 14px; padding: 12px; border: 1px solid #e2e8f0; border-radius: 9px; }
.unassigned-bulk-assignment { display: grid; gap: 8px; padding: 12px; border: 1px solid #e2e8f0; border-radius: 9px; background: #f8fafc; }
.unassigned-bulk-controls { display: flex; align-items: end; gap: 12px; flex-wrap: wrap; }
.unassigned-bulk-controls label { display: grid; gap: 4px; min-width: 190px; color: #475569; font-size: 12px; font-weight: 700; }
.unassigned-bulk-controls select { min-height: 40px; border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 9px; background: #fff; font: inherit; }
.unassigned-select { display: flex; align-items: center; gap: 6px; color: #475569; font-size: 12px; white-space: nowrap; }
.unassigned-lesson-time, .unassigned-lesson-details, .unassigned-lesson-action { display: grid; gap: 4px; min-width: 0; }
.unassigned-assignment-preview { grid-column: 2 / -1; padding: 9px 12px; border-radius: 8px; background: #f8fafc; font-size: 12px; }
.unassigned-assignment-preview p { margin: 3px 0; }
.unassigned-assignment-preview [role="alert"] { color: #b91c1c; }
.unassigned-assignment-preview [data-preview-state="available"] { color: #166534; }
.unassigned-lesson-details label { display: grid; gap: 3px; color: #475569; font-size: 11px; font-weight: 700; }
.unassigned-lesson-details select { width: 100%; min-height: 36px; border: 1px solid #cbd5e1; border-radius: 7px; padding: 0 7px; background: #fff; font: inherit; }
.unassigned-lesson-time strong, .unassigned-lesson-details strong { color: #1f2937; font-size: 13px; }
.unassigned-lesson-time span, .unassigned-lesson-details span { color: #64748b; font-size: 12px; overflow-wrap: anywhere; }
.unassigned-lesson-action { justify-items: start; }
.unassigned-missing-label { color: #92400e; font-size: 12px; font-weight: 700; }
.unassigned-lesson-action .button { min-height: 40px; }
.unassigned-queue-empty { padding: 28px 16px; border: 1px dashed #cbd5e1; border-radius: 9px; text-align: center; }
.unassigned-queue-empty p { margin: 7px 0 0; color: #64748b; font-size: 13px; }
.unassigned-queue-note { margin: 0; color: #64748b; font-size: 12px; }
.button { min-height: 40px; border: 1px solid #dfe2e6; border-radius: 9px; padding: 0 14px; cursor: pointer; font: inherit; font-weight: 700; }
.button.primary { border-color: #efc54f; background: #efc54f; color: #2b2515; }
@media (max-width: 760px) {
  .unassigned-lesson-card { grid-template-columns: 1fr; gap: 10px; }
  .unassigned-select { order: -1; }
  .unassigned-queue-summary { width: 100%; }
  .unassigned-queue-summary > div { flex: 1 1 100px; }
  .unassigned-lesson-action { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; }
}
</style>
