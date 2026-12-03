<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import TrainingSessionDrawer from './TrainingSessionDrawer.vue'

type CourseOption = {
  id: string
  driving_category_code: string
  training_type: 'basic' | 'supplementary'
  cancelled_at: string | null
}
type TheorySession = {
  id: string
  session_type: string
  starts_at: string
  ends_at: string
  duration_minutes: number
  status: string
}

const props = defineProps<{ courses: CourseOption[]; archived: boolean }>()
const courseId = ref('')
const sessions = ref<TheorySession[]>([])
const selected = ref<TheorySession | null>(null)
const loading = ref(false)
const error = ref('')
const selectedCourse = computed(() => props.courses.find(course => course.id === courseId.value))
const readOnly = computed(() => props.archived || Boolean(selectedCourse.value?.cancelled_at))
let requestVersion = 0

watch(() => props.courses, courses => {
  if (!courses.some(course => course.id === courseId.value)) {
    courseId.value = courses.find(course => !course.cancelled_at)?.id ?? courses[0]?.id ?? ''
  }
}, { immediate: true })

watch(courseId, () => {
  selected.value = null
  void refresh()
}, { immediate: true })

async function refresh(): Promise<void> {
  const request = ++requestVersion
  const id = courseId.value
  sessions.value = []
  error.value = ''
  loading.value = Boolean(id)
  if (!id) return

  try {
    const result = await api<TheorySession[]>('/api/v1/course-enrollments/' + encodeURIComponent(id) + '/training-sessions')
    if (request === requestVersion) sessions.value = result.data.filter(item => item.session_type === 'theory')
  } catch (caught: unknown) {
    if (request !== requestVersion) return
    error.value = caught instanceof ApiError && (caught.status === 403 || caught.status === 404)
      ? 'Brak dostępu do sesji tego kursu.'
      : 'Nie udało się odczytać sesji teorii.'
  } finally {
    if (request === requestVersion) loading.value = false
  }
}

function dateTime(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Warsaw' }).format(new Date(value))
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
        :disabled="loading || !courseId"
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
        <select v-model="courseId">
          <option
            v-for="course in courses"
            :key="course.id"
            :value="course.id"
          >
            {{ course.driving_category_code }} · {{ course.training_type === 'basic' ? 'Podstawowe' : 'Uzupełniające' }}{{ course.cancelled_at ? ' · Anulowany' : '' }}
          </option>
        </select>
      </label>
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
</style>
