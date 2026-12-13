<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, ApiError } from '../ResourcesCore/api'

type Part = { minimum_minutes: number; remaining_minutes: number; exam_required: boolean; training_required: boolean }
type Row = {
  course_id: string
  student_id: string
  student_name: string
  category: string
  stage: string
  location_id: string | null
  lead_instructor_id: string | null
  last_attendance: string | null
  next_lesson: string | null
  theory_attempts: number
  practical_attempts: number
  hours: null | {
    totals: { theory_minutes: number; practical_minutes: number }
    assessment: { theory: Part; practical: Part; blockers: string[]; exemption_basis_code: string | null }
  }
}
type Result = { data: Row[]; meta: { page: number; last_page: number; total: number } }
defineProps<{
  categories: { code: string }[]
  stages: { value: string; label: string; blocked?: boolean }[]
  locations: { id: string; name: string }[]
  instructors: { id: string; first_name: string; last_name: string }[]
  instructorMap: Map<string, string>
  locationMap: Map<string, string>
  stageLabel: (value: string) => string
}>()
const parts = [
  { key: 'theory', label: 'Teoria', minutes: 'theory_minutes', attempts: 'theory_attempts' },
  { key: 'practical', label: 'Praktyka', minutes: 'practical_minutes', attempts: 'practical_attempts' },
] as const
const filters = ref({ location_id: '', lead_instructor_id: '', category: '', training_stage: '', without_next_lesson: false })
const report = ref<Result | null>(null)
const error = ref('')
const loading = ref(false)
const date = new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Warsaw' })

function duration(minutes: number): string {
  return Math.floor(minutes / 60) + ' godz. ' + minutes % 60 + ' min'
}

async function load(page = 1): Promise<void> {
  const params = new URLSearchParams({ course_progress: 'true', page: String(page), per_page: '10' })
  for (const [key, value] of Object.entries(filters.value)) {
    if (value) params.set(key, String(value))
  }
  error.value = ''
  report.value = null
  loading.value = true
  try {
    report.value = (await api<Result>('/api/v1/students?' + params.toString())).data
  } catch (caught: unknown) {
    error.value = caught instanceof ApiError && caught.status === 403
      ? 'Brak dostępu do pełnego raportu postępów.'
      : 'Nie udało się pobrać raportu. Spróbuj ponownie.'
  } finally {
    loading.value = false
  }
}

onMounted(() => { void load() })
</script>

<template>
  <section
    class="table-card progress-report"
    aria-label="Raport postępów"
  >
    <h3>Postępy na aktywnych kursach</h3>
    <p>Godziny zegarowe · terminy według czasu w Polsce · ostatnia obecność na zakończonych zajęciach</p>
    <fieldset
      :disabled="loading"
      @change="report = null"
    >
      <label>Oddział
        <select v-model="filters.location_id">
          <option value="">
            Wszystkie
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
      <label>Instruktor prowadzący
        <select v-model="filters.lead_instructor_id">
          <option value="">
            Wszystkie
          </option>
          <option
            v-for="item in instructors"
            :key="item.id"
            :value="item.id"
          >
            {{ item.first_name + ' ' + item.last_name }}
          </option>
        </select>
      </label>
      <label>Kategoria
        <select v-model="filters.category">
          <option value="">
            Wszystkie
          </option>
          <option
            v-for="item in categories"
            :key="item.code"
            :value="item.code"
          >
            {{ item.code }}
          </option>
        </select>
      </label>
      <label>Etap
        <select v-model="filters.training_stage">
          <option value="">
            Wszystkie
          </option>
          <option
            v-for="item in stages.filter(stage => !stage.blocked)"
            :key="item.value"
            :value="item.value"
          >
            {{ item.label }}
          </option>
        </select>
      </label>
      <label>
        <input
          v-model="filters.without_next_lesson"
          type="checkbox"
        >
        Bez zaplanowanej jazdy
      </label>
      <button
        type="button"
        class="button primary"
        @click="load()"
      >
        Pokaż raport
      </button>
    </fieldset>
    <p v-if="loading">
      Pobieranie postępów…
    </p>
    <p
      v-if="error"
      role="alert"
    >
      {{ error }}
    </p>
    <template v-if="report">
      <p v-if="!report.data.length">
        Brak aktywnych kursów dla wybranych filtrów.
      </p>
      <div
        v-else
        class="report-scroll"
      >
        <table class="student-table">
          <caption>Kursy: {{ report.meta.total }} · strona {{ report.meta.page }} z {{ report.meta.last_page }}</caption>
          <thead>
            <tr>
              <th>Kursant i etap</th>
              <th>Oddział i prowadzący</th>
              <th>Realizacja i braki</th>
              <th>Obecność i następna jazda</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in report.data"
              :key="row.course_id"
            >
              <td>
                <a :href="`/kursanci/${row.student_id}?progress_course=${row.course_id}`">{{ row.student_name }} · {{ row.category }}</a>
                <div>{{ stageLabel(row.stage) }}</div>
              </td>
              <td>
                {{ row.location_id ? locationMap.get(row.location_id) ?? 'Oddział niedostępny' : 'Bez oddziału' }}
                <div>{{ row.lead_instructor_id ? instructorMap.get(row.lead_instructor_id) ?? 'Dane niedostępne' : 'Bez prowadzącego' }}</div>
              </td>
              <td>
                <template v-if="row.hours">
                  <div
                    v-for="part in parts"
                    :key="part.key"
                  >
                    <strong>{{ part.label }} · {{ duration(row.hours.totals[part.minutes]) }}</strong>
                    <span v-if="row.hours.assessment[part.key].training_required">
                      z {{ duration(row.hours.assessment[part.key].minimum_minutes) }} · pozostało {{ duration(row.hours.assessment[part.key].remaining_minutes) }}
                    </span>
                    <span v-else> · szkolenie niewymagane</span>
                    <div>
                      Egzamin {{ !row.hours.assessment[part.key].exam_required ? 'niewymagany' : row.hours.assessment.blockers.includes(part.key + '_exam') ? 'do zaliczenia' : 'zdany' }} · próby: {{ row[part.attempts] }}
                    </div>
                  </div>
                  <small v-if="row.hours.assessment.exemption_basis_code">Zwolnienie: {{ row.hours.assessment.exemption_basis_code }}</small>
                </template>
                <strong v-else>Sprawdź profil wymagań kursu</strong>
              </td>
              <td>
                Ostatnia obecność: {{ row.last_attendance ? date.format(new Date(row.last_attendance)) : 'brak' }}
                <div>{{ row.next_lesson ? 'Następna jazda: ' + date.format(new Date(row.next_lesson)) : 'Brak zaplanowanej jazdy' }}</div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="report.meta.last_page > 1">
        <button
          type="button"
          :disabled="report.meta.page === 1"
          @click="load(report.meta.page - 1)"
        >
          Poprzednia
        </button>
        <button
          type="button"
          :disabled="report.meta.page === report.meta.last_page"
          @click="load(report.meta.page + 1)"
        >
          Następna
        </button>
      </div>
    </template>
  </section>
</template>

<style scoped>
.progress-report { padding: 1rem; margin-bottom: 1rem; }
fieldset { display: flex; flex-wrap: wrap; align-items: end; gap: .75rem; border: 0; padding: 0; }
select { display: block; max-width: 16rem; padding: .5rem; border: 1px solid #aebac8; border-radius: .4rem; }
.report-scroll { overflow-x: auto; }
table { min-width: 850px; }
caption { padding: .75rem; text-align: left; }
td { vertical-align: top; white-space: normal; }
td > div { margin-top: .4rem; }
</style>
