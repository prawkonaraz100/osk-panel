<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { zonedInstant } from './warsawTime'

type Instructor = { id: string; first_name: string; last_name: string }
type Student = { id: string; first_name: string; last_name: string }
type Vehicle = { id: string; make: string; model: string; registration_number: string }
type Location = { id: string; name: string }
type Slot = { id: string; instructor_id: string | null; starts_at: string; ends_at: string; status: string; training_session_id: string | null }
type Comparison = { resourceId: string; resourceName: string; instructorId: string; vehicleId: string; slots: Slot[]; error: string }

const props = defineProps<{
  organizationTimezone: string
  instructors: Instructor[]
  students: Student[]
  vehicles: Vehicle[]
  locations: Location[]
  initialMonth: string
}>()

const selectedStudent = ref('')
const compareBy = ref<'instructor' | 'vehicle' | 'combination'>('instructor')
const selectedInstructors = ref<string[]>([])
const selectedVehicles = ref<string[]>([])
const selectedInstructorFilter = ref('')
const selectedVehicle = ref('')
const selectedLocation = ref('')
const fromDate = ref(props.initialMonth + '-01')
const monthParts = props.initialMonth.split('-').map(Number)
const toDate = ref(new Date(Date.UTC(monthParts[0], monthParts[1], 0)).toISOString().slice(0, 10))
const duration = ref('60')
const loading = ref(false)
const error = ref('')
const comparisons = ref<Comparison[]>([])
let requestSequence = 0

watch(
  [selectedStudent, compareBy, selectedInstructors, selectedVehicles, selectedInstructorFilter, selectedVehicle, selectedLocation, fromDate, toDate, duration],
  () => {
    ++requestSequence
    loading.value = false
    comparisons.value = []
    error.value = ''
  },
  { deep: true },
)

const selectedResourceIds = computed(() => {
  if (compareBy.value === 'instructor') return selectedInstructors.value
  if (compareBy.value === 'vehicle') return selectedVehicles.value
  return selectedInstructors.value.flatMap(instructorId => selectedVehicles.value.map(vehicleId => instructorId + ':' + vehicleId))
})
const canCompare = computed(() => Boolean(selectedStudent.value)
  && selectedResourceIds.value.length > 0
  && selectedResourceIds.value.length <= 16
  && (compareBy.value !== 'combination' || (selectedInstructors.value.length > 0 && selectedVehicles.value.length > 0))
  && Boolean(fromDate.value && toDate.value && fromDate.value <= toDate.value)
  && !loading.value)

function instructorName(id: string): string {
  const item = props.instructors.find(value => value.id === id)
  return item ? item.first_name + ' ' + item.last_name : 'Instruktor'
}
function vehicleName(id: string): string {
  const item = props.vehicles.find(value => value.id === id)
  return item ? item.make + ' ' + item.model + ' · ' + item.registration_number : 'Pojazd'
}
function dateTime(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', {
    weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit',
    timeZone: props.organizationTimezone,
  }).format(new Date(value))
}
function toggleInstructor(id: string, checked: boolean): void {
  if (checked) {
    const limit = compareBy.value === 'combination' ? 4 : 6
    if (selectedInstructors.value.length < limit && !selectedInstructors.value.includes(id)) selectedInstructors.value = [...selectedInstructors.value, id]
  } else {
    selectedInstructors.value = selectedInstructors.value.filter(value => value !== id)
  }
}
function toggleVehicle(id: string, checked: boolean): void {
  if (checked) {
    const limit = compareBy.value === 'combination' ? 4 : 6
    if (selectedVehicles.value.length < limit && !selectedVehicles.value.includes(id)) selectedVehicles.value = [...selectedVehicles.value, id]
  } else {
    selectedVehicles.value = selectedVehicles.value.filter(value => value !== id)
  }
}
async function compare(resourceIds = [...selectedResourceIds.value], retryOnly = false): Promise<void> {
  if ((!retryOnly && !canCompare.value) || loading.value) return
  const sequence = ++requestSequence
  loading.value = true
  error.value = ''
  if (!retryOnly) comparisons.value = []
  try {
    const firstDay = new Date(fromDate.value + 'T00:00:00Z')
    const lastDay = new Date(toDate.value + 'T00:00:00Z')
    const calendarDays = Math.floor((lastDay.getTime() - firstDay.getTime()) / 86400000) + 1
    if (!Number.isFinite(firstDay.getTime()) || !Number.isFinite(lastDay.getTime()) || calendarDays < 1 || calendarDays > 90) {
      throw new Error('Zakres porównania musi obejmować od 1 do 90 dni.')
    }
    lastDay.setUTCDate(lastDay.getUTCDate() + 1)
    const from = zonedInstant(fromDate.value + 'T00:00', props.organizationTimezone)
    const to = zonedInstant(lastDay.toISOString().slice(0, 10) + 'T00:00', props.organizationTimezone)
    if (!from || !to) throw new Error('Nie można ustalić granic zakresu w strefie szkoły.')
    const targets = resourceIds.map(resourceId => {
      if (compareBy.value === 'combination') {
        const [instructorId, vehicleId] = resourceId.split(':')
        return {
          resourceId,
          instructorId,
          vehicleId,
          resourceName: instructorName(instructorId) + ' · ' + vehicleName(vehicleId),
        }
      }
      return {
        resourceId,
        instructorId: compareBy.value === 'instructor' ? resourceId : selectedInstructorFilter.value,
        vehicleId: compareBy.value === 'vehicle' ? resourceId : selectedVehicle.value,
        resourceName: compareBy.value === 'instructor' ? instructorName(resourceId) : vehicleName(resourceId),
      }
    })
    const results = await Promise.all(targets.map(async target => {
      const params = new URLSearchParams({ from, to, student_id: selectedStudent.value })
      if (compareBy.value === 'instructor') {
        params.set('staff_id', target.resourceId)
        if (selectedVehicle.value) params.set('vehicle_id', selectedVehicle.value)
      } else if (compareBy.value === 'vehicle') {
        params.set('vehicle_id', target.resourceId)
        if (selectedInstructorFilter.value) params.set('staff_id', selectedInstructorFilter.value)
      } else {
        params.set('staff_id', target.instructorId)
        params.set('vehicle_id', target.vehicleId)
      }
      if (selectedLocation.value) params.set('location_id', selectedLocation.value)
      try {
        const response = await api<Slot[]>('/api/v1/availability-slots?' + params.toString())
        const free = response.data.filter(slot => slot.status === 'available' && !slot.training_session_id)
          .filter(slot => !duration.value || Math.round((Date.parse(slot.ends_at) - Date.parse(slot.starts_at)) / 60000) === Number(duration.value))
        return { ...target, slots: free, error: '' }
      } catch (caught: unknown) {
        const message = caught instanceof ApiError && caught.status === 403
          ? 'Brak uprawnienia do odczytu terminów tego zasobu.'
          : 'Nie udało się odczytać terminów. Wynik nie jest traktowany jako brak dostępności.'
        return { ...target, slots: [], error: message }
      }
    }))
    if (sequence === requestSequence) {
      if (retryOnly) {
        const retried = new Map(results.map(result => [result.resourceId, result]))
        comparisons.value = comparisons.value.map(result => retried.get(result.resourceId) ?? result)
      } else {
        comparisons.value = results
      }
    }
  } catch (caught: unknown) {
    if (sequence === requestSequence) error.value = caught instanceof Error ? caught.message : 'Nie udało się porównać dostępności.'
  } finally {
    if (sequence === requestSequence) loading.value = false
  }
}

function retryFailed(): void {
  const failed = comparisons.value.filter(result => result.error).map(result => result.resourceId)
  if (failed.length) void compare(failed, true)
}
</script>

<template>
  <section
    class="availability-compare"
    data-testid="availability-compare"
  >
    <div>
      <h3>Porównaj dostępność zasobów dla kursanta</h3>
      <p>
        Porównanie korzysta z aktualnych opublikowanych terminów i serwerowej kontroli kolizji.
        Nie rezerwuje terminów.
      </p>
    </div>
    <label class="availability-compare-mode">
      Porównuj według
      <select
        v-model="compareBy"
        aria-label="Rodzaj porównywanych zasobów"
        :disabled="loading"
      >
        <option value="instructor">Instruktorów</option>
        <option value="vehicle">Pojazdów</option>
        <option value="combination">Kombinacje instruktor + pojazd</option>
      </select>
    </label>
    <div class="availability-compare-filters">
      <label>
        Kursant
        <select
          v-model="selectedStudent"
          aria-label="Kursant do porównania"
          :disabled="loading"
        >
          <option value="">Wybierz kursanta</option>
          <option
            v-for="student in students"
            :key="student.id"
            :value="student.id"
          >
            {{ student.first_name }} {{ student.last_name }}
          </option>
        </select>
      </label>
      <label>
        Od dnia
        <input
          v-model="fromDate"
          type="date"
          aria-label="Początek zakresu porównania"
          :disabled="loading"
        >
      </label>
      <label>
        Do dnia
        <input
          v-model="toDate"
          type="date"
          :min="fromDate"
          aria-label="Koniec zakresu porównania"
          :disabled="loading"
        >
      </label>
      <label>
        Długość terminu
        <select
          v-model="duration"
          aria-label="Długość porównywanego terminu"
          :disabled="loading"
        >
          <option value="">Dowolna</option>
          <option value="30">30 minut</option>
          <option value="45">45 minut</option>
          <option value="60">60 minut</option>
          <option value="90">90 minut</option>
          <option value="120">120 minut</option>
        </select>
      </label>
      <label v-if="compareBy === 'instructor'">
        Pojazd (opcjonalnie)
        <select
          v-model="selectedVehicle"
          aria-label="Pojazd do porównania"
          :disabled="loading"
        >
          <option value="">Dowolny</option>
          <option
            v-for="vehicle in vehicles"
            :key="vehicle.id"
            :value="vehicle.id"
          >
            {{ vehicle.make }} {{ vehicle.model }} · {{ vehicle.registration_number }}
          </option>
        </select>
      </label>
      <label v-if="compareBy === 'vehicle'">
        Instruktor (opcjonalnie)
        <select
          v-model="selectedInstructorFilter"
          aria-label="Instruktor ograniczający porównanie pojazdów"
          :disabled="loading"
        >
          <option value="">Dowolny</option>
          <option
            v-for="instructor in instructors"
            :key="instructor.id"
            :value="instructor.id"
          >
            {{ instructor.first_name }} {{ instructor.last_name }}
          </option>
        </select>
      </label>
      <label>
        Lokalizacja (opcjonalnie)
        <select
          v-model="selectedLocation"
          aria-label="Lokalizacja do porównania"
          :disabled="loading"
        >
          <option value="">Dowolna</option>
          <option
            v-for="location in locations"
            :key="location.id"
            :value="location.id"
          >
            {{ location.name }}
          </option>
        </select>
      </label>
    </div>
    <fieldset
      v-if="compareBy === 'instructor' || compareBy === 'combination'"
      class="availability-compare-instructors"
    >
      <legend>Instruktorzy (maksymalnie {{ compareBy === 'combination' ? 4 : 6 }})</legend>
      <label
        v-for="instructor in instructors"
        :key="instructor.id"
        :data-instructor-option-id="instructor.id"
      >
        <input
          type="checkbox"
          :checked="selectedInstructors.includes(instructor.id)"
          :disabled="loading || (!selectedInstructors.includes(instructor.id) && selectedInstructors.length >= (compareBy === 'combination' ? 4 : 6))"
          @change="toggleInstructor(instructor.id, ($event.target as HTMLInputElement).checked)"
        >
        {{ instructor.first_name }} {{ instructor.last_name }}
      </label>
    </fieldset>
    <fieldset
      v-if="compareBy === 'vehicle' || compareBy === 'combination'"
      class="availability-compare-instructors"
    >
      <legend>Pojazdy (maksymalnie {{ compareBy === 'combination' ? 4 : 6 }})</legend>
      <label
        v-for="vehicle in vehicles"
        :key="vehicle.id"
        :data-vehicle-option-id="vehicle.id"
      >
        <input
          type="checkbox"
          :checked="selectedVehicles.includes(vehicle.id)"
          :disabled="loading || (!selectedVehicles.includes(vehicle.id) && selectedVehicles.length >= (compareBy === 'combination' ? 4 : 6))"
          @change="toggleVehicle(vehicle.id, ($event.target as HTMLInputElement).checked)"
        >
        {{ vehicle.make }} {{ vehicle.model }} · {{ vehicle.registration_number }}
      </label>
    </fieldset>
    <button
      class="button primary"
      type="button"
      data-testid="compare-resources"
      :disabled="!canCompare"
      @click="compare()"
    >
      {{ loading ? 'Porównywanie…' : 'Porównaj dostępność' }}
    </button>
    <button
      v-if="comparisons.some(result => result.error)"
      class="button ghost"
      type="button"
      data-testid="retry-failed-instructors"
      :disabled="loading"
      @click="retryFailed"
    >
      {{ loading ? 'Ponawianie…' : 'Ponów błędne odczyty' }}
    </button>
    <p
      v-if="error"
      class="flash error"
      role="alert"
    >
      {{ error }}
    </p>
    <div
      v-if="comparisons.length"
      class="availability-compare-results"
      aria-live="polite"
    >
      <article
        v-for="result in comparisons"
        :key="result.resourceId"
        class="availability-compare-result"
        :data-resource-id="result.resourceId"
      >
        <h4>{{ result.resourceName }}</h4>
        <p
          v-if="result.error"
          class="flash error"
          role="alert"
        >
          {{ result.error }}
        </p>
        <div v-else>
          <p class="availability-compare-count">
            {{ result.slots.length }} wolnych terminów
          </p>
          <ul v-if="result.slots.length">
            <li
              v-for="slot in result.slots.slice(0, 3)"
              :key="slot.id"
            >
              {{ dateTime(slot.starts_at) }}–{{ dateTime(slot.ends_at) }}
            </li>
          </ul>
          <p v-else>
            Brak wolnych terminów w wybranym zakresie.
          </p>
        </div>
      </article>
    </div>
    <p
      v-if="comparisons.length && comparisons.every(result => !result.error)"
      class="availability-note"
    >
      To podgląd, nie rezerwacja. Zapis terminu ponownie sprawdza aktualne claims i może odrzucić nieaktualny wynik.
    </p>
  </section>
</template>

<style scoped>
.availability-compare { display: grid; gap: 1rem; padding: 1rem; margin: 1rem 0; border: 1px solid var(--border, #d6dbe1); border-radius: .75rem; }
.availability-compare h3, .availability-compare h4, .availability-compare p { margin: 0; }
.availability-compare-filters, .availability-compare-results { display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: .75rem; }
.availability-compare-filters label { display: grid; gap: .35rem; }
.availability-compare-instructors { display: flex; flex-wrap: wrap; gap: .75rem 1rem; }
.availability-compare-instructors label { display: inline-flex; align-items: center; gap: .4rem; }
.availability-compare-result { padding: .75rem; border: 1px solid var(--border, #d6dbe1); border-radius: .5rem; }
.availability-compare-result ul { margin: .5rem 0 0; padding-left: 1.25rem; }
.availability-compare-count { font-weight: 600; }
@media (max-width: 640px) { .availability-compare { padding: .75rem; } .availability-compare-instructors { display: grid; grid-template-columns: 1fr 1fr; } }
</style>
