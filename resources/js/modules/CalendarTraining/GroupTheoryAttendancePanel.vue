<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { zonedInstant } from './warsawTime'

type CourseOption = { id: string; driving_category_code: string; training_type: 'basic' | 'supplementary'; training_stage: string; student_first_name: string; student_last_name: string }
type Instructor = { id: string; first_name: string; last_name: string }
type Participant = { id: string; course_enrollment_id: string; student_id: string; student_first_name: string; student_last_name: string; attendance_status: 'pending' | 'present' | 'absent' | 'excused'; credited_minutes: number; version: number }
type History = { id: string; participant_id: string; event_type: string; previous_status: string | null; new_status: string; previous_minutes: number | null; new_minutes: number; reason: string; created_at: string }
type GroupSession = { id: string; starts_at: string; ends_at: string; duration_minutes: number; status: string; version: number; participants: Participant[]; attendance_history: History[] }
type GroupListItem = { id: string; starts_at: string; ends_at: string; duration_minutes: number; status: string; version: number; participant_count: number }
type Debt = { course_enrollment_id: string; student_id: string; required_minutes: number; credited_minutes: number; outstanding_minutes: number }

const props = defineProps<{ instructors: Instructor[]; archived: boolean; organizationTimezone: string; timezoneReady: boolean }>()
const visible = ref(false)
const sessions = ref<GroupListItem[]>([])
const eligibleCourses = ref<CourseOption[]>([])
const selected = ref<GroupSession | null>(null)
const debt = ref<Debt[]>([])
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const creating = ref(false)
const courseIds = ref<string[]>([])
const form = ref({ instructor_id: '', starts_at: '', ends_at: '' })
const correction = ref({ participant_id: '', status: 'absent' as 'present' | 'absent' | 'excused', reason: '' })
const canCreate = computed(() => props.timezoneReady && !props.archived && eligibleCourses.value.length > 0 && props.instructors.length > 0)

function describe(caught: unknown): string {
  if (caught instanceof ApiError && (caught.status === 403 || caught.status === 404)) return 'Brak uprawnień do obecności grupowej lub funkcja nie jest dostępna dla tej szkoły.'
  if (caught instanceof ApiError && caught.status === 422) return Object.values(caught.fields).flat()[0] ?? caught.message
  return 'Nie udało się wykonać operacji obecności grupowej.'
}

async function refresh(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    eligibleCourses.value = (await api<CourseOption[]>('/api/v1/group-training-attendance/courses')).data
    sessions.value = (await api<GroupListItem[]>('/api/v1/group-training-sessions')).data
    debt.value = (await api<Debt[]>('/api/v1/group-training-attendance/debt')).data
    visible.value = true
  } catch (caught) {
    if (caught instanceof ApiError && (caught.status === 403 || caught.status === 404)) {
      visible.value = false
      return
    }
    error.value = describe(caught)
  } finally {
    loading.value = false
  }
}

async function open(id: string): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    selected.value = (await api<GroupSession>('/api/v1/group-training-sessions/' + encodeURIComponent(id))).data
  } catch (caught) {
    error.value = describe(caught)
  } finally {
    busy.value = false
  }
}

async function create(): Promise<void> {
  if (!canCreate.value || busy.value || courseIds.value.length === 0 || !form.value.instructor_id || !form.value.starts_at || !form.value.ends_at) return
  const startsAt = zonedInstant(form.value.starts_at, props.organizationTimezone)
  const endsAt = zonedInstant(form.value.ends_at, props.organizationTimezone)
  if (!startsAt || !endsAt || new Date(endsAt) <= new Date(startsAt)) {
    error.value = 'Podaj poprawny przedział czasu w strefie czasowej szkoły.'
    return
  }
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const result = await api<GroupSession>('/api/v1/group-training-sessions', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({
        starts_at: startsAt,
        ends_at: endsAt,
        instructor_id: form.value.instructor_id,
        course_enrollment_ids: courseIds.value,
      }),
    })
    selected.value = result.data
    creating.value = false
    notice.value = 'Utworzono wspólną sesję teorii.'
    await refresh()
  } catch (caught) {
    error.value = describe(caught)
  } finally {
    busy.value = false
  }
}

async function mark(participant: Participant, status: 'present' | 'absent' | 'excused'): Promise<void> {
  if (!selected.value || busy.value || selected.value.status !== 'planned') return
  busy.value = true
  error.value = ''
  try {
    selected.value = (await api<GroupSession>(
      '/api/v1/group-training-sessions/' + selected.value.id + '/participants/' + participant.id + '/attendance',
      { method: 'PUT', idempotent: true, body: JSON.stringify({ status }) },
    )).data
  } catch (caught) {
    error.value = describe(caught)
  } finally {
    busy.value = false
  }
}

async function markAllPresent(): Promise<void> {
  if (!selected.value || busy.value || selected.value.status !== 'planned') return
  busy.value = true
  error.value = ''
  try {
    for (const participant of selected.value.participants.filter(item => item.attendance_status === 'pending')) {
      selected.value = (await api<GroupSession>(
        '/api/v1/group-training-sessions/' + selected.value.id + '/participants/' + participant.id + '/attendance',
        { method: 'PUT', idempotent: true, body: JSON.stringify({ status: 'present' }) },
      )).data
    }
    notice.value = 'Oznaczono obecnych kursantów. Sprawdź listę przed zakończeniem sesji.'
  } catch (caught) {
    error.value = describe(caught)
  } finally {
    busy.value = false
  }
}

async function complete(): Promise<void> {
  if (!selected.value || busy.value || selected.value.status !== 'planned') return
  busy.value = true
  error.value = ''
  try {
    selected.value = (await api<GroupSession>(
      '/api/v1/group-training-sessions/' + selected.value.id + '/complete',
      { method: 'POST', idempotent: true, body: JSON.stringify({}) },
    )).data
    notice.value = 'Zakończono sesję i rozliczono obecnych kursantów.'
    await refresh()
  } catch (caught) {
    error.value = describe(caught)
  } finally {
    busy.value = false
  }
}

async function correct(): Promise<void> {
  if (!selected.value || busy.value || !correction.value.participant_id || correction.value.reason.trim().length < 3) return
  busy.value = true
  error.value = ''
  try {
    selected.value = (await api<GroupSession>(
      '/api/v1/group-training-sessions/' + selected.value.id + '/participants/' + correction.value.participant_id + '/attendance-corrections',
      { method: 'POST', idempotent: true, body: JSON.stringify({ status: correction.value.status, reason: correction.value.reason.trim() }) },
    )).data
    correction.value.reason = ''
    notice.value = 'Zapisano korektę z historią audytową.'
    await refresh()
  } catch (caught) {
    error.value = describe(caught)
  } finally {
    busy.value = false
  }
}

function dateTime(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: props.organizationTimezone }).format(new Date(value))
}

function label(status: string): string {
  return ({ planned: 'Zaplanowana', completed: 'Zakończona', cancelled: 'Anulowana', pending: 'Nieoznaczona', present: 'Obecny', absent: 'Nieobecny', excused: 'Usprawiedliwiony' } as Record<string, string>)[status] ?? status
}

onMounted(refresh)
</script>

<template>
  <section
    v-if="visible"
    class="group-attendance"
    data-testid="group-theory-attendance"
  >
    <div class="group-heading">
      <div>
        <span class="section-kicker">Teoria</span>
        <h3>Obecność grupowa</h3>
      </div>
      <button
        type="button"
        class="button ghost"
        :disabled="loading || busy"
        @click="refresh"
      >
        Odśwież
      </button>
    </div>
    <p
      v-if="notice"
      role="status"
      class="flash success"
    >
      {{ notice }}
    </p>
    <p
      v-if="error"
      role="alert"
      class="flash error"
    >
      {{ error }}
    </p>
    <button
      v-if="canCreate && !creating && !selected"
      type="button"
      class="button primary"
      :disabled="busy"
      @click="creating = true"
    >
      Utwórz sesję grupową
    </button>
    <form
      v-if="creating"
      class="group-form"
      @submit.prevent="create"
    >
      <fieldset :disabled="busy">
        <legend>Kursanci uczestniczący w jednej sesji</legend>
        <label
          v-for="course in eligibleCourses"
          :key="course.id"
          class="course-option"
        >
          <input
            v-model="courseIds"
            type="checkbox"
            :value="course.id"
          >
          {{ course.student_first_name }} {{ course.student_last_name }} · {{ course.driving_category_code }} · {{ course.training_type === 'basic' ? 'Podstawowy' : 'Uzupełniający' }} · {{ course.id.slice(0, 8) }}
        </label>
        <label>
          Instruktor
          <select
            v-model="form.instructor_id"
            required
          >
            <option value="">Wybierz instruktora</option>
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
          Początek
          <input
            v-model="form.starts_at"
            type="datetime-local"
            required
          >
        </label>
        <label>
          Koniec
          <input
            v-model="form.ends_at"
            type="datetime-local"
            required
          >
        </label>
        <button
          class="button primary"
          type="submit"
        >
          Zapisz sesję
        </button>
        <button
          class="button ghost"
          type="button"
          @click="creating = false"
        >
          Anuluj
        </button>
      </fieldset>
    </form>
    <p v-if="loading">
      Wczytywanie sesji grupowych…
    </p>
    <ul
      v-else-if="!selected && sessions.length"
      class="group-list"
    >
      <li
        v-for="item in sessions"
        :key="item.id"
      >
        <span>{{ dateTime(item.starts_at) }} · {{ item.participant_count }} kursantów · {{ item.duration_minutes }} min · {{ label(item.status) }}</span>
        <button
          type="button"
          class="button ghost"
          :disabled="busy"
          @click="open(item.id)"
        >
          Otwórz
        </button>
      </li>
    </ul>
    <p v-else-if="!selected && !creating">
      Brak sesji grupowych.
    </p>
    <template v-if="selected">
      <div class="group-heading">
        <strong>{{ dateTime(selected.starts_at) }} · {{ selected.duration_minutes }} min · {{ label(selected.status) }}</strong>
        <button
          type="button"
          class="button ghost"
          :disabled="busy"
          @click="selected = null"
        >
          Wróć do listy
        </button>
      </div>
      <button
        v-if="selected.status === 'planned' && selected.participants.some(item => item.attendance_status === 'pending')"
        type="button"
        class="button ghost"
        :disabled="busy"
        @click="markAllPresent"
      >
        Oznacz wszystkich obecnych
      </button>
      <ul class="participant-list">
        <li
          v-for="participant in selected.participants"
          :key="participant.id"
        >
          <span>{{ participant.student_first_name }} {{ participant.student_last_name }} · Kurs {{ participant.course_enrollment_id.slice(0, 8) }} · {{ label(participant.attendance_status) }} · {{ participant.credited_minutes }} min</span>
          <div
            v-if="selected.status === 'planned'"
            class="participant-actions"
          >
            <button
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="mark(participant, 'present')"
            >
              Obecny
            </button>
            <button
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="mark(participant, 'absent')"
            >
              Nieobecny
            </button>
            <button
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="mark(participant, 'excused')"
            >
              Usprawiedliwiony
            </button>
          </div>
        </li>
      </ul>
      <button
        v-if="selected.status === 'planned'"
        type="button"
        class="button primary"
        :disabled="busy || selected.participants.some(item => item.attendance_status === 'pending')"
        @click="complete"
      >
        Zakończ i nalicz minuty
      </button>
      <form
        v-if="selected.status === 'completed'"
        class="group-form"
        @submit.prevent="correct"
      >
        <legend>Korekta obecności (wymaga uzasadnienia)</legend>
        <label>
          Kursant
          <select
            v-model="correction.participant_id"
            required
          >
            <option value="">Wybierz kursanta</option>
            <option
              v-for="item in selected.participants"
              :key="item.id"
              :value="item.id"
            >
              {{ item.course_enrollment_id.slice(0, 8) }}
            </option>
          </select>
        </label>
        <label>
          Status
          <select v-model="correction.status">
            <option value="present">Obecny</option>
            <option value="absent">Nieobecny</option>
            <option value="excused">Usprawiedliwiony</option>
          </select>
        </label>
        <label>
          Uzasadnienie
          <input
            v-model="correction.reason"
            required
            minlength="3"
            maxlength="1000"
          >
        </label>
        <button
          class="button ghost"
          type="submit"
          :disabled="busy"
        >
          Zapisz korektę
        </button>
      </form>
      <details>
        <summary>Historia korekt i obecności ({{ selected.attendance_history.length }})</summary>
        <ol>
          <li
            v-for="event in selected.attendance_history"
            :key="event.id"
          >
            {{ label(event.previous_status ?? 'pending') }} → {{ label(event.new_status) }} · {{ event.reason }} · {{ dateTime(event.created_at) }}
          </li>
        </ol>
      </details>
    </template>
    <div
      v-if="!selected && debt.length"
      class="group-debt"
    >
      <h4>Zaległości minut teorii</h4>
      <ul>
        <li
          v-for="row in debt"
          :key="row.course_enrollment_id"
        >
          Kurs {{ row.course_enrollment_id.slice(0, 8) }} · {{ row.credited_minutes }}/{{ row.required_minutes }} min · zaległość {{ row.outstanding_minutes }} min
        </li>
      </ul>
    </div>
  </section>
</template>
    <div v-if="!selected && debt.length" class="group-debt">
      <h4>Zaległości minut teorii</h4>
      <ul><li v-for="row in debt" :key="row.course_enrollment_id">Kurs {{ row.course_enrollment_id.slice(0, 8) }} · {{ row.credited_minutes }}/{{ row.required_minutes }} min · zaległość {{ row.outstanding_minutes }} min</li></ul>
    </div>
  </section>
</template>

<style scoped>
.group-attendance { display: grid; gap: 12px; margin-top: 18px; padding-top: 16px; border-top: 1px solid #e5e7eb; }
.group-heading, .group-list li, .participant-list li { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
.group-form { padding: 14px; border: 1px solid #dfe3e8; border-radius: 6px; }
.group-form fieldset { display: grid; gap: 10px; border: 0; padding: 0; }
.group-form label { display: grid; gap: 4px; }
.course-option { display: flex !important; align-items: center; }
.group-list, .participant-list { display: grid; gap: 8px; padding: 0; list-style: none; }
.group-list li, .participant-list li { padding: 10px 0; border-top: 1px solid #e5e7eb; }
.participant-actions { display: flex; flex-wrap: wrap; gap: 6px; }
.group-debt { padding: 12px; background: #f8fafc; border-radius: 6px; }
</style>
