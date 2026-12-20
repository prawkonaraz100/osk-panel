<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api } from '../ResourcesCore/api'

type Location = { id: string; name: string }
type DayMetric = {
  date: string
  booked_slots: number
  available_slots: number
  booked_minutes: number
  available_minutes: number
  eligible_minutes: number
  occupancy_percent: number | null
  state: 'available' | 'no_comparison_basis'
}
type ResourceMetric = {
  id: string
  label: string
  booked_slots: number
  available_slots: number
  booked_minutes: number
  available_minutes: number
  eligible_minutes: number
  occupancy_percent: number | null
  days: DayMetric[]
}
type Summary = {
  resources_with_slots: number
  booked_slots: number
  available_slots: number
  booked_minutes: number
  available_minutes: number
  eligible_minutes: number
  occupancy_percent: number | null
  state: 'available' | 'no_comparison_basis'
}
type Report = {
  timezone: string
  period: { from: string; to: string; inclusive_days: number }
  source: 'availability_slots'
  metric_label: string
  limitation: string
  totals: { instructors: Summary; vehicles: Summary }
  resources: { instructors: ResourceMetric[]; vehicles: ResourceMetric[] }
}

const props = defineProps<{
  organizationTimezone: string
  locations: Location[]
}>()

const from = ref('')
const to = ref('')
const resourceType = ref<'all' | 'instructor' | 'vehicle'>('all')
const locationId = ref('')
const report = ref<Report | null>(null)
const loading = ref(false)
const error = ref('')
let requestSequence = 0

function dateInTimezone(value: Date, timezone: string): string {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
  }).formatToParts(value)
  const part = (type: string) => parts.find(item => item.type === type)?.value ?? ''
  return `${part('year')}-${part('month')}-${part('day')}`
}

function addDays(value: string, count: number): string {
  const date = new Date(`${value}T12:00:00Z`)
  date.setUTCDate(date.getUTCDate() + count)
  return date.toISOString().slice(0, 10)
}

function startOfWeek(value: string): string {
  const date = new Date(`${value}T12:00:00Z`)
  const weekday = date.getUTCDay() || 7
  date.setUTCDate(date.getUTCDate() - weekday + 1)
  return date.toISOString().slice(0, 10)
}

function formatMinutes(minutes: number): string {
  const safe = Math.max(0, Math.floor(Number.isFinite(minutes) ? minutes : 0))
  const hours = Math.floor(safe / 60)
  const remainder = safe % 60
  if (hours === 0) return `${remainder} min`
  if (remainder === 0) return `${hours} h`
  return `${hours} h ${remainder} min`
}

function percent(value: number | null): string {
  return value === null ? 'Brak podstawy porównania' : `${value.toFixed(2)}%`
}

async function load(): Promise<void> {
  const sequence = ++requestSequence
  loading.value = true
  error.value = ''
  report.value = null
  try {
    const params = new URLSearchParams({ from: from.value, to: to.value, resource_type: resourceType.value })
    if (locationId.value) params.set('location_id', locationId.value)
    const result = await api<Report>(`/api/v1/calendar/resource-utilization?${params.toString()}`)
    if (sequence !== requestSequence) return
    report.value = result.data
  } catch (cause) {
    if (sequence === requestSequence) {
      error.value = cause instanceof Error ? cause.message : 'Nie udało się pobrać obłożenia zasobów.'
    }
  } finally {
    if (sequence === requestSequence) loading.value = false
  }
}

function submit(): void {
  if (!from.value || !to.value) {
    error.value = 'Wybierz początek i koniec okresu.'
    return
  }
  if (to.value < from.value) {
    error.value = 'Koniec okresu nie może poprzedzać początku.'
    return
  }
  const first = new Date(`${from.value}T12:00:00Z`)
  const last = new Date(`${to.value}T12:00:00Z`)
  const days = Math.round((last.getTime() - first.getTime()) / 86_400_000) + 1
  if (days > 31) {
    error.value = 'Raport obejmuje maksymalnie 31 dni kalendarzowych OSK.'
    return
  }
  void load()
}

onMounted(() => {
  const monday = startOfWeek(dateInTimezone(new Date(), props.organizationTimezone))
  from.value = monday
  to.value = addDays(monday, 6)
  void load()
})
</script>

<template>
  <section
    class="resource-utilization"
    data-testid="calendar-resource-utilization"
    aria-labelledby="calendar-results-heading"
  >
    <header class="utilization-header">
      <div>
        <p class="eyebrow">
          Kalendarz · Raport operacyjny
        </p>
        <h2 id="calendar-results-heading">
          Obłożenie zasobów
        </h2>
        <p>
          Porównaj zapisane okna dostępności instruktorów i pojazdów w wybranym okresie.
        </p>
      </div>
      <form
        class="utilization-filters"
        @submit.prevent="submit"
      >
        <label>
          Od
          <input
            v-model="from"
            type="date"
            required
          >
        </label>
        <label>
          Do
          <input
            v-model="to"
            type="date"
            required
          >
        </label>
        <label>
          Zasób
          <select v-model="resourceType">
            <option value="all">
              Instruktorzy i pojazdy
            </option>
            <option value="instructor">
              Instruktorzy
            </option>
            <option value="vehicle">
              Pojazdy
            </option>
          </select>
        </label>
        <label>
          Lokalizacja
          <select v-model="locationId">
            <option value="">
              Wszystkie lokalizacje
            </option>
            <option
              v-for="location in props.locations"
              :key="location.id"
              :value="location.id"
            >
              {{ location.name }}
            </option>
          </select>
        </label>
        <button
          class="button primary"
          type="submit"
          :disabled="loading"
          data-testid="resource-utilization-apply"
        >
          Pokaż obłożenie
        </button>
      </form>
    </header>

    <p class="utilization-timezone">
      Zakres dat i granice dni:
      <strong>{{ props.organizationTimezone }}</strong>.
      Maksymalnie 31 dni w jednym raporcie.
    </p>
    <p
      v-if="error"
      class="utilization-error"
      role="alert"
    >
      {{ error }}
      <button
        class="button ghost"
        type="button"
        :disabled="loading"
        @click="load"
      >
        Ponów odczyt
      </button>
    </p>
    <p
      v-if="loading"
      class="utilization-state"
      role="status"
    >
      Obliczanie obłożenia zapisanych okien…
    </p>

    <template v-if="report && !loading">
      <p class="utilization-limitation">
        {{ report.limitation }}
      </p>
      <div
        class="utilization-summary-grid"
        data-testid="resource-utilization-summary"
      >
        <article
          v-if="resourceType !== 'vehicle'"
          class="utilization-summary"
          data-testid="instructor-utilization-summary"
        >
          <h3>
            Instruktorzy
          </h3>
          <strong>{{ percent(report.totals.instructors.occupancy_percent) }}</strong>
          <span>
            {{ report.totals.instructors.resources_with_slots }} zasobów ·
            {{ report.totals.instructors.booked_slots }} zajętych,
            {{ report.totals.instructors.available_slots }} dostępnych okien
          </span>
          <span>
            {{ formatMinutes(report.totals.instructors.booked_minutes) }} zajęte ·
            {{ formatMinutes(report.totals.instructors.available_minutes) }} dostępne
          </span>
        </article>
        <article
          v-if="resourceType !== 'instructor'"
          class="utilization-summary"
          data-testid="vehicle-utilization-summary"
        >
          <h3>
            Pojazdy
          </h3>
          <strong>{{ percent(report.totals.vehicles.occupancy_percent) }}</strong>
          <span>
            {{ report.totals.vehicles.resources_with_slots }} zasobów ·
            {{ report.totals.vehicles.booked_slots }} zajętych,
            {{ report.totals.vehicles.available_slots }} dostępnych okien
          </span>
          <span>
            {{ formatMinutes(report.totals.vehicles.booked_minutes) }} zajęte ·
            {{ formatMinutes(report.totals.vehicles.available_minutes) }} dostępne
          </span>
        </article>
      </div>

      <section
        v-if="resourceType !== 'vehicle'"
        class="utilization-resource-group"
        aria-labelledby="utilization-instructors-heading"
      >
        <h3 id="utilization-instructors-heading">
          Obłożenie instruktorów
        </h3>
        <p
          v-if="!report.resources.instructors.length"
          class="utilization-state"
          role="status"
        >
          Brak zapisanych okien dostępności instruktorów w tym okresie.
        </p>
        <div
          v-else
          class="utilization-table-wrap"
        >
          <table>
            <thead>
              <tr>
                <th>Instruktor</th>
                <th>Zajęte okna</th>
                <th>Dostępne okna</th>
                <th>Czas zajęty</th>
                <th>Czas dostępny</th>
                <th>Obłożenie</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="resource in report.resources.instructors"
                :key="resource.id"
                :data-resource-id="resource.id"
              >
                <th scope="row">
                  {{ resource.label }}
                </th>
                <td>{{ resource.booked_slots }}</td>
                <td>{{ resource.available_slots }}</td>
                <td>{{ formatMinutes(resource.booked_minutes) }}</td>
                <td>{{ formatMinutes(resource.available_minutes) }}</td>
                <td>{{ percent(resource.occupancy_percent) }}</td>
              </tr>
            </tbody>
          </table>
          <details
            v-for="resource in report.resources.instructors"
            :key="resource.id + '-days'"
            class="utilization-days"
          >
            <summary>
              {{ resource.label }} — rozbicie dzienne
            </summary>
            <table>
              <thead>
                <tr>
                  <th>Dzień OSK</th>
                  <th>Zajęte</th>
                  <th>Dostępne</th>
                  <th>Obłożenie</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="day in resource.days"
                  :key="day.date"
                >
                  <th scope="row">
                    {{ day.date }}
                  </th>
                  <td>{{ formatMinutes(day.booked_minutes) }}</td>
                  <td>{{ formatMinutes(day.available_minutes) }}</td>
                  <td>{{ percent(day.occupancy_percent) }}</td>
                </tr>
              </tbody>
            </table>
          </details>
        </div>
      </section>

      <section
        v-if="resourceType !== 'instructor'"
        class="utilization-resource-group"
        aria-labelledby="utilization-vehicles-heading"
      >
        <h3 id="utilization-vehicles-heading">
          Obłożenie pojazdów
        </h3>
        <p
          v-if="!report.resources.vehicles.length"
          class="utilization-state"
          role="status"
        >
          Brak zapisanych okien dostępności pojazdów w tym okresie.
        </p>
        <div
          v-else
          class="utilization-table-wrap"
        >
          <table>
            <thead>
              <tr>
                <th>Pojazd</th>
                <th>Zajęte okna</th>
                <th>Dostępne okna</th>
                <th>Czas zajęty</th>
                <th>Czas dostępny</th>
                <th>Obłożenie</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="resource in report.resources.vehicles"
                :key="resource.id"
                :data-resource-id="resource.id"
              >
                <th scope="row">
                  {{ resource.label }}
                </th>
                <td>{{ resource.booked_slots }}</td>
                <td>{{ resource.available_slots }}</td>
                <td>{{ formatMinutes(resource.booked_minutes) }}</td>
                <td>{{ formatMinutes(resource.available_minutes) }}</td>
                <td>{{ percent(resource.occupancy_percent) }}</td>
              </tr>
            </tbody>
          </table>
          <details
            v-for="resource in report.resources.vehicles"
            :key="resource.id + '-days'"
            class="utilization-days"
          >
            <summary>
              {{ resource.label }} — rozbicie dzienne
            </summary>
            <table>
              <thead>
                <tr>
                  <th>Dzień OSK</th>
                  <th>Zajęte</th>
                  <th>Dostępne</th>
                  <th>Obłożenie</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="day in resource.days"
                  :key="day.date"
                >
                  <th scope="row">
                    {{ day.date }}
                  </th>
                  <td>{{ formatMinutes(day.booked_minutes) }}</td>
                  <td>{{ formatMinutes(day.available_minutes) }}</td>
                  <td>{{ percent(day.occupancy_percent) }}</td>
                </tr>
              </tbody>
            </table>
          </details>
        </div>
      </section>
      <p class="utilization-period">
        Okres {{ report.period.from }}–{{ report.period.to }} ({{ report.period.inclusive_days }} dni OSK).
      </p>
    </template>
  </section>
</template>
  </section>
</template>

<style scoped>
.resource-utilization { display: grid; gap: 16px; min-width: 0; padding: 18px; }
.utilization-header { display: flex; flex-wrap: wrap; align-items: end; justify-content: space-between; gap: 16px; }
.utilization-header h2 { margin: 3px 0 6px; font-size: 20px; }
.utilization-header p { margin: 0; color: #64748b; }
.utilization-filters { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; }
.utilization-filters label { display: grid; gap: 4px; min-width: 145px; color: #475569; font-size: 12px; }
.utilization-filters input, .utilization-filters select { min-height: 40px; min-width: 0; padding: 7px 9px; border: 1px solid #cbd5e1; border-radius: 7px; background: white; color: #1e293b; }
.utilization-filters button { min-height: 40px; }
.utilization-timezone, .utilization-limitation, .utilization-period { margin: 0; color: #64748b; font-size: 12px; }
.utilization-limitation { padding: 10px 12px; border-left: 3px solid #64748b; background: #f8fafc; }
.utilization-error { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; color: #991b1b; }
.utilization-state { padding: 14px; color: #64748b; background: #f8fafc; border-radius: 8px; }
.utilization-summary-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.utilization-summary, .utilization-resource-group { min-width: 0; padding: 14px; border: 1px solid #e2e8f0; border-radius: 10px; background: white; }
.utilization-summary { display: grid; gap: 6px; }
.utilization-summary h3, .utilization-resource-group h3 { margin: 0 0 8px; font-size: 15px; }
.utilization-summary strong { font-size: 22px; }
.utilization-summary span { color: #475569; font-size: 12px; }
.utilization-table-wrap { overflow-x: auto; }
.utilization-table-wrap table { width: 100%; border-collapse: collapse; font-size: 13px; }
.utilization-table-wrap th, .utilization-table-wrap td { padding: 9px; border-bottom: 1px solid #e2e8f0; text-align: left; white-space: nowrap; }
.utilization-days { margin-top: 8px; padding: 8px 10px; border: 1px solid #e2e8f0; border-radius: 7px; }
.utilization-days summary { cursor: pointer; min-height: 36px; display: flex; align-items: center; font-weight: 600; }
.utilization-period { text-align: right; }
@media (max-width: 760px) {
  .utilization-summary-grid { grid-template-columns: minmax(0, 1fr); }
  .utilization-filters { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); width: 100%; }
  .utilization-filters label { min-width: 0; }
  .utilization-filters button { grid-column: 1 / -1; }
  .resource-utilization { padding: 12px; }
}
</style>
