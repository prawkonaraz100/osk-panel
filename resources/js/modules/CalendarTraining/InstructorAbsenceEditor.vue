<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { localMinute, zonedInstant } from './warsawTime'

type Interval = { starts_at: string; ends_at: string }
type Instructor = { id: string; first_name: string; last_name: string }
type Draft = { start: string; end: string; original?: Interval }

const props = defineProps<{ instructors: Instructor[]; disabled: boolean; organizationTimezone: string; initialInstructorId?: string | null }>()
const emit = defineEmits<{ busy: [value: boolean] }>()
const instructorId = ref('')
const loadedId = ref('')
const rows = ref<Draft[]>([])
const snapshot = ref('')
const busy = ref(false)
const error = ref('')
const notice = ref('')
const dirty = computed(() => JSON.stringify(rows.value) !== snapshot.value)

function path(): string {
  return '/api/v1/instructors/' + encodeURIComponent(instructorId.value) + '/absences'
}
function setBusy(value: boolean): void {
  busy.value = value
  emit('busy', value)
}
function accept(intervals: Interval[]): void {
  rows.value = intervals.map(interval => ({
    start: localMinute(interval.starts_at, props.organizationTimezone), end: localMinute(interval.ends_at, props.organizationTimezone), original: interval,
  }))
  snapshot.value = JSON.stringify(rows.value)
}
function failure(cause: unknown): void {
  if (cause instanceof ApiError && cause.status === 422) {
    error.value = 'Nie zapisano nieobecności. Sprawdź daty i rozwiąż kolizje z istniejącymi terminami lub wydarzeniami.'
  } else {
    error.value = 'Nie udało się potwierdzić operacji. Wczytaj dane ponownie.'
  }
}
async function load(): Promise<void> {
  if (busy.value || props.disabled) return
  loadedId.value = ''
  rows.value = []
  snapshot.value = ''
  notice.value = ''
  error.value = ''
  if (!instructorId.value) return
  setBusy(true)
  try {
    const { data } = await api<{ intervals: Interval[] }>(path())
    accept(data.intervals)
    loadedId.value = instructorId.value
  } catch (cause) {
    failure(cause)
  } finally {
    setBusy(false)
  }
}
function instant(value: string, original?: string): string | null {
  if (original && localMinute(original, props.organizationTimezone) === value) return original
  return zonedInstant(value, props.organizationTimezone)?.replace('.000Z', '+00:00') ?? null
}
onMounted(() => {
  if (!props.initialInstructorId) return
  instructorId.value = props.initialInstructorId
  void load()
})

async function save(): Promise<void> {
  if (busy.value || props.disabled || !loadedId.value || loadedId.value !== instructorId.value || !dirty.value) return
  notice.value = ''
  error.value = ''
  const intervals: Interval[] = []
  for (const row of rows.value) {
    const start = instant(row.start, row.original?.starts_at)
    const end = instant(row.end, row.original?.ends_at)
    if (!start || !end || Date.parse(start) >= Date.parse(end)) {
      error.value = 'Wprowadź poprawne, jednoznaczne daty i godziny. Koniec musi być późniejszy niż początek.'
      return
    }
    intervals.push({ starts_at: start, ends_at: end })
  }
  if (!window.confirm('Zapisać zmiany nieobecności? Istniejące rezerwacje nie zostaną automatycznie anulowane.')) return
  setBusy(true)
  try {
    const { data } = await api<{ intervals: Interval[] }>(path(), {
      method: 'PUT',
      body: JSON.stringify({ intervals }),
    })
    accept(data.intervals)
    notice.value = 'Nieobecności zapisane.'
  } catch (cause) {
    failure(cause)
    if (!(cause instanceof ApiError && cause.status === 422)) loadedId.value = ''
  } finally {
    setBusy(false)
  }
}
</script>

<template>
  <section
    class="absence-editor"
    data-testid="instructor-absence-editor"
  >
    <h3>Urlopy i nieobecności</h3>
    <p>Godziny w strefie czasowej szkoły. Zapis blokuje nowe kolidujące terminy, ale nie anuluje istniejących rezerwacji.</p>
    <label>
      Instruktor nieobecności
      <select
        v-model="instructorId"
        :disabled="busy || disabled || (loadedId !== '' && dirty)"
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
    <button
      type="button"
      :disabled="busy || disabled || !instructorId"
      @click="load"
    >
      Wczytaj nieobecności ponownie
    </button>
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
      <fieldset :disabled="busy || disabled">
        <p v-if="!rows.length">
          Brak zapisanych nieobecności.
        </p>
        <div
          v-for="(row, index) in rows"
          :key="index"
          class="absence-row"
          data-testid="absence-interval"
        >
          <label>
            Początek nieobecności
            <input
              v-model="row.start"
              type="datetime-local"
              required
            >
          </label>
          <label>
            Koniec nieobecności
            <input
              v-model="row.end"
              type="datetime-local"
              required
            >
          </label>
          <button
            type="button"
            @click="rows.splice(index, 1)"
          >
            Usuń nieobecność
          </button>
        </div>
        <button
          type="button"
          :disabled="rows.length >= 100"
          @click="rows.push({ start: '', end: '' })"
        >
          Dodaj nieobecność
        </button>
        <button
          class="button primary"
          type="submit"
          :disabled="!dirty"
        >
          Zapisz nieobecności
        </button>
      </fieldset>
    </form>
  </section>
</template>

<style scoped>
.absence-editor { border: 1px solid #dfe3e8; padding: 14px; margin: 12px 0; }
.absence-editor fieldset { border: 0; padding: 12px 0; }
.absence-row { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; margin-bottom: 12px; }
.absence-editor button { margin-right: 8px; }
</style>
