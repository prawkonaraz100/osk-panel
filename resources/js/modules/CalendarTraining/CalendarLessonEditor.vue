<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { localMinute, zonedInstant } from './warsawTime'

type Lesson = {
  id: string
  source_id: string
  course_enrollment_id: string | null
  name: string | null
  starts_at: string
  ends_at: string
  student_id: string | null
  instructor_id: string | null
  vehicle_id: string | null
  location_id: string | null
  custom_meeting_place: string | null
  version: number
  status: string
}
type Resource = { id: string; first_name?: string; last_name?: string; make?: string; model?: string; registration_number?: string; name?: string; archived_at: string | null }
type DropTarget = { date: string; time: string; startsAt?: string; instructorId?: string; vehicleId?: string }

const props = defineProps<{
  organizationTimezone: string
  lesson: Lesson
  students: Resource[]
  staff: Resource[]
  vehicles: Resource[]
  locations: Resource[]
  dropTarget?: DropTarget | null
}>()
const emit = defineEmits<{ close: []; saved: [] }>()
const busy = ref(false)
const loading = ref(true)
const error = ref('')
const notice = ref('')
const etag = ref<string | null>(null)
const startsAt = ref('')
const endsAt = ref('')
const instructorId = ref('')
const vehicleId = ref('')
const locationId = ref('')
const name = ref('')
const customPlace = ref('')
const original = ref<Record<string, unknown> | null>(null)
const canUndo = ref(false)
const editorDialog = ref<HTMLElement | null>(null)
const startsAtInput = ref<HTMLInputElement | null>(null)
type Conflict = { resource: string; source_kind: string; starts_at: string; ends_at: string }
type Preview = { state: 'incomplete' | 'loading' | 'available' | 'conflict' | 'unavailable'; conflicts: Conflict[]; blockers: Array<{ message: string }>; warnings: Array<{ message: string }>; error: string }
const preview = ref<Preview>({ state: 'incomplete', conflicts: [], blockers: [], warnings: [], error: '' })
let previewTimer: ReturnType<typeof setTimeout> | null = null
let previewSequence = 0

function localInput(value: string): string {
  return localMinute(value, props.organizationTimezone)
}
function iso(value: string): string | null {
  return zonedInstant(value, props.organizationTimezone)
}

function conflictCountLabel(count: number): string {
  if (count === 1) return 'wykryto 1 konflikt'
  const lastTwo = count % 100
  const last = count % 10
  if (last >= 2 && last <= 4 && (lastTwo < 12 || lastTwo > 14)) return `wykryto ${count} konflikty`
  return `wykryto ${count} konfliktów`
}
function message(caught: unknown): string {
  if (caught instanceof ApiError) {
    if (caught.status === 409 || caught.status === 412 || caught.status === 428) return 'Grafik lub wersja jazdy zmieniły się. Odśwież dane i sprawdź dostępność zasobów.'
    return Object.values(caught.fields).flat()[0] ?? caught.message
  }
  return 'Nie udało się zapisać zmiany.'
}
function assignLesson(data: Lesson): void {
  startsAt.value = localInput(data.starts_at)
  endsAt.value = localInput(data.ends_at)
  instructorId.value = data.instructor_id ?? ''
  vehicleId.value = data.vehicle_id ?? ''
  locationId.value = data.location_id ?? ''
  name.value = data.name ?? ''
  customPlace.value = data.custom_meeting_place ?? ''
}
function dropTargetInstant(): string | null {
  if (!props.dropTarget) return null
  if (props.dropTarget.startsAt) {
    const instant = Date.parse(props.dropTarget.startsAt)
    return Number.isFinite(instant) ? new Date(instant).toISOString() : null
  }
  return zonedInstant(`${props.dropTarget.date}T${props.dropTarget.time}`, props.organizationTimezone)
}

function applyDropTarget(data: Lesson): void {
  const targetInstant = dropTargetInstant()
  if (!targetInstant) return
  const start = new Date(targetInstant)
  const duration = new Date(data.ends_at).getTime() - new Date(data.starts_at).getTime()
  const targetEnd = new Date(start.getTime() + duration)
  // Render the exact availability instant as OSK civil time. Never use the
  // browser's local timezone for datetime-local fields.
  startsAt.value = localInput(targetInstant)
  endsAt.value = localInput(targetEnd.toISOString())
  if (props.dropTarget?.instructorId) instructorId.value = props.dropTarget.instructorId
  if (props.dropTarget?.vehicleId) vehicleId.value = props.dropTarget.vehicleId
}

// Keep the editor populated from the calendar projection while the authoritative
// versioned lesson read is in flight. The fieldset remains disabled until that
// read completes, so no stale projection can be submitted.
assignLesson(props.lesson)
applyDropTarget(props.lesson)

async function refresh(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const result = await api<Lesson>('/api/v1/calendar/driving-lessons/' + encodeURIComponent(props.lesson.source_id))
    etag.value = result.etag
    assignLesson(result.data)
    if (props.dropTarget) {
      if (!dropTargetInstant()) throw new Error('Wybrana godzina jest niejednoznaczna lub nie istnieje w strefie czasowej szkoły.')
      applyDropTarget(result.data)
    }
  } catch (caught) {
    error.value = message(caught)
  } finally {
    loading.value = false
    await nextTick()
    startsAtInput.value?.focus()
  }
}
function payload() {
  const start = iso(startsAt.value)
  const end = iso(endsAt.value)
  if (!start || !end || new Date(end) <= new Date(start)) throw new Error('Podaj poprawny przedział czasu.')
  return {
    starts_at: start,
    ends_at: end,
    instructor_id: instructorId.value,
    vehicle_id: vehicleId.value || null,
    location_id: locationId.value || null,
    display_name: name.value.trim() || null,
    custom_meeting_place: customPlace.value.trim() || null,
  }
}
function resourceLabel(resource: string): string {
  return ({ student: 'Kursant', instructor: 'Instruktor', vehicle: 'Pojazd', location: 'Lokalizacja', instructor_absence: 'Nieobecność instruktora' } as Record<string, string>)[resource] ?? 'Zasób'
}
function sourceLabel(source: string): string {
  return ({ training_session: 'inna jazda lub sesja', calendar_event: 'wydarzenie kalendarza', group_training_session: 'teoria grupowa', availability_slot_booking: 'rezerwacja terminu', instructor_absence: 'nieobecność instruktora' } as Record<string, string>)[source] ?? 'zajętość'
}
async function requestPreview(sequence: number): Promise<void> {
  try {
    const next = payload()
    const result = await api<{
      conflicts: Conflict[]
      document_checks: { blockers: Array<{ message: string }>; warnings: Array<{ message: string }> }
    }>('/api/v1/calendar/driving-lessons/' + encodeURIComponent(props.lesson.source_id) + '/reschedule-preflight', {
      method: 'POST',
      body: JSON.stringify({
        starts_at: next.starts_at,
        ends_at: next.ends_at,
        instructor_id: next.instructor_id,
        vehicle_id: next.vehicle_id,
        location_id: next.location_id,
      }),
    })
    if (sequence !== previewSequence) return
    preview.value = {
      state: result.data.conflicts.length || result.data.document_checks.blockers.length ? 'conflict' : 'available',
      conflicts: result.data.conflicts,
      blockers: result.data.document_checks.blockers,
      warnings: result.data.document_checks.warnings,
      error: '',
    }
  } catch (caught) {
    if (sequence !== previewSequence) return
    preview.value = { state: 'unavailable', conflicts: [], blockers: [], warnings: [], error: message(caught) }
  }
}
watch([startsAt, endsAt, instructorId, vehicleId, locationId, loading], () => {
  const sequence = ++previewSequence
  if (previewTimer !== null) clearTimeout(previewTimer)
  previewTimer = null
  if (loading.value || !startsAt.value || !endsAt.value || !instructorId.value) {
    preview.value = { state: 'incomplete', conflicts: [], blockers: [], warnings: [], error: '' }
    return
  }
  preview.value = { state: 'loading', conflicts: [], blockers: [], warnings: [], error: '' }
  previewTimer = setTimeout(() => { void requestPreview(sequence) }, 200)
})
onBeforeUnmount(() => {
  previewSequence += 1
  if (previewTimer !== null) clearTimeout(previewTimer)
})
async function save(): Promise<void> {
  if (busy.value || loading.value || !etag.value || props.lesson.status !== 'planned') return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const next = payload()
    original.value = {
      starts_at: props.lesson.starts_at,
      ends_at: props.lesson.ends_at,
      instructor_id: props.lesson.instructor_id,
      vehicle_id: props.lesson.vehicle_id,
      location_id: props.lesson.location_id,
      display_name: props.lesson.name,
      custom_meeting_place: props.lesson.custom_meeting_place,
    }
    const result = await api<Lesson>('/api/v1/training-sessions/' + encodeURIComponent(props.lesson.source_id), {
      method: 'PATCH',
      headers: { 'If-Match': etag.value },
      body: JSON.stringify(next),
    })
    etag.value = result.etag
    assignLesson({ ...props.lesson, ...result.data, name: name.value })
    canUndo.value = true
    notice.value = 'Zmiana grafiku zapisana. Konflikty zasobów zostały zweryfikowane po stronie serwera.'
    emit('saved')
  } catch (caught) {
    error.value = message(caught)
  } finally {
    busy.value = false
  }
}
async function undo(): Promise<void> {
  if (busy.value || !etag.value || !original.value) return
  busy.value = true
  error.value = ''
  try {
    const result = await api<Lesson>('/api/v1/training-sessions/' + encodeURIComponent(props.lesson.source_id), {
      method: 'PATCH',
      headers: { 'If-Match': etag.value },
      body: JSON.stringify(original.value),
    })
    etag.value = result.etag
    assignLesson({ ...props.lesson, ...result.data, name: String(original.value.display_name ?? '') })
    canUndo.value = false
    original.value = null
    notice.value = 'Ostatnia zmiana została cofnięta.'
    emit('saved')
  } catch (caught) {
    error.value = message(caught)
  } finally {
    busy.value = false
  }
}
async function copyLesson(): Promise<void> {
  if (busy.value || loading.value || !props.lesson.course_enrollment_id) return
  busy.value = true
  error.value = ''
  try {
    const next = payload()
    await api<Lesson>('/api/v1/calendar/driving-lessons', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({
        course_enrollment_id: props.lesson.course_enrollment_id,
        starts_at: next.starts_at,
        ends_at: next.ends_at,
        instructor_id: next.instructor_id,
        vehicle_id: next.vehicle_id,
        location_id: next.location_id,
        name: next.display_name,
        custom_meeting_place: next.custom_meeting_place,
      }),
    })
    notice.value = 'Utworzono kopię jazdy. Historia obecności, rozliczenia i statusy nie zostały skopiowane.'
    emit('saved')
  } catch (caught) {
    error.value = message(caught)
  } finally {
    busy.value = false
  }
}
onMounted(refresh)
</script>

<template>
  <div
    class="lesson-editor-backdrop"
    @click.self="!busy && emit('close')"
  >
    <section
      ref="editorDialog"
      class="lesson-editor"
      role="dialog"
      aria-modal="true"
      aria-labelledby="lesson-editor-title"
      tabindex="-1"
    >
      <header>
        <div>
          <span>Grafik jazd</span>
          <h2 id="lesson-editor-title">
            Edytuj / przesuń jazdę
          </h2>
        </div>
        <button
          type="button"
          :disabled="busy"
          aria-label="Zamknij"
          @click="emit('close')"
        >
          ×
        </button>
      </header>
      <p
        v-if="loading"
        role="status"
      >
        Wczytywanie aktualnej wersji jazdy…
      </p>
      <form @submit.prevent="save">
        <fieldset :disabled="loading">
          <label>
            Kursant
            <input
              :value="students.find(item => item.id === lesson.student_id) ? [students.find(item => item.id === lesson.student_id)?.first_name, students.find(item => item.id === lesson.student_id)?.last_name].filter(Boolean).join(' ') : 'Kursant przypisany do kursu'"
              disabled
            >
          </label>
          <label>
            Rozpoczęcie
            <input
              ref="startsAtInput"
              v-model="startsAt"
              type="datetime-local"
              required
            >
          </label>
          <label>
            Zakończenie
            <input
              v-model="endsAt"
              type="datetime-local"
              required
            >
          </label>
          <label for="lesson-editor-instructor">
            Instruktor
            <select
              id="lesson-editor-instructor"
              v-model="instructorId"
              aria-label="Instruktor"
              required
            >
              <option value="">
                Wybierz instruktora
              </option>
              <option
                v-for="item in staff.filter(value => !value.archived_at)"
                :key="item.id"
                :value="item.id"
              >
                {{ item.first_name }} {{ item.last_name }}
              </option>
            </select>
          </label>
          <label for="lesson-editor-vehicle">
            Pojazd
            <select
              id="lesson-editor-vehicle"
              v-model="vehicleId"
              aria-label="Pojazd"
            >
              <option value="">
                Bez pojazdu
              </option>
              <option
                v-for="item in vehicles.filter(value => !value.archived_at)"
                :key="item.id"
                :value="item.id"
              >
                {{ item.make }} {{ item.model }} · {{ item.registration_number }}
              </option>
            </select>
          </label>
          <label>
            Lokalizacja
            <select v-model="locationId">
              <option value="">
                Bez zapisanej lokalizacji
              </option>
              <option
                v-for="item in locations.filter(value => !value.archived_at)"
                :key="item.id"
                :value="item.id"
              >
                {{ item.name }}
              </option>
            </select>
          </label>
          <section
            class="reschedule-preflight"
            role="region"
            aria-label="Wynik kontroli konfliktów"
            aria-live="polite"
            aria-atomic="true"
            data-testid="reschedule-preflight"
          >
            <strong>Kontrola konfliktów przed zapisem</strong>
            <p
              v-if="preview.state === 'loading'"
            >
              Sprawdzanie kursanta, instruktora i zasobów…
            </p>
            <p v-else-if="preview.state === 'incomplete'">
              Uzupełnij poprawny termin i instruktora, aby sprawdzić dostępność.
            </p>
            <p
              v-else-if="preview.state === 'unavailable'"
              role="alert"
            >
              {{ preview.error }} Zapis nadal zostanie sprawdzony atomowo przez serwer.
            </p>
            <p
              v-else-if="preview.state === 'available'"
            >
              Brak wykrytych konfliktów dla wybranego terminu.
            </p>
            <template v-if="preview.conflicts.length">
              <p role="alert">
                Nie można zapisać tej zmiany — {{ conflictCountLabel(preview.conflicts.length) }}:
              </p>
              <ul>
                <li
                  v-for="(conflict, index) in preview.conflicts"
                  :key="conflict.resource + '-' + conflict.source_kind + '-' + index"
                >
                  {{ resourceLabel(conflict.resource) }} · {{ localInput(conflict.starts_at) }}–{{ localInput(conflict.ends_at) }} ({{ sourceLabel(conflict.source_kind) }})
                </li>
              </ul>
            </template>
            <div
              v-if="preview.blockers.length"
              role="alert"
            >
              <strong>Blokada dokumentów:</strong>
              <ul>
                <li
                  v-for="(blocker, index) in preview.blockers"
                  :key="index"
                >
                  {{ blocker.message }}
                </li>
              </ul>
            </div>
            <ul
              v-if="preview.warnings.length"
              class="reschedule-warnings"
            >
              <li
                v-for="(warning, index) in preview.warnings"
                :key="index"
              >
                {{ warning.message }}
              </li>
            </ul>
          </section>
          <label>
            Nazwa
            <input
              v-model="name"
              maxlength="255"
            >
          </label>
          <label>
            Miejsce niestandardowe
            <input
              v-model="customPlace"
              maxlength="255"
            >
          </label>
          <p class="hint">
            Zapis korzysta z istniejącej wersjonowanej operacji PATCH. Serwer ponownie sprawdza konflikty kursanta, instruktora, pojazdu i lokalizacji; konflikt lub nieaktualna wersja odrzuca całą zmianę.
          </p>
          <p
            v-if="error"
            class="error"
            role="alert"
          >
            {{ error }}
          </p>
          <p
            v-if="notice"
            class="notice"
            role="status"
          >
            {{ notice }}
          </p>
          <footer>
            <button
              type="button"
              :disabled="busy"
              @click="emit('close')"
            >
              Zamknij
            </button>
            <button
              type="button"
              :disabled="busy || loading || !canUndo"
              @click="undo"
            >
              Cofnij ostatnią zmianę
            </button>
            <button
              type="button"
              :disabled="busy || loading || !lesson.course_enrollment_id"
              @click="copyLesson"
            >
              Kopiuj jazdę
            </button>
            <button
              type="submit"
              :disabled="busy || loading || lesson.status !== 'planned' || preview.state === 'loading' || preview.conflicts.length > 0 || preview.blockers.length > 0"
            >
              {{ busy ? 'Zapisywanie…' : 'Zapisz zmianę' }}
            </button>
          </footer>
        </fieldset>
      </form>
    </section>
  </div>
</template>

<style scoped>
.lesson-editor-backdrop{position:fixed;inset:0;z-index:60;display:flex;justify-content:flex-end;background:#11182766}
.lesson-editor{box-sizing:border-box;width:min(100%,560px);max-width:100%;min-width:0;height:100%;overflow:auto;padding:clamp(16px,4vw,24px);background:#fff;color:#1f2937;box-shadow:-8px 0 24px #11182720}
header,footer{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
h2{margin:4px 0 18px;font-size:23px}header span,.hint{color:#6b7280;font-size:13px}
form{display:grid;gap:12px}fieldset{display:grid;gap:12px;min-width:0;margin:0;padding:0;border:0}label{display:grid;gap:5px;font-weight:600;font-size:13px}
input,select{box-sizing:border-box;width:100%;min-width:0;min-height:40px;padding:8px;border:1px solid #d1d5db;border-radius:6px;background:#fff;color:#111827}
button{padding:9px 12px;border:1px solid #d1d5db;border-radius:7px;background:#fff;color:#374151;font-weight:600;cursor:pointer}
button[type=submit]{background:#efc54f;border-color:#efc54f;color:#292211}
button:disabled{opacity:.5;cursor:not-allowed}.error{color:#991b1b}.notice{color:#166534}
.hint{line-height:1.5}
</style>
