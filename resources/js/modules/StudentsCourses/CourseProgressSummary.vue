<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type Minutes = { theory_minutes: number; practical_minutes: number }
type Hours = { current_osk: Minutes; recognized_external: Minutes; totals: Minutes }
type Attempt = { exam_part: 'theory' | 'practical'; status: string; has_passing_evidence?: boolean }
const props = defineProps<{
  courseId: string
  requirements: {
    theory_training_required: boolean
    practical_training_required: boolean
    minimum_theory_minutes: number
    minimum_practical_minutes: number
    internal_theory_exam_required: boolean
    internal_practical_exam_required: boolean
  }
}>()
const parts = [
  { key: 'theory', label: 'Teoria', minutes: 'theory_minutes' },
  { key: 'practical', label: 'Praktyka', minutes: 'practical_minutes' },
] as const
const hours = ref<Hours | null>(null)
const attempts = ref<Attempt[] | null>(null)
const hoursError = ref('')
const examError = ref('')
const base = '/api/v1/course-enrollments/' + props.courseId

async function loadHours(): Promise<void> {
  hoursError.value = ''
  try {
    hours.value = (await api<Hours>(base + '/training-hours')).data
  } catch (error: unknown) {
    hoursError.value = error instanceof ApiError && error.status === 403
      ? 'Brak dostępu do godzin szkolenia.'
      : 'Nie udało się pobrać godzin szkolenia.'
  }
}

async function loadExams(): Promise<void> {
  examError.value = ''
  try {
    attempts.value = (await api<Attempt[]>(base + '/internal-exam-attempts')).data
  } catch (error: unknown) {
    examError.value = error instanceof ApiError && error.status === 403
      ? 'Brak dostępu do prób egzaminacyjnych.'
      : 'Nie udało się pobrać prób egzaminacyjnych.'
  }
}

function minutes(value: number): string {
  return Math.floor(value / 60) + ' godz. ' + (value % 60) + ' min'
}

function minimum(part: Attempt['exam_part']): number | null {
  const rules = props.requirements
  if (part === 'theory') return rules.theory_training_required ? rules.minimum_theory_minutes : null
  return rules.practical_training_required ? rules.minimum_practical_minutes : null
}

const attemptLabels: Record<string, string> = {
  created: 'Utworzony, jeszcze nierozpoczęty',
  in_progress: 'W toku',
  failed: 'Niezdany',
  passed: 'Zdany',
  invalidated: 'Unieważniony',
  technical_abort: 'Przerwany technicznie',
}

function confirmedPass(row: Attempt): boolean {
  return row.status === 'passed' && row.has_passing_evidence === true
}

function attemptLabel(row: Attempt): string {
  if (row.status === 'passed' && !confirmedPass(row)) return 'Brak potwierdzenia wyniku'
  return attemptLabels[row.status] ?? 'Status do sprawdzenia'
}

const exams = computed(() => parts.map(part => {
  const required = part.key === 'theory'
    ? props.requirements.internal_theory_exam_required
    : props.requirements.internal_practical_exam_required
  // attemptsForCourse returns descending course_attempt_sequence.
  const rows = (attempts.value ?? []).filter(row => row.exam_part === part.key)
  const passed = rows.filter(confirmedPass).length
  const failed = rows.filter(row => row.status === 'failed').length
  const latest = rows[0]
  const lastLabel = latest ? attemptLabel(latest) : 'Brak podejścia'
  const status = !required ? 'Niewymagany' : passed > 0 ? 'Zdany' : lastLabel
  return {
    ...part,
    inconsistent: rows.some(row => row.status === 'passed' && !confirmedPass(row)),
    outstanding: required && passed === 0,
    summary: status + ' · Próby: ' + rows.length + ' · Zdane: ' + passed + ' · Niezdane: ' + failed,
    latest: latest && status !== lastLabel ? lastLabel : null,
  }
}))

const remaining = computed(() => exams.value.filter(part => part.outstanding).map(part => part.label))

onMounted(() => {
  void loadHours()
  void loadExams()
})
</script>

<template>
  <section
    class="drawer-section"
    aria-label="Realizacja kursu"
  >
    <h3>Realizacja kursu</h3>
    <p class="module-note">
      Czas zegarowy. Jedna godzina szkoleniowa to 45 min teorii lub 60 min praktyki.
    </p>
    <div
      v-if="hours"
      class="requirement-grid"
    >
      <div
        v-for="part in parts"
        :key="part.key"
      >
        <strong>{{ part.label }}</strong>
        <span>W tej szkole: {{ minutes(hours.current_osk[part.minutes]) }}</span>
        <span>Uznano z innych szkół: {{ minutes(hours.recognized_external[part.minutes]) }}</span>
        <span>Razem: {{ minutes(hours.totals[part.minutes]) }}</span>
        <span v-if="minimum(part.key) === null">Szkolenie niewymagane</span>
        <template v-else>
          <span>Minimum: {{ minutes(minimum(part.key) ?? 0) }}</span>
          <strong>Pozostało: {{ minutes(Math.max(0, (minimum(part.key) ?? 0) - hours.totals[part.minutes])) }}</strong>
        </template>
      </div>
    </div>
    <div v-else-if="hoursError">
      <p role="alert">
        {{ hoursError }}
      </p>
      <button
        type="button"
        class="button ghost"
        @click="loadHours"
      >
        Ponów pobieranie godzin
      </button>
    </div>
    <p v-else>
      Pobieranie godzin…
    </p>
    <h4>Egzaminy wewnętrzne</h4>
    <template v-if="attempts">
      <p
        v-for="part in exams"
        :key="part.key"
      >
        {{ part.label }} — {{ part.summary }}
        <span v-if="part.latest"> · Ostatnia próba: {{ part.latest }}</span>
        <span v-if="part.inconsistent"> · Sprawdź zgodność próby z wynikiem przed kolejnym podejściem.</span>
      </p>
      <p>
        <strong>Pozostałe wymagane części egzaminu: {{ remaining.join(', ') || 'brak' }}</strong>
      </p>
      <p class="module-note">
        Liczba prób obejmuje też próby niezakończone. Zaliczenie wymaga potwierdzonego wyniku. Przy zakończeniu kursu system ponownie sprawdzi wymagania i wyniki.
      </p>
    </template>
    <div v-else-if="examError">
      <p role="alert">
        {{ examError }}
      </p>
      <button
        type="button"
        class="button ghost"
        @click="loadExams"
      >
        Ponów pobieranie prób
      </button>
    </div>
    <p v-else>
      Pobieranie prób…
    </p>
  </section>
</template>
