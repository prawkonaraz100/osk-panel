<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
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
type ReschedulePreview = {
  state: 'available' | 'conflict' | 'error'
  available: boolean
  conflicts: Array<{ resource: string; source_kind: string; starts_at: string; ends_at: string }>
  document_checks: { blocked: boolean; blockers: Array<{ message: string }>; warnings: Array<{ message: string }> }
  message?: string
}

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
const targetStartsAt = ref<Record<string, string>>({})
const targetInstructors = ref<Record<string, string>>({})
const targetVehicles = ref<Record<string, string>>({})
const targetLocations = ref<Record<string, string>>({})
const previews = ref<Record<string, ReschedulePreview>>({})
const previewBusy = ref(false)
const previewSignature = ref('')
let previewSequence = 0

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
const selectionFingerprint = computed(() => JSON.stringify(selectedLessons.value.map((lesson) => ({
  id: lesson.source_id,
  version: lesson.version,
  target: targetStartsAt.value[lesson.source_id] ?? localMinute(lesson.starts_at, props.organizationTimezone),
  duration: new Date(lesson.ends_at).getTime() - new Date(lesson.starts_at).getTime(),
  instructor: targetResource(targetInstructors.value[lesson.source_id], replacementInstructor.value, lesson.instructor_id),
  vehicle: targetResource(targetVehicles.value[lesson.source_id], replacementVehicle.value, lesson.vehicle_id),
  location: targetResource(targetLocations.value[lesson.source_id], replacementLocation.value, lesson.location_id),
}))))

watch(selectionFingerprint, () => {
  previewSignature.value = ''
  previews.value = {}
})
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

function targetFor(lesson: Lesson): string {
  return targetStartsAt.value[lesson.source_id] ?? localMinute(lesson.starts_at, props.organizationTimezone)
}

function targetResource(override: string | undefined, shared: string, current: string | null): string | null {
  if (override === '__keep__') return current
  return override || shared || current
}

function updateTargetResource(kind: 'instructor' | 'vehicle' | 'location', id: string, value: string): void {
  const state = kind === 'instructor' ? targetInstructors : kind === 'vehicle' ? targetVehicles : targetLocations
  state.value = { ...state.value, [id]: value }
  error.value = ''
  notice.value = ''
}

function toggleSelection(id: string, checked: boolean): void {
  if (checked && !selectedIds.value.includes(id) && selectedIds.value.length < 20) {
    const lesson = lessons.value.find((item) => item.source_id === id)
    if (lesson) targetStartsAt.value = { ...targetStartsAt.value, [id]: localMinute(lesson.starts_at, props.organizationTimezone) }
    selectedIds.value = [...selectedIds.value, id]
  } else if (!checked) {
    selectedIds.value = selectedIds.value.filter((value) => value !== id)
    const next = { ...targetStartsAt.value }
    delete next[id]
    targetStartsAt.value = next
    const instructors = { ...targetInstructors.value }; delete instructors[id]; targetInstructors.value = instructors
    const vehicles = { ...targetVehicles.value }; delete vehicles[id]; targetVehicles.value = vehicles
    const locations = { ...targetLocations.value }; delete locations[id]; targetLocations.value = locations
  }
}

function updateTarget(id: string, value: string): void {
  targetStartsAt.value = { ...targetStartsAt.value, [id]: value }
  error.value = ''
  notice.value = ''
}

function applyShiftToSelected(): void {
  if (shiftDays.value < 1 || shiftDays.value > 14 || !Number.isInteger(shiftDays.value)) return
  const next = { ...targetStartsAt.value }
  for (const lesson of selectedLessons.value) next[lesson.source_id] = shiftedLocalMinute(lesson.starts_at, shiftDays.value)
  targetStartsAt.value = next
  error.value = ''
  notice.value = 'Wypełniono indywidualne terminy. Możesz jeszcze skorygować każdy wiersz.'
}

function buildUpdates(): Array<{
  training_session_id: string
  version: number
  starts_at: string
  ends_at: string
  instructor_id: string
  vehicle_id: string | null
  location_id: string | null
}> {
  return selectedLessons.value.map((lesson) => {
    const startsAt = zonedInstant(targetFor(lesson), props.organizationTimezone)
    if (!startsAt) throw new Error('Wybrana godzina nie istnieje lub występuje dwukrotnie w strefie czasowej szkoły. Wybierz jednoznaczny czas lokalny.')
    const durationMs = new Date(lesson.ends_at).getTime() - new Date(lesson.starts_at).getTime()
    if (!Number.isFinite(durationMs) || durationMs <= 0) throw new Error('Nie można ustalić poprawnego czasu trwania jednej z zaznaczonych jazd.')
    const instructorId = targetResource(targetInstructors.value[lesson.source_id], replacementInstructor.value, lesson.instructor_id)
    if (!instructorId) throw new Error('Każda zaznaczona jazda musi mieć przypisanego instruktora.')
    return {
      training_session_id: lesson.source_id,
      version: lesson.version,
      starts_at: startsAt,
      ends_at: new Date(new Date(startsAt).getTime() + durationMs).toISOString(),
      instructor_id: instructorId,
      vehicle_id: targetResource(targetVehicles.value[lesson.source_id], replacementVehicle.value, lesson.vehicle_id),
      location_id: targetResource(targetLocations.value[lesson.source_id], replacementLocation.value, lesson.location_id),
    }
  })
}

async function preview(): Promise<void> {
  if (previewBusy.value || busy.value || selectedLessons.value.length < 2 || selectedLessons.value.length > 20) return
  error.value = ''
  notice.value = ''
  previews.value = {}
  previewSignature.value = ''
  let updates: ReturnType<typeof buildUpdates>
  try { updates = buildUpdates() } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie można przygotować terminów.'
    return
  }
  const signature = selectionFingerprint.value
  const sequence = ++previewSequence
  previewBusy.value = true
  const results = await Promise.all(updates.map(async (update) => {
    try {
      const result = await api<{
        available: boolean
        conflicts: ReschedulePreview['conflicts']
        document_checks: ReschedulePreview['document_checks']
      }>('/api/v1/calendar/driving-lessons/' + update.training_session_id + '/reschedule-preflight', {
        method: 'POST',
        body: JSON.stringify({
          starts_at: update.starts_at,
          ends_at: update.ends_at,
          instructor_id: update.instructor_id,
          vehicle_id: update.vehicle_id,
          location_id: update.location_id,
        }),
      })
      return {
        id: update.training_session_id,
        preview: {
          state: result.data.available ? 'available' as const : 'conflict' as const,
          available: result.data.available,
          conflicts: result.data.conflicts ?? [],
          document_checks: result.data.document_checks ?? { blocked: false, blockers: [], warnings: [] },
        },
      }
    } catch (caught) {
      return {
        id: update.training_session_id,
        preview: {
          state: 'error' as const,
          available: false,
          conflicts: [],
          document_checks: { blocked: false, blockers: [], warnings: [] },
          message: caught instanceof ApiError ? caught.message : 'Nie udało się sprawdzić dostępności tej jazdy.',
        },
      }
    }
  }))
  if (sequence !== previewSequence || signature !== selectionFingerprint.value) {
    previewBusy.value = false
    return
  }
  previews.value = Object.fromEntries(results.map((item) => [item.id, item.preview]))
  if (results.every((item) => item.preview.available)) {
    previewSignature.value = signature
    notice.value = 'Wszystkie ' + results.length + ' jazdy przeszły podgląd konfliktów. Zapis nadal ponownie sprawdzi cały pakiet.'
  } else {
    error.value = 'Co najmniej jedna jazda ma konflikt lub nie udało się sprawdzić dostępności. Cały zapis pozostaje zablokowany.'
  }
  previewBusy.value = false
}

function previewMessage(lesson: Lesson): string {
  const item = previews.value[lesson.source_id]
  if (!item) return ''
  if (item.state === 'error') return item.message ?? 'Błąd podglądu.'
  if (item.state === 'available') {
    return item.document_checks.warnings.length
      ? 'Termin dostępny · ostrzeżenia: ' + item.document_checks.warnings.map((warning) => warning.message).join('; ')
      : 'Termin dostępny'
  }
  const conflicts = item.conflicts.map((conflict) => conflict.resource).filter(Boolean)
  const blockers = item.document_checks.blockers.map((blocker) => blocker.message)
  return ['Konflikt: ' + conflicts.join(', '), ...blockers].filter(Boolean).join(' · ') || 'Termin niedostępny.'
}

async function save(): Promise<void> {
  if (busy.value || previewBusy.value || selectedLessons.value.length < 2 || selectedLessons.value.length > 20) return
  if (previewSignature.value !== selectionFingerprint.value || selectedLessons.value.some((lesson) => previews.value[lesson.source_id]?.available !== true)) {
    error.value = 'Najpierw sprawdź wszystkie zaznaczone terminy. Zmiana dowolnego pola unieważnia poprzedni podgląd.'
    return
  }
  let updates: ReturnType<typeof buildUpdates>
  try { updates = buildUpdates() } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie można przygotować terminów.'
    return
  }
  const confirmation = 'Zapisać indywidualne terminy dla ' + updates.length + ' jazd? Każdy termin został sprawdzony; serwer ponownie zweryfikuje całą paczkę. Przy konflikcie żadna jazda nie zostanie zmieniona.'
  if (!window.confirm(confirmation)) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const result = await api<{ count: number; updated: { id: string; starts_at: string; ends_at: string; version: number; course_enrollment_id: string }[] }>('/api/v1/calendar/driving-lessons/bulk-reschedule', {
      method: 'POST',
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({ updates }),
    })
    notice.value = 'Przesunięto ' + result.data.count + ' jazdy. Wszystkie zmiany zapisano atomowo.'
    emit('saved', result.data.count)
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [409, 412, 428].includes(caught.status)) {
      error.value = 'Grafik lub wersja jednej z jazd zmieniły się. Żadna jazda nie została przesunięta; odśwież kalendarz i sprawdź ponownie.'
      previewSignature.value = ''
      previews.value = {}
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
            Każda jazda może otrzymać własny termin, instruktora, pojazd i lokalizację.
            Podgląd sprawdza każdą kombinację. Strefa szkoły: {{ organizationTimezone }}.
          </p>
        </div>
        <button
          class="button ghost"
          type="button"
          :disabled="busy || previewBusy"
          @click="emit('close')"
        >
          Zamknij
        </button>
      </header>

      <div class="bulk-reschedule-shift">
        <label>
          Przesuń o liczbę dni
          <input
            ref="shiftDaysInput"
            v-model.number="shiftDays"
            type="number"
            min="1"
            max="14"
            step="1"
            :disabled="busy || previewBusy"
          >
        </label>
        <button
          class="button ghost"
          type="button"
          data-testid="bulk-reschedule-apply-shift"
          :disabled="busy || previewBusy || selectedLessons.length < 2 || shiftDays < 1 || shiftDays > 14 || !Number.isInteger(shiftDays)"
          @click="applyShiftToSelected"
        >
          Zastosuj do zaznaczonych
        </button>
      </div>
      <div class="bulk-reschedule-controls">
        <label>
          Zastępczy instruktor (opcjonalnie)
          <select
            v-model="replacementInstructor"
            :disabled="busy || previewBusy"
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
            :disabled="busy || previewBusy"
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
            :disabled="busy || previewBusy"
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
        Zaznacz od 2 do 20 zaplanowanych jazd. Każda może otrzymać inny termin;
        czas trwania pozostaje niezmieniony. Możesz ustawić wspólne zasoby lub nadpisać je osobno w każdym wierszu.
        Podgląd nie rezerwuje terminu, a zapis serwera ponownie sprawdza całą paczkę.
      </p>
      <label class="bulk-reschedule-search">
        Szukaj jazdy
        <input
          v-model="search"
          type="search"
          aria-label="Szukaj jazdy po nazwie, dacie, kursancie lub zasobie"
          placeholder="Nazwa, data, kursant, instruktor, pojazd lub lokalizacja"
          :disabled="busy || previewBusy"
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
        <article
          v-for="lesson in filteredLessons"
          :key="lesson.source_id"
          class="bulk-reschedule-row"
          :data-lesson-id="lesson.source_id"
        >
          <label class="bulk-reschedule-select">
            <input
              type="checkbox"
              :value="lesson.source_id"
              :checked="selectedIds.includes(lesson.source_id)"
              :disabled="busy || previewBusy || (selectedIds.length >= 20 && !selectedIds.includes(lesson.source_id))"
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
          <label class="bulk-reschedule-target">
            Nowy termin (czas szkoły)
            <input
              :data-testid="'bulk-reschedule-target-' + lesson.source_id"
              type="datetime-local"
              :value="targetFor(lesson)"
              :disabled="busy || previewBusy || !selectedIds.includes(lesson.source_id)"
              @input="updateTarget(lesson.source_id, ($event.target as HTMLInputElement).value)"
            >
          </label>
          <div
            v-if="selectedIds.includes(lesson.source_id)"
            class="bulk-reschedule-row-resources"
          >
            <label>
              Instruktor dla tej jazdy
              <select
                :data-testid="'bulk-reschedule-instructor-' + lesson.source_id"
                :value="targetInstructors[lesson.source_id] ?? ''"
                :disabled="busy || previewBusy"
                @change="updateTargetResource('instructor', lesson.source_id, ($event.target as HTMLSelectElement).value)"
              >
                <option value="">Użyj wspólnego wyboru / bez zmian</option>
                <option value="__keep__">Zachowaj bieżącego instruktora</option>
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
              Pojazd dla tej jazdy
              <select
                :data-testid="'bulk-reschedule-vehicle-' + lesson.source_id"
                :value="targetVehicles[lesson.source_id] ?? ''"
                :disabled="busy || previewBusy"
                @change="updateTargetResource('vehicle', lesson.source_id, ($event.target as HTMLSelectElement).value)"
              >
                <option value="">Użyj wspólnego wyboru / bez zmian</option>
                <option value="__keep__">Zachowaj bieżący pojazd</option>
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
              Lokalizacja dla tej jazdy
              <select
                :data-testid="'bulk-reschedule-location-' + lesson.source_id"
                :value="targetLocations[lesson.source_id] ?? ''"
                :disabled="busy || previewBusy"
                @change="updateTargetResource('location', lesson.source_id, ($event.target as HTMLSelectElement).value)"
              >
                <option value="">Użyj wspólnego wyboru / bez zmian</option>
                <option value="__keep__">Zachowaj bieżącą lokalizację</option>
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
          <p
            v-if="previews[lesson.source_id]"
            class="bulk-reschedule-preview"
            :class="'is-' + previews[lesson.source_id].state"
            :data-testid="'bulk-reschedule-preview-' + lesson.source_id"
            role="status"
          >
            {{ previewMessage(lesson) }}
          </p>
        </article>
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
          :disabled="busy || previewBusy"
          @click="emit('close')"
        >
          Anuluj
        </button>
        <button
          class="button ghost"
          type="button"
          data-testid="bulk-reschedule-preview-button"
          :disabled="busy || previewBusy || selectedLessons.length < 2 || selectedLessons.length > 20"
          @click="preview"
        >
          {{ previewBusy ? 'Sprawdzanie…' : 'Sprawdź konflikty i dostępność' }}
        </button>
        <button
          class="button primary"
          type="button"
          data-testid="bulk-reschedule-save"
          :disabled="busy || previewBusy || selectedLessons.length < 2 || selectedLessons.length > 20 || previewSignature !== selectionFingerprint || selectedLessons.some(lesson => previews[lesson.source_id]?.available !== true)"
          @click="save"
        >
          {{ busy ? 'Zapisywanie…' : 'Zapisz indywidualne terminy' }}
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
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(210px, 280px);
  align-items: center;
  gap: 10px;
  padding: 8px;
  border-bottom: 1px solid #f1f5f9;
}
.bulk-reschedule-select { display: flex; align-items: flex-start; gap: 10px; min-width: 0; }
.bulk-reschedule-select span { display: grid; gap: 3px; }
.bulk-reschedule-row small { color: #64748b; }
.bulk-reschedule-target { display: grid; gap: 4px; font-size: .9rem; font-weight: 650; }
.bulk-reschedule-target input { min-width: 0; min-height: 40px; padding: 7px; border: 1px solid #cbd5e1; border-radius: 8px; font: inherit; }
.bulk-reschedule-row-resources { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.bulk-reschedule-row-resources label { display: grid; gap: 4px; min-width: 0; font-size: .82rem; font-weight: 650; }
.bulk-reschedule-row-resources select { min-width: 0; min-height: 38px; padding: 6px; border: 1px solid #cbd5e1; border-radius: 8px; font: inherit; }
.bulk-reschedule-preview { grid-column: 1 / -1; margin: 0; font-size: .88rem; }
.bulk-reschedule-preview.is-available { color: #166534; }
.bulk-reschedule-preview.is-conflict, .bulk-reschedule-preview.is-error { color: #b91c1c; }
.bulk-reschedule-shift { display: flex; align-items: end; gap: 10px; margin: 12px 0; }
.bulk-reschedule-shift label { display: grid; gap: 6px; font-weight: 650; }
.bulk-reschedule-shift input { min-height: 40px; width: 120px; padding: 7px; border: 1px solid #cbd5e1; border-radius: 8px; font: inherit; }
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
  .bulk-reschedule-row-resources { grid-template-columns: 1fr; }
  .bulk-reschedule-dialog { padding: 14px; }
  .bulk-reschedule-dialog header { align-items: flex-start; }
  .bulk-reschedule-dialog footer { align-items: stretch; flex-direction: column; }
  .bulk-reschedule-dialog footer > span { margin-right: 0; }
}
</style>
