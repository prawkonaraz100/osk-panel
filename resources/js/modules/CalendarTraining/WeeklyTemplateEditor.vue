<script setup lang="ts">
import { computed, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type Interval = { day: number; start: string; end: string }
type Instructor = { id: string; first_name: string; last_name: string }

type Vehicle = { id: string; make: string; model: string; registration_number: string }
type Location = { id: string; name: string }

const props = defineProps<{ instructors: Instructor[]; vehicles: Vehicle[]; locations: Location[]; organizationTimezone: string }>()
const emit = defineEmits<{ busy: [value: boolean]; changed: [] }>()
const instructorId = ref('')
const loadedId = ref('')
const intervals = ref<Interval[]>([])
const savedSnapshot = ref('')
const dirty = computed(() => JSON.stringify(intervals.value) !== savedSnapshot.value)
const from = ref('')
const to = ref('')
const duration = ref(60)
const vehicleId = ref('')
const locationId = ref('')
const busy = ref(false)
const error = ref('')
const notice = ref('')
const days = ['Poniedziałek', 'Wtorek', 'Środa', 'Czwartek', 'Piątek', 'Sobota', 'Niedziela']

function path(): string {
  return '/api/v1/instructors/' + encodeURIComponent(instructorId.value) + '/weekly-template'
}
function setBusy(value: boolean): void {
  busy.value = value
  emit('busy', value)
}
function failure(cause: unknown): void {
  error.value = cause instanceof ApiError
    ? Object.values(cause.fields).flat()[0] ?? cause.message
    : 'Nie udało się potwierdzić operacji.'
}
async function load(): Promise<void> {
  if (busy.value) return
  loadedId.value = ''
  intervals.value = []
  savedSnapshot.value = ''
  vehicleId.value = ''
  locationId.value = ''
  error.value = ''
  notice.value = ''
  if (!instructorId.value) return
  setBusy(true)
  try {
    const { data } = await api<{ intervals: Interval[] }>(path())
    intervals.value = data.intervals
    savedSnapshot.value = JSON.stringify(data.intervals)
    loadedId.value = instructorId.value
  } catch (cause) {
    failure(cause)
  } finally {
    setBusy(false)
  }
}
function add(): void {
  if (intervals.value.length < 28) intervals.value.push({ day: 1, start: '09:00', end: '10:00' })
}
async function save(): Promise<void> {
  if (busy.value || !loadedId.value || loadedId.value !== instructorId.value) return
  error.value = ''
  notice.value = ''
  const sorted = [...intervals.value].sort((a, b) => a.day - b.day || a.start.localeCompare(b.start))
  if (sorted.some((item, index) => !item.start || !item.end || item.start >= item.end
    || (index > 0 && sorted[index - 1].day === item.day && sorted[index - 1].end > item.start))) {
    error.value = 'Przedziały muszą być poprawne i nie mogą na siebie nachodzić.'
    return
  }
  setBusy(true)
  try {
    const { data } = await api<{ intervals: Interval[] }>(path(), {
      method: 'PUT',
      body: JSON.stringify({ intervals: sorted }),
    })
    intervals.value = data.intervals
    savedSnapshot.value = JSON.stringify(data.intervals)
    notice.value = 'Grafik tygodniowy zapisany.'
    emit('changed')
  } catch (cause) {
    failure(cause)
  } finally {
    setBusy(false)
  }
}
async function generate(): Promise<void> {
  if (busy.value || dirty.value || !intervals.value.length || loadedId.value !== instructorId.value) return
  error.value = ''
  notice.value = ''
  if (!from.value || !to.value || from.value > to.value
    || (Date.parse(to.value) - Date.parse(from.value)) / 86400000 > 13
    || !Number.isInteger(duration.value) || duration.value < 30 || duration.value > 180) {
    error.value = 'Wybierz zakres do 14 dni i długość terminu od 30 do 180 minut.'
    return
  }
  if (!window.confirm('Utworzyć terminy z zapisanego grafiku? Nie zostaną automatycznie udostępnione kursantom.')) return
  setBusy(true)
  let changed = false
  try {
    const { data } = await api<{ created: unknown[]; skipped: number }>(path() + '/generate', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({
        from: from.value, to: to.value, duration_minutes: duration.value,
        vehicle_id: vehicleId.value || null, location_id: locationId.value || null,
      }),
    })
    notice.value = 'Utworzono: ' + data.created.length + '. Pominięto z powodu kolizji: ' + data.skipped + '.'
    changed = data.created.length > 0
  } catch (cause) {
    failure(cause)
  } finally {
    setBusy(false)
  }
  if (changed) emit('changed')
}
</script>

<template>
  <section
    class="weekly-editor"
    data-testid="weekly-template-editor"
  >
    <h3>Grafik tygodniowy instruktora</h3>
    <p>Godziny w strefie {{ props.organizationTimezone }}. Zapis grafiku nie tworzy terminów ani ofert dla kursantów.</p>
    <label>
      Instruktor grafiku
      <select
        v-model="instructorId"
        :disabled="busy || dirty"
        @change="load"
      >
        <option value="">
          Wybierz instruktora
        </option>
        <option
          v-for="item in instructors"
          :key="item.id"
          :value="item.id"
        >
          {{ item.first_name }} {{ item.last_name }}
        </option>
      </select>
    </label>
    <p
      v-if="error"
      role="alert"
    >
      {{ error }}
    </p>
    <p
      v-if="notice"
      role="status"
    >
      {{ notice }}
    </p>
    <form
      v-if="loadedId && loadedId === instructorId"
      @submit.prevent="save"
    >
      <fieldset :disabled="busy">
        <div
          v-for="(interval, index) in intervals"
          :key="index"
          class="weekly-row"
          data-testid="weekly-interval"
        >
          <label>
            Dzień tygodnia
            <select v-model.number="interval.day">
              <option
                v-for="(day, i) in days"
                :key="day"
                :value="i + 1"
              >
                {{ day }}
              </option>
            </select>
          </label>
          <label>
            Od
            <input
              v-model="interval.start"
              type="time"
              required
            >
          </label>
          <label>
            Do
            <input
              v-model="interval.end"
              type="time"
              required
            >
          </label>
          <button
            type="button"
            @click="intervals.splice(index, 1)"
          >
            Usuń przedział
          </button>
        </div>
        <button
          type="button"
          :disabled="intervals.length >= 28"
          @click="add"
        >
          Dodaj przedział
        </button>
        <button
          type="button"
          :disabled="busy || !dirty"
          @click="intervals = JSON.parse(savedSnapshot) as Interval[]"
        >
          Odrzuć niezapisane zmiany
        </button>
        <button
          class="button primary"
          type="submit"
        >
          Zapisz grafik
        </button>
      </fieldset>
    </form>
    <form
      v-if="loadedId && loadedId === instructorId && intervals.length"
      data-testid="template-generator"
      @submit.prevent="generate"
    >
      <h3>Generowanie terminów z grafiku</h3>
      <p v-if="dirty">
        Najpierw zapisz zmiany grafiku.
      </p>
      <p>Zakres do 14 dni. Niepełne przedziały i kolizje są pomijane. Terminy nie są automatycznie udostępniane kursantom.</p>
      <fieldset :disabled="busy || dirty">
        <label>
          Data od
          <input
            v-model="from"
            type="date"
            required
          >
        </label>
        <label>
          Data do
          <input
            v-model="to"
            type="date"
            required
          >
        </label>
        <label>
          Długość terminu (minuty)
          <input
            v-model.number="duration"
            type="number"
            min="30"
            max="180"
            step="1"
            required
          >
        </label>
        <label>
          Pojazd generatora
          <select v-model="vehicleId">
            <option value="">
              Bez pojazdu
            </option>
            <option
              v-for="item in vehicles"
              :key="item.id"
              :value="item.id"
            >
              {{ item.make }} {{ item.model }} · {{ item.registration_number }}
            </option>
          </select>
        </label>
        <label>
          Lokalizacja generatora
          <select v-model="locationId">
            <option value="">
              Bez lokalizacji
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
        <button
          class="button primary"
          type="submit"
        >
          Generuj z grafiku
        </button>
      </fieldset>
    </form>
  </section>
</template>

<style scoped>
.weekly-editor { border: 1px solid #dfe3e8; padding: 14px; margin: 12px 0; }
.weekly-editor fieldset { border: 0; padding: 12px 0; }
.weekly-row { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; margin-bottom: 12px; }
.weekly-editor button { margin-right: 8px; }
</style>
