<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { localMinute, zonedInstant } from './warsawTime'

type Lesson = {
  source_id: string
  student_id: string | null
  event_type: string
  name: string | null
  starts_at: string
  ends_at: string
  instructor_id: string | null
  vehicle_id: string | null
  location_id: string | null
  status: string
  version: number
}
type Staff = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Vehicle = { id: string; registration_number: string; make: string; model: string; archived_at: string | null }
type Location = { id: string; name: string; city_name: string; archived_at: string | null }
type Student = { id: string; first_name: string; last_name: string }

const props = defineProps<{
  events: Lesson[]
  instructors: Staff[]
  students: Student[]
  vehicles: Vehicle[]
  locations: Location[]
  organizationTimezone: string
  initialSelectedIds?: string[]
  selectionScopeIds?: string[]
}>()
const emit = defineEmits<{ close: []; saved: [count: number] }>()

const selectedIds = ref<string[]>(props.initialSelectedIds?.slice(0, 20) ?? [])
const search = ref('')
const shiftDays = ref(1)
const replacementInstructor = ref('')
const replacementVehicle = ref('')
const replacementLocation = ref('')
const busy = ref(false)
const error = ref('')
const notice = ref('')
const shiftDaysInput = ref<HTMLInputElement | null>(null)

onMounted(() => {
  shiftDaysInput.value?.focus()
})

const lessons = computed(() => props.events
  .filter((event) => event.event_type === 'driving_lesson' && event.status === 'planned' && (!props.selectionScopeIds || props.selectionScopeIds.includes(event.source_id)))
  .sort((left, right) => left.starts_at.localeCompare(right.starts_at)))
const filteredLessons = computed(() => {
  const query = normalizeSearch(search.value.trim())
  if (!query) return lessons.value
  return lessons.value.filter((lesson) => searchableLessonText(lesson).includes(query))
})
const selectedLessons = computed(() => lessons.value.filter((lesson) => selectedIds.value.includes(lesson.source_id)))
const activeInstructors = computed(() => props.instructors.filter((item) => item.archived_at === null))
const activeVehicles = computed(() => props.vehicles.filter((item) => item.archived_at === null))
const activeLocations = computed(() => props.locations.filter((item) => item.archived_at === null))

function shiftedLocalMinute(value: string, days: number): string {
  const local = localMinute(value, props.organizationTimezone)
  const [date, time] = local.split('T')
  const [year, month, day] = date.split('-').map(Number)
  const shifted = new Date(Date.UTC(year, month - 1, day + days, 12))
  const nextDate = [
    shifted.getUTCFullYear(),
    String(shifted.getUTCMonth() + 1).padStart(2, '0'),
    String(shifted.getUTCDate()).padStart(2, '0'),
  ].join('-')
  return `${nextDate}T${time}`
}

function normalizeSearch(value: string): string {
  return value.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLocaleLowerCase('pl-PL').replace(/ł/g, 'l')
}

function resourceLabel(lesson: Lesson): string {
  const instructor = props.instructors.find((item) => item.id === lesson.instructor_id)
  const vehicle = props.vehicles.find((item) => item.id === lesson.vehicle_id)
  const location = props.locations.find((item) => item.id === lesson.location_id)
  const parts = [
    instructor ? `${instructor.first_name} ${instructor.last_name}` : 'brak instruktora',
    vehicle ? `${vehicle.registration_number} · ${vehicle.make} ${vehicle.model}` : 'bez pojazdu',
    location ? `${location.name} · ${location.city_name}` : 'brak lokalizacji',
  ]
  return parts.join(' · ')
}

function searchableLessonText(lesson: Lesson): string {
  const student = props.students.find((item) => item.id === lesson.student_id)
  return normalizeSearch([
    lesson.name ?? '',
    localMinute(lesson.starts_at, props.organizationTimezone),
    localMinute(lesson.ends_at, props.organizationTimezone),
    lesson.student_id ?? '',
    student ? `${student.first_name} ${student.last_name}` : '',
    resourceLabel(lesson),
  ].join(' '))
}

function toggleSelection(id: string, checked: boolean): void {
  if (checked && !selectedIds.value.includes(id) && selectedIds.value.length < 20) {
    selectedIds.value = [...selectedIds.value, id]
  } else if (!checked) {
    selectedIds.value = selectedIds.value.filter((value) => value !== id)
  }
}

async function save(): Promise<void> {
  if (busy.value || selectedLessons.value.length < 2 || selectedLessons.value.length > 20) return
  const confirmation = `Przesunąć ${selectedLessons.value.length} jazdy o ${shiftDays.value} dni? Wszystkie pozycje zostaną sprawdzone i zapisane razem; przy konflikcie żadna nie zostanie zmieniona.`
  if (!window.confirm(confirmation)) return
  busy.value = true
  error.value = ''
  notice.value = ''

  try {
    const updates = selectedLessons.value.map((lesson) => {
      const startsAtLocal = shiftedLocalMinute(lesson.starts_at, shiftDays.value)
      const endsAtLocal = shiftedLocalMinute(lesson.ends_at, shiftDays.value)
      const startsAt = zonedInstant(startsAtLocal, props.organizationTimezone)
      const endsAt = zonedInstant(endsAtLocal, props.organizationTimezone)
      if (!startsAt || !endsAt) {
        throw new Error('Przesunięcie trafia w nieistniejącą lub powtórzoną godzinę lokalną. Zmień liczbę dni albo przeplanuj tę jazdę osobno.')
      }
      const originalDuration = new Date(lesson.ends_at).getTime() - new Date(lesson.starts_at).getTime()
      if (new Date(endsAt).getTime() - new Date(startsAt).getTime() !== originalDuration) {
        throw new Error('Przesunięcie zmieniłoby rzeczywisty czas trwania jazdy na granicy zmiany czasu. Przeplanuj tę jazdę osobno.')
      }
      if (!lesson.instructor_id && !replacementInstructor.value) {
        throw new Error('Każda zaznaczona jazda musi mieć przypisanego instruktora.')
      }
      return {
        training_session_id: lesson.source_id,
        version: lesson.version,
        starts_at: startsAt,
        ends_at: endsAt,
        instructor_id: replacementInstructor.value || lesson.instructor_id as string,
        vehicle_id: replacementVehicle.value || lesson.vehicle_id,
        location_id: replacementLocation.value || lesson.location_id,
      }
    })

    const result = await api<{ count: number; updated: { id: string; starts_at: string; ends_at: string; version: number; course_enrollment_id: string }[] }>('/api/v1/calendar/driving-lessons/bulk-reschedule', {
      method: 'POST',
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({ updates }),
    })
    notice.value = `Przesunięto ${result.data.count} jazdy. Wszystkie zmiany zapisano atomowo.`
    emit('saved', result.data.count)
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [409, 412, 428].includes(caught.status)) {
      error.value = 'Grafik lub wersja jednej z jazd zmieniły się. Żadna jazda nie została przesunięta; odśwież kalendarz i spróbuj ponownie.'
    } else if (caught instanceof ApiError) {
      error.value = Object.values(caught.fields).flat()[0] ?? caught.message
    } else {
      error.value = caught instanceof Error ? caught.message : 'Nie udało się przesunąć zaznaczonych jazd.'
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section
    class="bulk-reschedule-backdrop"
    role="presentation"
    data-testid="bulk-reschedule-backdrop"
  >
    <div
      class="bulk-reschedule-dialog"
      role="dialog"
      aria-modal="true"
      aria-labelledby="bulk-reschedule-title"
      data-testid="bulk-driving-lesson-reschedule"
      @keydown.esc.stop.prevent="!busy && emit('close')"
    >
      <header>
        <div>
          <h2 id="bulk-reschedule-title">
            Zbiorcze przeplanowanie jazd
          </h2>
          <p>
            Przesunięcie zachowuje lokalną godzinę, czas trwania i bieżące
            przydziały. Strefa szkoły: {{ organizationTimezone }}.
          </p>
        </div>
        <button
          class="button ghost"
          type="button"
          :disabled="busy"
          @click="emit('close')"
        >
          Zamknij
        </button>
      </header>

      <div class="bulk-reschedule-controls">
        <label>
          Przesuń o liczbę dni
          <input
            ref="shiftDaysInput"
            v-model.number="shiftDays"
            type="number"
            min="1"
            max="14"
            step="1"
            :disabled="busy"
          >
        </label>
        <label>
          Zastępczy instruktor (opcjonalnie)
          <select
            v-model="replacementInstructor"
            :disabled="busy"
          >
            <option value="">
              Bez zmian dla każdej jazdy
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
        <label>
          Zastępczy pojazd (opcjonalnie)
          <select
            v-model="replacementVehicle"
            :disabled="busy"
          >
            <option value="">
              Bez zmian dla każdej jazdy
            </option>
            <option
              v-for="item in activeVehicles"
              :key="item.id"
              :value="item.id"
            >
              {{ item.registration_number }} · {{ item.make }} {{ item.model }}
            </option>
          </select>
        </label>
        <label>
          Zastępcza lokalizacja (opcjonalnie)
          <select
            v-model="replacementLocation"
            :disabled="busy"
          >
            <option value="">
              Bez zmian dla każdej jazdy
            </option>
            <option
              v-for="item in activeLocations"
              :key="item.id"
              :value="item.id"
            >
              {{ item.name }} · {{ item.city_name }}
            </option>
          </select>
        </label>
      </div>

      <p class="bulk-reschedule-help">
        Zaznacz od 2 do 20 zaplanowanych jazd z aktualnie załadowanego okresu.
        Możesz wskazać wspólny zasób zastępczy; puste pole zachowuje przydział
        każdej jazdy.
      </p>
      <label class="bulk-reschedule-search">
        Szukaj jazdy
        <input
          v-model="search"
          type="search"
          aria-label="Szukaj jazdy po nazwie, dacie, kursancie lub zasobie"
          placeholder="Nazwa, data, kursant, instruktor, pojazd lub lokalizacja"
          :disabled="busy"
        >
      </label>
      <p
        class="bulk-reschedule-count"
        role="status"
        aria-live="polite"
      >
        Widoczne: {{ filteredLessons.length }} z {{ lessons.length }} · Zaznaczone: {{ selectedLessons.length }}
      </p>
      <div class="bulk-reschedule-list">
        <label
          v-for="lesson in filteredLessons"
          :key="lesson.source_id"
          class="bulk-reschedule-row"
          :data-lesson-id="lesson.source_id"
        >
          <input
            type="checkbox"
            :value="lesson.source_id"
            :checked="selectedIds.includes(lesson.source_id)"
            :disabled="busy || (selectedIds.length >= 20 && !selectedIds.includes(lesson.source_id))"
            @change="toggleSelection(lesson.source_id, ($event.target as HTMLInputElement).checked)"
          >
          <span>
            <strong>{{ lesson.name || 'Jazda praktyczna' }}</strong>
            <small>
              {{ localMinute(lesson.starts_at, organizationTimezone) }}–{{ localMinute(lesson.ends_at, organizationTimezone) }}
              · {{ resourceLabel(lesson) }}
            </small>
          </span>
        </label>
        <p v-if="lessons.length === 0">
          W aktualnie załadowanym okresie nie ma zaplanowanych jazd.
        </p>
        <p
          v-else-if="filteredLessons.length === 0"
          role="status"
        >
          Brak jazd pasujących do wyszukiwania. Wyczyść pole, aby wrócić do całej listy.
        </p>
      </div>

      <p
        v-if="error"
        class="bulk-reschedule-error"
        role="alert"
      >
        {{ error }}
      </p>
      <p
        v-if="notice"
        class="bulk-reschedule-notice"
        role="status"
      >
        {{ notice }}
      </p>

      <footer>
        <span>{{ selectedLessons.length }} / 20 zaznaczonych</span>
        <button
          class="button ghost"
          type="button"
          :disabled="busy"
          @click="emit('close')"
        >
          Anuluj
        </button>
        <button
          class="button primary"
          type="button"
          :disabled="busy || selectedLessons.length < 2 || selectedLessons.length > 20 || shiftDays < 1 || shiftDays > 14 || !Number.isInteger(shiftDays)"
          @click="save"
        >
          {{ busy ? 'Zapisywanie…' : 'Przesuń zaznaczone jazdy' }}
        </button>
      </footer>
    </div>
  </section>
</template>

<style scoped>
.bulk-reschedule-backdrop {
  position: fixed;
  inset: 0;
  z-index: 80;
  display: grid;
  place-items: center;
  overflow-y: auto;
  padding: 18px;
  background: rgb(17 24 39 / 48%);
}
.bulk-reschedule-dialog {
  width: min(920px, 100%);
  max-height: min(90vh, 900px);
  overflow: auto;
  padding: 22px;
  border: 1px solid #e5e7eb;
  border-radius: 14px;
  background: #fff;
  box-shadow: 0 24px 70px rgb(17 24 39 / 22%);
}
.bulk-reschedule-dialog header,
.bulk-reschedule-dialog footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}
.bulk-reschedule-dialog h2 { margin: 0; }
.bulk-reschedule-dialog p { color: #4b5563; }
.bulk-reschedule-controls {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}
.bulk-reschedule-controls label {
  display: grid;
  gap: 6px;
  font-weight: 650;
}
.bulk-reschedule-controls input,
.bulk-reschedule-controls select {
  min-height: 42px;
  min-width: 0;
  padding: 8px 10px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font: inherit;
}
.bulk-reschedule-help { margin: 16px 0 8px; }
.bulk-reschedule-search { display: grid; gap: 6px; margin-top: 12px; font-weight: 650; }
.bulk-reschedule-search input { min-height: 42px; min-width: 0; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; font: inherit; }
.bulk-reschedule-count { margin: 8px 0; font-size: .9rem; }
.bulk-reschedule-list {
  display: grid;
  gap: 6px;
  max-height: 320px;
  overflow-y: auto;
  padding: 8px;
  border: 1px solid #e5e7eb;
  border-radius: 10px;
}
.bulk-reschedule-row {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 8px;
  border-bottom: 1px solid #f1f5f9;
}
.bulk-reschedule-row span { display: grid; gap: 3px; }
.bulk-reschedule-row small { color: #64748b; }
.bulk-reschedule-error { color: #b91c1c !important; }
.bulk-reschedule-notice { color: #166534 !important; }
.bulk-reschedule-dialog footer { justify-content: flex-end; padding-top: 16px; }
.bulk-reschedule-dialog footer > span { margin-right: auto; color: #475569; }
.button {
  min-height: 40px;
  border: 1px solid #dfe2e6;
  border-radius: 9px;
  padding: 0 15px;
  cursor: pointer;
  font: inherit;
  font-weight: 700;
}
.button.primary { border-color: #efc54f; background: #efc54f; color: #2b2515; }
.button.ghost { background: #fff; color: #374151; }
.button:disabled { cursor: wait; opacity: 0.55; }
@media (max-width: 700px) {
  .bulk-reschedule-controls { grid-template-columns: 1fr; }
  .bulk-reschedule-dialog { padding: 14px; }
  .bulk-reschedule-dialog header { align-items: flex-start; }
  .bulk-reschedule-dialog footer { align-items: stretch; flex-direction: column; }
  .bulk-reschedule-dialog footer > span { margin-right: 0; }
}
</style>
