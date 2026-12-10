<script setup lang="ts">
import { ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type Interval = { day: number; start: string; end: string }
type Instructor = { id: string; first_name: string; last_name: string }

defineProps<{ instructors: Instructor[] }>()
const emit = defineEmits<{ busy: [value: boolean] }>()
const instructorId = ref('')
const loadedId = ref('')
const intervals = ref<Interval[]>([])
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
  error.value = ''
  notice.value = ''
  if (!instructorId.value) return
  setBusy(true)
  try {
    const { data } = await api<{ intervals: Interval[] }>(path())
    intervals.value = data.intervals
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
    notice.value = 'Grafik tygodniowy zapisany.'
  } catch (cause) {
    failure(cause)
  } finally {
    setBusy(false)
  }
}
</script>

<template>
  <section
    class="weekly-editor"
    data-testid="weekly-template-editor"
  >
    <h3>Grafik tygodniowy instruktora</h3>
    <p>Godziny w strefie Europe/Warsaw. Zapis grafiku nie tworzy terminów ani ofert dla kursantów.</p>
    <label>
      Instruktor grafiku
      <select
        v-model="instructorId"
        :disabled="busy"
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
          class="button primary"
          type="submit"
        >
          Zapisz grafik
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
