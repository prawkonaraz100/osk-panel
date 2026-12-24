<script setup lang="ts">
import { computed, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type Option = {
  id: string
  first_name?: string
  last_name?: string
  make?: string
  model?: string
  registration_number?: string
  name?: string
}
type Candidate = {
  starts_at: string
  ends_at: string
  timezone: string
  instructor_id: string
  vehicle_id: string | null
  location_id: string | null
  duration_minutes: number
  published_window: boolean
  kind: 'suggested_free_window'
}
type BlockedWindow = Omit<Candidate, 'kind'> & { kind: 'blocked_window'; reasons: string[] }
type Result = {
  timezone: string
  range: { from: string; to: string }
  duration_minutes: number
  candidates: Candidate[]
  blocked_windows: BlockedWindow[]
  blocked_truncated: boolean
  truncated: boolean
  limit: number
  read_only: true
}

const props = defineProps<{
  timezone: string
  instructors: Option[]
  vehicles: Option[]
  locations: Option[]
  students: Option[]
}>()
const emit = defineEmits<{ close: []; select: [selection: { candidate: Candidate; studentId: string }] }>()

function todayInTimezone(timezone: string): string {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(new Date())
  const value = (type: string) => parts.find(part => part.type === type)?.value ?? ''

  return value('year') + '-' + value('month') + '-' + value('day')
}

const today = todayInTimezone(props.timezone)
const from = ref(today)
const to = ref(today)
const duration = ref('60')
const instructorId = ref('')
const vehicleId = ref('')
const locationId = ref('')
const studentId = ref('')
const loading = ref(false)
const error = ref('')
const result = ref<Result | null>(null)

const instructorLabel = (id: string) => {
  const item = props.instructors.find(option => option.id === id)

  return item ? [item.first_name, item.last_name].filter(Boolean).join(' ') : id
}
const vehicleLabel = (id: string | null) => {
  if (!id) return 'Bez wskazanego pojazdu'
  const item = props.vehicles.find(option => option.id === id)

  return item ? [item.registration_number, item.make, item.model].filter(Boolean).join(' ') : id
}
const locationLabel = (id: string | null) => (
  props.locations.find(option => option.id === id)?.name ?? (id ?? 'Bez wskazanej lokalizacji')
)
const canSearch = computed(() => Boolean(from.value && to.value && duration.value))

async function search(): Promise<void> {
  if (!canSearch.value || loading.value) return

  loading.value = true
  error.value = ''
  result.value = null

  const query = new URLSearchParams({
    from: from.value,
    to: to.value,
    duration_minutes: duration.value,
  })
  if (instructorId.value) query.set('instructor_id', instructorId.value)
  if (vehicleId.value) query.set('vehicle_id', vehicleId.value)
  if (locationId.value) query.set('location_id', locationId.value)
  if (studentId.value) query.set('student_id', studentId.value)

  try {
    result.value = (await api<Result>('/api/v1/calendar/free-driving-windows?' + query.toString())).data
  } catch (caught) {
    error.value = caught instanceof ApiError
      ? caught.message
      : 'Nie udało się wyszukać wolnych okien.'
  } finally {
    loading.value = false
  }
}

const reasonLabels: Record<string, string> = {
  instructor_busy: 'Instruktor ma już zaplanowaną jazdę', vehicle_busy: 'Pojazd jest zajęty',
  location_busy: 'Lokalizacja jest zajęta', student_busy: 'Kursant ma już zaplanowaną jazdę',
  instructor_absence: 'Instruktor ma opublikowaną nieobecność',
}
const formatTime = (value: string) => new Intl.DateTimeFormat('pl-PL', {
  timeZone: props.timezone,
  dateStyle: 'medium',
  timeStyle: 'short',
}).format(new Date(value))
</script>

<template>
  <section
    class="free-window-panel"
    role="dialog"
    aria-modal="true"
    aria-labelledby="free-window-title"
    data-testid="free-window-search-panel"
  >
    <header>
      <div>
        <h2 id="free-window-title">
          Znajdź wolne okna jazd
        </h2>
        <p>
          Propozycje wyliczone z grafiku instruktora i aktualnych zajętości. Wyszukiwanie niczego nie rezerwuje.
        </p>
      </div>
      <button
        class="button ghost"
        type="button"
        @click="emit('close')"
      >
        Zamknij
      </button>
    </header>

    <div class="free-window-filters">
      <label>
        Od
        <input
          v-model="from"
          type="date"
          data-testid="free-window-from"
        >
      </label>
      <label>
        Do
        <input
          v-model="to"
          type="date"
          data-testid="free-window-to"
        >
      </label>
      <label>
        Długość jazdy
        <select
          v-model="duration"
          data-testid="free-window-duration"
        >
          <option value="30">30 minut</option>
          <option value="45">45 minut</option>
          <option value="60">60 minut</option>
          <option value="90">90 minut</option>
          <option value="120">120 minut</option>
        </select>
      </label>
      <label>
        Instruktor
        <select
          v-model="instructorId"
          data-testid="free-window-instructor"
        >
          <option value="">Wszyscy dostępni</option>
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
        Pojazd
        <select
          v-model="vehicleId"
          data-testid="free-window-vehicle"
        >
          <option value="">Dowolny</option>
          <option
            v-for="item in vehicles"
            :key="item.id"
            :value="item.id"
          >
            {{ item.registration_number }} · {{ item.make }} {{ item.model }}
          </option>
        </select>
      </label>
      <label>
        Lokalizacja
        <select
          v-model="locationId"
          data-testid="free-window-location"
        >
          <option value="">Dowolna</option>
          <option
            v-for="item in locations"
            :key="item.id"
            :value="item.id"
          >
            {{ item.name }}
          </option>
        </select>
      </label>
      <label>
        Kursant
        <select
          v-model="studentId"
          data-testid="free-window-student"
        >
          <option value="">Bez filtra kursanta</option>
          <option
            v-for="item in students"
            :key="item.id"
            :value="item.id"
          >
            {{ item.first_name }} {{ item.last_name }}
          </option>
        </select>
      </label>
      <button
        class="button primary"
        type="button"
        :disabled="!canSearch || loading"
        data-testid="free-window-search-submit"
        @click="search"
      >
        {{ loading ? 'Szukam…' : 'Szukaj wolnych okien' }}
      </button>
    </div>

    <div
      v-if="error"
      role="alert"
    >
      <p>
        {{ error }}
      </p>
      <button
        class="button secondary"
        type="button"
        data-testid="free-window-retry"
        @click="search"
      >
        Ponów
      </button>
    </div>
    <div
      v-if="result"
      class="free-window-results"
      aria-live="polite"
    >
      <p>
        Strefa czasu OSK: {{ result.timezone }} · Wyniki: {{ result.candidates.length }}<span v-if="result.truncated"> (lista ograniczona do {{ result.limit }})</span>
      </p>
      <p v-if="result.candidates.length === 0 && result.blocked_windows.length === 0">
        Nie znaleziono okien w grafiku dla podanych filtrów.
      </p>
      <ol v-else>
        <li
          v-for="(candidate, index) in result.candidates"
          :key="candidate.starts_at + candidate.instructor_id + index"
        >
          <strong>
            {{ formatTime(candidate.starts_at) }} – {{ formatTime(candidate.ends_at) }}
          </strong>
          <span>
            {{ instructorLabel(candidate.instructor_id) }} · {{ vehicleLabel(candidate.vehicle_id) }} · {{ locationLabel(candidate.location_id) }}
          </span>
          <small>
            Propozycja — przed zapisem system ponownie sprawdzi dostępność.
          </small>
          <button
            class="button primary"
            type="button"
            data-testid="free-window-create-lesson"
            @click="emit('select', { candidate, studentId })"
          >
            Utwórz jazdę z tej propozycji
          </button>
        </li>
      </ol>
      <section
        v-if="result.blocked_windows.length"
        data-testid="free-window-blocked"
        class="free-window-blocked"
      >
        <h3>
          Terminy zajęte lub niedostępne
        </h3>
        <p v-if="result.blocked_truncated">
          Lista przyczyn została ograniczona do 100 terminów.
        </p>
        <ul>
          <li
            v-for="(window, index) in result.blocked_windows"
            :key="window.starts_at + window.instructor_id + index"
          >
            <strong>
              {{ formatTime(window.starts_at) }} – {{ formatTime(window.ends_at) }}
            </strong>
            <span>
              {{ instructorLabel(window.instructor_id) }} · {{ vehicleLabel(window.vehicle_id) }}
            </span>
            <ul>
              <li
                v-for="reason in window.reasons"
                :key="reason"
              >
                {{ reasonLabels[reason] ?? 'Niedostępność zasobu' }}
              </li>
            </ul>
          </li>
        </ul>
      </section>
    </div>
  </section>
</template>

<style scoped>
.free-window-panel { display: grid; gap: 1rem; padding: 1.25rem; border: 1px solid var(--border, #d7dce2); border-radius: .75rem; background: var(--surface, #fff); }
.free-window-panel > header { display: flex; justify-content: space-between; gap: 1rem; align-items: flex-start; }
.free-window-panel h2 { margin: 0; }
.free-window-panel p { margin: .35rem 0; }
.free-window-filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: .75rem; align-items: end; }
.free-window-filters label { display: grid; gap: .25rem; }
.free-window-filters input, .free-window-filters select { min-width: 0; width: 100%; }
.free-window-results ol { display: grid; gap: .5rem; padding-left: 1.5rem; }
.free-window-results li { display: grid; gap: .2rem; padding: .6rem; border-bottom: 1px solid var(--border, #d7dce2); }
.free-window-results small { opacity: .75; }
.free-window-blocked { border-top: 1px solid var(--border, #d7dce2); padding-top: .75rem; }
@media (max-width: 640px) { .free-window-panel > header { flex-direction: column; } }
</style>
