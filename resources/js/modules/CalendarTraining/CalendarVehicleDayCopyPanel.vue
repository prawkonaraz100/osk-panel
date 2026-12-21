<script setup lang="ts">
import { computed, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { localMinute, zonedInstant } from './warsawTime'

type Instructor = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Vehicle = { id: string; registration_number: string; make: string; model: string; archived_at: string | null }
type Student = { id: string; first_name: string; last_name: string }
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
type Plan = {
  source: Lesson
  starts_at: string
  ends_at: string
  instructor_id: string
  vehicle_id: string
  available: boolean
  conflicts: Array<{ resource: string; source_kind: string; starts_at: string; ends_at: string }>
  blocked: boolean
  warnings: Array<{ resource: string; message: string }>
}
const props = defineProps<{ organizationTimezone: string; instructors: Instructor[]; vehicles: Vehicle[]; students: Student[] }>()
const emit = defineEmits<{ close: []; saved: [count: number] }>()
const today = localMinute(new Date().toISOString(), props.organizationTimezone).slice(0, 10)
const sourceDate = ref(today)
const targetDate = ref(today)
const sourceVehicleId = ref('')
const targetVehicleId = ref('')
const lessons = ref<Lesson[]>([])
const plans = ref<Plan[]>([])
const loading = ref(false)
const checking = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const prepared = ref(false)
const copiedCount = ref(0)
const activeVehicles = computed(() => props.vehicles.filter(item => !item.archived_at))
const conflictCount = computed(() => plans.value.filter(item => !item.available || item.blocked).length)

function message(caught: unknown): string {
  if (caught instanceof ApiError) {
    return Object.values(caught.fields).flat()[0] ?? caught.message
  }
  return caught instanceof Error ? caught.message : 'Nie udało się wykonać operacji.'
}
function instructorLabel(id: string): string {
  const item = props.instructors.find(candidate => candidate.id === id)
  return item ? item.first_name + ' ' + item.last_name : 'Nieznany instruktor'
}
function vehicleLabel(id: string): string {
  const item = activeVehicles.value.find(candidate => candidate.id === id)
  return item ? item.make + ' ' + item.model + ' · ' + item.registration_number : 'Nieznany pojazd'
}
function studentLabel(id: string | null): string {
  if (!id) return 'Nieprzypisany kursant'
  const item = props.students.find(candidate => candidate.id === id)
  return item ? item.first_name + ' ' + item.last_name : 'Kursant spoza załadowanej listy'
}
function conflictLabels(plan: Plan): string[] {
  const labels: Record<string, string> = { student: 'Kursant', instructor: 'Instruktor', vehicle: 'Pojazd', location: 'Miejsce' }
  return [...new Set(plan.conflicts.map(item => labels[item.resource] ?? item.resource))]
}
function clearPreview(): void {
  plans.value = []
  prepared.value = false
  notice.value = ''
  error.value = ''
}
async function loadDay(): Promise<void> {
  if (!sourceDate.value || !sourceVehicleId.value) {
    error.value = 'Wybierz dzień i pojazd, którego grafik chcesz skopiować.'
    return
  }
  loading.value = true
  clearPreview()
  lessons.value = []
  try {
    const [year, month, day] = sourceDate.value.split('-').map(Number)
    const nextDay = new Date(Date.UTC(year, month - 1, day + 1)).toISOString().slice(0, 10)
    const from = zonedInstant(sourceDate.value + 'T00:00', props.organizationTimezone)
    const to = zonedInstant(nextDay + 'T00:00', props.organizationTimezone)
    if (!from || !to) throw new Error('Nie można wyznaczyć granic dnia w strefie czasowej OSK.')
    const params = new URLSearchParams({
      from,
      to,
      vehicle_id: sourceVehicleId.value,
      'event_type[]': 'driving_lesson',
    })
    const result = await api<Lesson[]>('/api/v1/calendar/events?' + params.toString())
    lessons.value = result.data.filter(item =>
      item.source_kind === 'training_session'
      && item.event_type === 'driving_lesson'
      && item.status === 'planned'
      && localMinute(item.starts_at, props.organizationTimezone).slice(0, 10) === sourceDate.value
      && item.vehicle_id === sourceVehicleId.value
      && Boolean(item.course_enrollment_id),
    )
    if (!lessons.value.length) notice.value = 'W tym dniu pojazd nie ma zaplanowanych jazd praktycznych do skopiowania.'
  } catch (caught) {
    error.value = message(caught)
  } finally {
    loading.value = false
  }
}
function targetInterval(lesson: Lesson): { starts_at: string; ends_at: string } {
  const sourceStart = new Date(lesson.starts_at)
  const sourceEnd = new Date(lesson.ends_at)
  const sourceLocalStart = localMinute(lesson.starts_at, props.organizationTimezone)
  const start = zonedInstant(targetDate.value + 'T' + sourceLocalStart.slice(11, 16), props.organizationTimezone)
  if (!start) throw new Error('Docelowa godzina nie istnieje lub jest niejednoznaczna w strefie czasowej OSK.')
  const duration = sourceEnd.getTime() - sourceStart.getTime()
  if (duration <= 0) throw new Error('Jazda źródłowa ma nieprawidłowy czas trwania.')
  return { starts_at: start, ends_at: new Date(new Date(start).getTime() + duration).toISOString() }
}
async function preview(): Promise<void> {
  if (checking.value || !lessons.value.length || !targetDate.value || !targetVehicleId.value) return
  checking.value = true
  clearPreview()
  try {
    const checked: Plan[] = []
    for (const lesson of lessons.value) {
      const instructorId = lesson.instructor_id
      if (!instructorId) throw new Error('Nie można skopiować jazdy bez przypisanego instruktora. Uzupełnij prowadzącego i ponów kontrolę.')
      const interval = targetInterval(lesson)
      const response = await api<{
        available: boolean
        conflicts: Plan['conflicts']
        blocked: boolean
        document_checks?: { warnings?: Array<{ resource: string; message: string }> }
      }>('/api/v1/calendar/driving-lessons/preflight', {
        method: 'POST',
        body: JSON.stringify({
          course_enrollment_id: lesson.course_enrollment_id,
          ...interval,
          instructor_id: instructorId,
          vehicle_id: targetVehicleId.value,
          location_id: lesson.location_id,
        }),
      })
      checked.push({
        source: lesson,
        ...interval,
        instructor_id: instructorId,
        vehicle_id: targetVehicleId.value,
        available: response.data.available,
        conflicts: response.data.conflicts,
        blocked: response.data.blocked,
        warnings: response.data.document_checks?.warnings ?? [],
      })
    }
    plans.value = checked
    prepared.value = true
    notice.value = checked.length
      ? (conflictCount.value ? 'Wykryto konflikty lub blokady. Żadna jazda nie została skopiowana.' : 'Wszystkie jazdy przeszły kontrolę. Potwierdź kopiowanie, aby utworzyć nowe jazdy.')
      : 'Brak jazd do skopiowania.'
  } catch (caught) {
    error.value = message(caught)
  } finally {
    checking.value = false
  }
}
async function copyDay(): Promise<void> {
  if (!prepared.value || conflictCount.value || saving.value || plans.value.length === 0) return
  saving.value = true
  error.value = ''
  copiedCount.value = 0
  try {
    const result = await api<{ count: number }>('/api/v1/calendar/driving-lessons/bulk-copy', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({
        lessons: plans.value.map(plan => ({
          course_enrollment_id: plan.source.course_enrollment_id,
          display_name: plan.source.name,
          starts_at: plan.starts_at,
          ends_at: plan.ends_at,
          instructor_id: plan.source.instructor_id,
          vehicle_id: plan.vehicle_id,
          location_id: plan.source.location_id,
          custom_meeting_place: plan.source.custom_meeting_place,
        })),
      }),
    })
    copiedCount.value = result.data.count
    notice.value = 'Skopiowano ' + copiedCount.value + ' jazd. Wszystkie zostały utworzone atomowo; oryginalny grafik i historia odbytych zajęć pozostały bez zmian.'
    emit('saved', copiedCount.value)
    prepared.value = false
  } catch (caught) {
    error.value = message(caught) + ' Nie utworzono żadnej jazdy z tej operacji. Odśwież grafik i wykonaj kontrolę ponownie.'
    prepared.value = false
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section
    class="calendar-card vehicle-day-copy-panel"
    aria-labelledby="vehicle-day-copy-title"
    role="dialog"
    aria-modal="true"
    tabindex="-1"
    data-testid="calendar-vehicle-day-copy"
  >
    <header>
      <div>
        <h2 id="vehicle-day-copy-title">
          Kopiowanie dnia pojazdu
        </h2>
        <p>
          Utwórz nowe, zaplanowane jazdy na inny dzień. Nie kopiujemy obecności, rozliczeń ani historii.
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
    <div class="vehicle-day-copy-fields">
      <label>Dzień źródłowy
        <input
          v-model="sourceDate"
          type="date"
          :disabled="loading || checking || saving"
          @change="clearPreview"
        >
      </label>
      <label>Pojazd źródłowy
        <select
          v-model="sourceVehicleId"
          :disabled="loading || checking || saving"
          @change="clearPreview"
        >
          <option value="">Wybierz pojazd</option>
          <option
            v-for="item in activeVehicles"
            :key="item.id"
            :value="item.id"
          >
            {{ item.make }} {{ item.model }} · {{ item.registration_number }}
          </option>
        </select>
      </label>
      <button
        class="button ghost"
        type="button"
        :disabled="loading || checking || saving || !sourceDate || !sourceVehicleId"
        @click="loadDay"
      >
        {{ loading ? 'Pobieranie…' : 'Pobierz jazdy dnia' }}
      </button>
      <label>Dzień docelowy
        <input
          v-model="targetDate"
          type="date"
          :disabled="checking || saving"
          @change="clearPreview"
        >
      </label>
      <label>Pojazd docelowy
        <select
          v-model="targetVehicleId"
          :disabled="checking || saving"
          @change="clearPreview"
        >
          <option value="">Wybierz pojazd</option>
          <option
            v-for="item in activeVehicles"
            :key="item.id"
            :value="item.id"
          >
            {{ item.make }} {{ item.model }} · {{ item.registration_number }}
          </option>
        </select>
      </label>
      <button
        class="button primary"
        type="button"
        :disabled="checking || saving || !lessons.length || !targetDate || !targetVehicleId"
        @click="preview"
      >
        {{ checking ? 'Sprawdzanie konfliktów…' : 'Sprawdź cały plan' }}
      </button>
    </div>
    <p
      v-if="lessons.length"
      class="vehicle-day-copy-count"
    >
      Znaleziono {{ lessons.length }} zaplanowanych jazd do skopiowania.
    </p>
    <p
      v-if="notice"
      role="status"
      class="vehicle-day-copy-notice"
    >
      {{ notice }}
    </p>
    <p
      v-if="error"
      role="alert"
      class="vehicle-day-copy-error"
    >
      {{ error }}
    </p>
    <div
      v-if="prepared"
      class="vehicle-day-copy-preview"
      aria-live="polite"
    >
      <h3>Wynik kontroli przed zapisem</h3>
      <ul>
        <li
          v-for="(plan, index) in plans"
          :key="plan.source.source_id"
        >
          <strong>{{ index + 1 }}. {{ plan.source.name || 'Jazda praktyczna' }}</strong>
          <span>
            Kursant: {{ studentLabel(plan.source.student_id) }} · {{ localMinute(plan.starts_at, organizationTimezone).replace('T', ' ') }} · Instruktor: {{ instructorLabel(plan.instructor_id) }} · Pojazd: {{ vehicleLabel(plan.vehicle_id) }}
          </span>
          <span
            v-if="plan.conflicts.length || plan.blocked"
            class="conflict"
          >
            Konflikt: {{ conflictLabels(plan).join(', ') || 'brak' }}{{ plan.blocked ? ' · blokada wymaganych dokumentów' : '' }}
          </span>
          <span v-else>
            Bez konfliktu w chwili kontroli
          </span>
          <span v-if="plan.warnings.length">
            Ostrzeżenia: {{ plan.warnings.map(item => item.message).join('; ') }}
          </span>
        </li>
      </ul>
      <button
        class="button primary"
        type="button"
        :disabled="saving || conflictCount > 0 || !plans.length"
        @click="copyDay"
      >
        {{ saving ? 'Kopiowanie…' : 'Potwierdź kopiowanie ' + plans.length + ' jazd' }}
      </button>
      <p
        v-if="conflictCount"
        class="conflict"
      >
        Zapis zablokowany: popraw konflikty i wykonaj kontrolę ponownie.
      </p>
    </div>
  </section>
</template>

<style scoped>
.vehicle-day-copy-panel{margin:0 0 18px;padding:18px;border:1px solid #e5e7eb;border-radius:14px;background:#fff}
.vehicle-day-copy-panel header{display:flex;justify-content:space-between;gap:14px;align-items:flex-start}
.vehicle-day-copy-panel h2{margin:0;font-size:18px}
.vehicle-day-copy-panel p{color:#596273;font-size:13px}
.vehicle-day-copy-fields{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;align-items:end}
.vehicle-day-copy-fields label{display:grid;gap:5px;font-size:12px;font-weight:700;color:#374151}
.vehicle-day-copy-fields input,.vehicle-day-copy-fields select{min-width:0;min-height:40px;padding:7px 9px;border:1px solid #d1d5db;border-radius:8px;background:#fff;font:inherit}
.vehicle-day-copy-preview{margin-top:16px;padding:14px;border:1px solid #e5e7eb;border-radius:10px}
.vehicle-day-copy-preview ul{display:grid;gap:10px;padding-left:22px}
.vehicle-day-copy-preview li{display:grid;gap:3px;font-size:13px}
.vehicle-day-copy-preview span{color:#596273}
.vehicle-day-copy-preview .conflict,.vehicle-day-copy-error{color:#991b1b}
.vehicle-day-copy-notice{color:#365314}
.vehicle-day-copy-count{font-weight:700}
@media(max-width:760px){.vehicle-day-copy-fields{grid-template-columns:1fr}.vehicle-day-copy-panel header{align-items:flex-start}}
</style>
