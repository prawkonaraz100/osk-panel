<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { api } from '../ResourcesCore/api'
import { localMinute } from './warsawTime'

type Day = { key: string; date: Date }
type WeeklyInterval = { day: number; start: string; end: string }
type AbsenceInterval = { starts_at: string; ends_at: string }

const props = defineProps<{
  instructorId: string
  days: Day[]
  organizationTimezone: string
  singleDay?: boolean
}>()
const emit = defineEmits<{ editWeekly: []; editAbsences: [] }>()

const weekly = ref<WeeklyInterval[]>([])
const absences = ref<AbsenceInterval[]>([])
const loading = ref(false)
const failed = ref(false)
let requestSequence = 0

const dayRows = computed(() => props.days.map(day => {
  const weekday = day.date.getUTCDay() === 0 ? 7 : day.date.getUTCDay()
  const working = weekly.value.filter(interval => interval.day === weekday)
  const unavailable = absences.value.flatMap(interval => {
    const start = localMinute(interval.starts_at, props.organizationTimezone)
    const end = localMinute(interval.ends_at, props.organizationTimezone)
    const startDate = start.slice(0, 10)
    const endDate = end.slice(0, 10)
    if (day.key < startDate || day.key > endDate) return []
    const from = startDate === day.key ? start.slice(11, 16) : '00:00'
    const to = endDate === day.key ? end.slice(11, 16) : '24:00'
    return [{ from, to }]
  })
  return { ...day, working, unavailable }
}))

watch(
  () => [props.instructorId, props.organizationTimezone] as const,
  async ([instructorId]) => {
    const sequence = ++requestSequence
    weekly.value = []
    absences.value = []
    failed.value = false
    if (!instructorId) return
    loading.value = true
    try {
      const encoded = encodeURIComponent(instructorId)
      const [template, absence] = await Promise.all([
        api<{ intervals: WeeklyInterval[] }>(`/api/v1/instructors/${encoded}/weekly-template`),
        api<{ intervals: AbsenceInterval[] }>(`/api/v1/instructors/${encoded}/absences`),
      ])
      if (sequence !== requestSequence) return
      weekly.value = template.data.intervals
      absences.value = absence.data.intervals
    } catch {
      if (sequence === requestSequence) failed.value = true
    } finally {
      if (sequence === requestSequence) loading.value = false
    }
  },
  { immediate: true },
)
</script>

<template>
  <section
    class="instructor-availability-overlay"
    data-testid="instructor-availability-overlay"
    aria-label="Dostępność i nieobecności instruktora"
  >
    <div class="overlay-heading">
      <strong>Dostępność / nieobecności</strong>
      <span v-if="loading">Wczytywanie…</span>
      <span
        v-else-if="failed"
        role="status"
      >Nie udało się pobrać danych dostępności.</span>
      <span v-else>Podgląd · {{ organizationTimezone }}</span>
      <div class="overlay-actions">
        <button
          type="button"
          class="button ghost"
          @click="emit('editWeekly')"
        >
          Edytuj grafik
        </button>
        <button
          type="button"
          class="button ghost"
          @click="emit('editAbsences')"
        >
          Edytuj nieobecności
        </button>
      </div>
    </div>
    <div
      v-if="!loading && !failed"
      class="overlay-days"
      :class="{ 'overlay-days-single': props.singleDay }"
    >
      <div
        v-for="day in dayRows"
        :key="day.key"
        class="overlay-day"
        :data-overlay-day="day.key"
      >
        <strong>{{ ['Niedz', 'Pon', 'Wt', 'Śr', 'Czw', 'Pt', 'Sob'][day.date.getUTCDay()] }}</strong>
        <span
          v-for="(interval, itemIndex) in day.working"
          :key="'w' + itemIndex"
          class="overlay-availability"
        >
          {{ interval.start }}–{{ interval.end }}
        </span>
        <span
          v-for="(interval, itemIndex) in day.unavailable"
          :key="'a' + itemIndex"
          class="overlay-absence"
        >
          Nieobecny {{ interval.from }}–{{ interval.to }}
        </span>
        <span
          v-if="!day.working.length && !day.unavailable.length"
          class="overlay-empty"
        >Poza grafikiem</span>
      </div>
    </div>
  </section>
</template>

<style scoped>
.instructor-availability-overlay { margin: 0 0 10px; padding: 8px; border: 1px solid #dfe3e8; border-radius: 7px; background: #fff; pointer-events: none; }
/* The overlay is a visual sibling layered over the planner. Its action controls remain interactive, but the rest must never become the native drag hit target. */
.instructor-availability-overlay .overlay-actions,
.instructor-availability-overlay .overlay-actions button { pointer-events: auto; }
.overlay-heading { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px; margin-bottom: 7px; font-size: 11px; }
.overlay-heading span { color: #6b7280; }
.overlay-actions { display: flex; flex-wrap: wrap; gap: 6px; }
.overlay-actions button { min-height: 36px; }
.overlay-days { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 4px; }
.overlay-day { display: flex; min-width: 0; min-height: 48px; flex-direction: column; gap: 3px; padding: 5px; border-radius: 5px; background: #f8fafc; font-size: 10px; }
/* The overlay is a read-only visual projection above the weekly lanes.
   Let native drag hit-testing pass through it to the real day/slot targets. */
.overlay-days,
.overlay-days * { pointer-events: none; }
.overlay-day > strong { color: #374151; }
.overlay-availability { padding: 2px 3px; border-left: 3px solid #16835d; background: #eaf6f0; color: #14583f; overflow-wrap: anywhere; }
.overlay-absence { padding: 2px 3px; border-left: 3px solid #b45309; background: #fff2df; color: #854d0e; overflow-wrap: anywhere; }
.overlay-empty { color: #9ca3af; }
@media (max-width: 640px) { .overlay-days { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
.overlay-days-single { grid-template-columns: minmax(0, 1fr); }
.overlay-days-single .overlay-day { min-height: auto; }
</style>
