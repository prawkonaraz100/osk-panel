<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import TrainingSessionDrawer from './TrainingSessionDrawer.vue'
import GroupTheoryAttendancePanel from './GroupTheoryAttendancePanel.vue'
import { zonedInstant } from './warsawTime'

type CourseOption = {
  id: string
  driving_category_code: string
  training_type: 'basic' | 'supplementary'
  cancelled_at: string | null
  training_stage: string
  lead_instructor_id: string
  location_id: string | null
}
type Instructor = { id: string; first_name: string; last_name: string }
type Location = { id: string; name: string }
type TheorySession = {
  id: string
  session_type: string
  starts_at: string
  ends_at: string
  duration_minutes: number
  status: string
}

const props = defineProps<{ courses: CourseOption[]; archived: boolean; instructors: Instructor[]; locations: Location[] }>()
const courseId = ref('')
const sessions = ref<TheorySession[]>([])
const selected = ref<TheorySession | null>(null)
const loading = ref(false)
const error = ref('')
const loadedCourseId = ref('')
const planning = ref(false)
const planningBusy = ref(false)
const planningBlocked = ref(false)
const planError = ref('')
const notice = ref('')
const form = ref({ instructor_id: '', location_id: '', starts_at: '', ends_at: '' })
const organizationTimezone = ref('UTC')
const timezoneReady = ref(false)
const selectedCourse = computed(() => props.courses.find(course => course.id === courseId.value))
const readOnly = computed(() => props.archived || Boolean(selectedCourse.value?.cancelled_at) || selectedCourse.value?.training_stage === 'training_completed')
const canPlan = computed(() => Boolean(selectedCourse.value) && !readOnly.value && !loading.value && !error.value && loadedCourseId.value === courseId.value && timezoneReady.value && !planningBlocked.value && !planningBusy.value && !selected.value && props.instructors.length > 0)
let requestVersion = 0

onMounted(async () => {
  try {
    const { data } = await api<{ timezone: string; as_of: string }>('/api/v1/calendar/context')
    new Intl.DateTimeFormat('en', { timeZone: data.timezone }).format(new Date(data.as_of))
    organizationTimezone.value = data.timezone
    timezoneReady.value = true
  } catch {
    planError.value = 'Nie udało się potwierdzić strefy czasowej szkoły. Planowanie pozostaje zablokowane.'
    planningBlocked.value = true
  }
})

watch(() => props.courses, courses => {
  if (!courses.some(course => course.id === courseId.value)) {
    courseId.value = courses.find(course => !course.cancelled_at)?.id ?? courses[0]?.id ?? ''
  }
}, { immediate: true })

watch(courseId, () => {
  selected.value = null
  planning.value = false
  planningBlocked.value = false
  planError.value = ''
  notice.value = ''
  void refresh()
}, { immediate: true })

async function refresh(): Promise<void> {
  if (planningBusy.value) return
  const request = ++requestVersion
  const id = courseId.value
  planning.value = false
  planningBlocked.value = true
  planError.value = ''
  loadedCourseId.value = ''
  sessions.value = []
  error.value = ''
  loading.value = Boolean(id)
  if (!id) return

  try {
    const result = await api<TheorySession[]>('/api/v1/course-enrollments/' + encodeURIComponent(id) + '/training-sessions')
    if (request === requestVersion) {
      sessions.value = result.data.filter(item => item.session_type === 'theory')
      loadedCourseId.value = id
      planningBlocked.value = false
    }
  } catch (caught: unknown) {
    if (request !== requestVersion) return
    error.value = caught instanceof ApiError && (caught.status === 403 || caught.status === 404)
      ? 'Brak dostępu do sesji tego kursu.'
      : 'Nie udało się odczytać sesji teorii.'
  } finally {
    if (request === requestVersion) loading.value = false
  }
}

function beginPlan(): void {
  if (!canPlan.value) return
  const course = selectedCourse.value
  form.value = {
    instructor_id: props.instructors.some(item => item.id === course?.lead_instructor_id) ? course?.lead_instructor_id ?? '' : '',
    location_id: props.locations.some(item => item.id === course?.location_id) ? course?.location_id ?? '' : '',
    starts_at: '',
    ends_at: '',
  }
  planError.value = ''
  notice.value = ''
  planning.value = true
}

async function savePlan(): Promise<void> {
  if (!planning.value || !canPlan.value) return
  const start = zonedInstant(form.value.starts_at, organizationTimezone.value)
  const end = zonedInstant(form.value.ends_at, organizationTimezone.value)
  if (!start || !end || new Date(end) <= new Date(start)) {
    planError.value = 'Podaj poprawny, jednoznaczny przedział czasu w strefie czasowej szkoły.'
    return
  }
  if (!props.instructors.some(item => item.id === form.value.instructor_id)
    || (form.value.location_id && !props.locations.some(item => item.id === form.value.location_id))) {
    planError.value = 'Wybierz dostępnego instruktora i lokalizację.'
    return
  }

  const id = courseId.value
  planningBusy.value = true
  planError.value = ''
  notice.value = ''
  let succeeded = false
  try {
    await api<TheorySession>('/api/v1/course-enrollments/' + encodeURIComponent(id) + '/training-sessions', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({
        session_type: 'theory', starts_at: start, ends_at: end,
        instructor_id: form.value.instructor_id, location_id: form.value.location_id || null,
      }),
    })
    succeeded = true
  } catch (caught: unknown) {
    if (caught instanceof ApiError && caught.code === 'CALENDAR_RESOURCE_CONFLICT') {
      planError.value = 'Kolizja zasobów. Sesja nie została zapisana. Wybierz inny termin.'
    } else if (caught instanceof ApiError && caught.status === 422) {
      planError.value = Object.values(caught.fields).flat()[0] ?? caught.message
    } else {
      planningBlocked.value = true
      planError.value = caught instanceof ApiError && (caught.status === 403 || caught.status === 404)
        ? 'Brak dostępu do planowania tej sesji. Odśwież listę.'
        : 'Nie potwierdzono zapisu sesji. Odśwież listę przed kolejną próbą.'
    }
  } finally {
    planningBusy.value = false
  }
  if (succeeded && courseId.value === id) {
    notice.value = 'Sesja teorii została zaplanowana.'
    await refresh()
  }
}

function dateTime(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: organizationTimezone.value }).format(new Date(value))
}

function statusLabel(status: string): string {
  if (status === 'planned') return 'Zaplanowana'
  if (status === 'completed') return 'Zakończona'
  if (status === 'cancelled') return 'Anulowana'
  return status
}
</script>

<template>
  <section
    class="detail-card"
    data-testid="theory-sessions-panel"
  >
    <div class="card-heading">
      <div>
        <span class="section-kicker">Szkolenie teoretyczne</span>
        <h2>Sesje teorii</h2>
      </div>
      <button
        type="button"
        class="button ghost"
        :disabled="loading || planningBusy || !courseId"
        @click="refresh"
      >
        Odśwież listę
      </button>
    </div>
    <p v-if="!courses.length">
      Brak przypisanego kursu.
    </p>
    <template v-else>
      <label class="course-picker">
        Kurs
        <select
          v-model="courseId"
          :disabled="planningBusy || Boolean(selected)"
        >
          <option
            v-for="course in courses"
            :key="course.id"
            :value="course.id"
          >
            {{ course.driving_category_code }} · {{ course.training_type === 'basic' ? 'Podstawowe' : 'Uzupełniające' }}{{ course.cancelled_at ? ' · Anulowany' : '' }}
          </option>
        </select>
      </label>
      <GroupTheoryAttendancePanel
        :courses="courses"
        :instructors="instructors"
        :archived="archived"
        :organization-timezone="organizationTimezone"
        :timezone-ready="timezoneReady"
      />
      <p
        v-if="notice"
        role="status"
        class="flash success"
      >
        {{ notice }}
      </p>
      <button
        v-if="!readOnly"
        type="button"
        class="button primary"
        :disabled="!canPlan || planning"
        @click="beginPlan"
      >
        Zaplanuj sesję teorii
      </button>
      <p v-if="!readOnly && !instructors.length">
        Brak dostępnego instruktora w Twoim zakresie.
      </p>
      <form
        v-if="planning"
        class="theory-plan"
        data-testid="theory-plan"
        @submit.prevent="savePlan"
      >
        <fieldset :disabled="!canPlan">
          <legend>Indywidualna sesja · czas lokalny szkoły ({{ organizationTimezone }})</legend>
          <label>
            Instruktor sesji
            <select
              v-model="form.instructor_id"
              required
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
          <label>
            Lokalizacja sesji
            <select v-model="form.location_id">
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
          <label>
            Początek sesji
            <input
              v-model="form.starts_at"
              type="datetime-local"
              required
            >
          </label>
          <label>
            Koniec sesji
            <input
              v-model="form.ends_at"
              type="datetime-local"
              required
            >
          </label>
          <button
            type="submit"
            class="button primary"
          >
            Zapisz sesję
          </button>
        </fieldset>
        <p
          v-if="planError"
          role="alert"
          class="flash error"
        >
          {{ planError }}
        </p>
        <button
          type="button"
          class="button ghost"
          :disabled="planningBusy"
          @click="planning = false"
        >
          Zamknij formularz
        </button>
      </form>
      <p v-if="loading">
        Wczytywanie sesji teorii…
      </p>
      <p
        v-else-if="error"
        role="alert"
        class="flash error"
      >
        {{ error }}
      </p>
      <p v-else-if="!sessions.length">
        Brak sesji teorii dla tego kursu.
      </p>
      <div
        v-else
        class="theory-session-list"
      >
        <article
          v-for="item in sessions"
          :key="item.id"
          class="theory-session-row"
          data-testid="theory-session-row"
        >
          <div>
            <strong>{{ dateTime(item.starts_at) }} – {{ dateTime(item.ends_at) }}</strong>
            <span>{{ item.duration_minutes }} min · {{ statusLabel(item.status) }}</span>
          </div>
          <button
            type="button"
            class="button ghost"
            :disabled="planningBusy || planning"
            @click="selected = item"
          >
            Szczegóły
          </button>
        </article>
      </div>
    </template>
    <TrainingSessionDrawer
      v-if="selected"
      :key="selected.id"
      :organization-timezone="organizationTimezone"
      :session-id="selected.id"
      session-type="theory"
      title="Sesja teorii"
      details="Potwierdzenie obecności i ewidencja czasu szkolenia."
      :read-only="readOnly"
      @close="selected = null"
      @changed="refresh"
    />
  </section>
</template>

<style scoped>
.course-picker { display: flex; flex-direction: column; gap: 6px; max-width: 360px; margin: 16px 0; }
.theory-session-list { display: grid; gap: 8px; }
.theory-session-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 0; border-top: 1px solid #e5e7eb; }
.theory-session-row div { display: grid; gap: 4px; }
.theory-session-row span { color: #4b5563; font-size: 13px; }
.theory-plan { padding: 14px; margin: 12px 0; border: 1px solid #dfe3e8; border-radius: 6px; }
.theory-plan fieldset { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; border: 0; padding: 8px 0; }
.theory-plan label { display: grid; gap: 4px; font-size: 13px; font-weight: 600; }
.theory-plan input, .theory-plan select { padding: 8px; max-width: 100%; }
@media (max-width: 640px) { .theory-plan fieldset { display: grid; } }
</style>
