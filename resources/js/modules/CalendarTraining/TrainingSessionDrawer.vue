<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type Session = {
  id: string
  course_enrollment_id: string
  session_type: string
  starts_at: string
  ends_at: string
  duration_minutes: number
  status: string
  version: number
  instructor_id?: string | null
  vehicle_id?: string | null
  location_id?: string | null
}
type Attendance = { status: 'present' | 'absent'; session_version: number }
type TrainingMinutes = { practical_minutes: number; theory_minutes: number }
type Hours = { current_osk: TrainingMinutes; totals: TrainingMinutes }

const props = defineProps<{
  organizationTimezone: string
  sessionId: string
  title: string
  details: string
  sessionType?: 'theory' | 'practical'
  readOnly?: boolean
  editable?: boolean
}>()
const emit = defineEmits<{ close: []; changed: []; edit: []; 'schedule-next': []; 'fill-waitlist': [value: { studentId: string; courseId: string; instructorId: string; vehicleId: string; locationId: string; startsAt: string; endsAt: string }] }>()
const session = ref<Session | null>(null)
const hours = ref<Hours | null>(null)
const etag = ref<string | null>(null)
const selectedAttendance = ref<'' | 'present' | 'absent'>('')
const verifiedAttendance = ref<Attendance | null>(null)
const completionKey = ref<string | null>(null)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const hoursError = ref('')
const waitlistCandidates = ref<Array<{ waitlist_entry_id: string; student_id: string; course_enrollment_id: string; first_name: string; last_name: string; position: number }>>([])
const waitlistLoading = ref(false)
const waitlistError = ref('')
const path = '/api/v1/training-sessions/' + encodeURIComponent(props.sessionId)
const isTheory = computed(() => (session.value?.session_type ?? props.sessionType) === 'theory')

function describeError(caught: unknown): string {
  if (caught instanceof ApiError) {
    if (caught.status === 403 || caught.status === 404) return 'Brak dostępu do tej operacji lub sesja jest niedostępna.'
    if (caught.status === 409 || caught.status === 428) {
      return isTheory.value
        ? 'Stan sesji teorii uległ zmianie. Odśwież szczegóły i ponownie zweryfikuj obecność.'
        : 'Stan jazdy uległ zmianie. Odśwież szczegóły i ponownie zweryfikuj obecność.'
    }
    return Object.values(caught.fields).flat()[0] ?? caught.message
  }
  return 'Nie udało się potwierdzić wyniku. Odśwież szczegóły przed ponowieniem.'
}

async function loadHours(courseId: string): Promise<void> {
  hours.value = null
  hoursError.value = ''
  try {
    hours.value = (await api<Hours>('/api/v1/course-enrollments/' + encodeURIComponent(courseId) + '/training-hours')).data
  } catch {
    hoursError.value = 'Nie udało się odczytać godzin szkolenia.'
  }
}

async function loadWaitlistCandidates(): Promise<void> {
  if (busy.value || !session.value || session.value.status !== 'cancelled' || isTheory.value) return
  waitlistLoading.value = true
  waitlistError.value = ''
  waitlistCandidates.value = []
  try {
    const result = await api<{ data: typeof waitlistCandidates.value }>('/api/v1/calendar/waitlist/cancelled-lessons/' + encodeURIComponent(props.sessionId) + '/candidates')
    waitlistCandidates.value = result.data.data
    if (waitlistCandidates.value.length === 0) waitlistError.value = 'Brak pasujących kursantów w kolejce oczekujących.'
  } catch (caught) {
    waitlistError.value = caught instanceof ApiError ? caught.message : 'Nie udało się sprawdzić kolejki dla zwolnionego terminu.'
  } finally {
    waitlistLoading.value = false
  }
}


async function offerWaitlistCandidate(candidate: typeof waitlistCandidates.value[number]): Promise<void> {
  if (busy.value || !session.value || session.value.status !== 'cancelled') return
  busy.value = true
  waitlistError.value = ''
  try {
    const result = await api<{ offer: { id: string; expires_at: string } }>(
      '/api/v1/calendar/waitlist/cancelled-lessons/' + encodeURIComponent(props.sessionId) + '/offers',
      { method: 'POST', idempotent: true, body: JSON.stringify({ waitlist_entry_id: candidate.waitlist_entry_id }) },
    )
    notice.value = 'Oferta została zapisana i wygasa ' + dateTime(result.data.offer.expires_at) + '. Akceptacja wymaga osobnego potwierdzenia biura.'
    waitlistCandidates.value = waitlistCandidates.value.filter(item => item.waitlist_entry_id !== candidate.waitlist_entry_id)
  } catch (caught) {
    waitlistError.value = caught instanceof ApiError ? caught.message : 'Nie udało się utworzyć oferty zwolnionej jazdy.'
  } finally {
    busy.value = false
  }
}

function chooseWaitlistCandidate(candidate: typeof waitlistCandidates.value[number]): void {
  if (!session.value || session.value.status !== 'cancelled') return
  emit('fill-waitlist', {
    studentId: candidate.student_id,
    courseId: candidate.course_enrollment_id,
    instructorId: session.value.instructor_id ?? '',
    vehicleId: session.value.vehicle_id ?? '',
    locationId: session.value.location_id ?? '',
    startsAt: session.value.starts_at,
    endsAt: session.value.ends_at,
  })
}

async function refresh(): Promise<void> {
  if (busy.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  session.value = null
  etag.value = null
  hours.value = null
  hoursError.value = ''
  verifiedAttendance.value = null
  selectedAttendance.value = ''
  completionKey.value = null
  try {
    const result = await api<Session>(path)
    session.value = result.data
    etag.value = result.etag
    await loadHours(result.data.course_enrollment_id)
  } catch (caught) {
    error.value = describeError(caught)
  } finally {
    busy.value = false
  }
}

async function confirmAttendance(): Promise<void> {
  if (props.readOnly || busy.value || !session.value || session.value.status !== 'planned' || !etag.value || !selectedAttendance.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  verifiedAttendance.value = null
  completionKey.value = null
  try {
    const result = await api<Attendance>(path + '/attendance', {
      method: 'PUT',
      headers: { 'If-Match': etag.value },
      body: JSON.stringify({ status: selectedAttendance.value }),
    })
    etag.value = result.etag
    session.value = { ...session.value, version: result.data.session_version }
    verifiedAttendance.value = result.data
    completionKey.value = globalThis.crypto.randomUUID()
    notice.value = 'Obecność została potwierdzona.'
    emit('changed')
  } catch (caught) {
    etag.value = null
    error.value = describeError(caught)
  } finally {
    busy.value = false
  }
}

function changeAttendance(): void {
  verifiedAttendance.value = null
  completionKey.value = null
  notice.value = ''
}

async function complete(): Promise<void> {
  if (props.readOnly || busy.value || !session.value || session.value.status !== 'planned' || !etag.value || !verifiedAttendance.value || !completionKey.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const result = await api<Session>(path + '/complete', {
      method: 'POST',
      headers: { 'If-Match': etag.value, 'Idempotency-Key': completionKey.value },
      body: JSON.stringify({}),
    })
    session.value = result.data
    etag.value = result.etag
    verifiedAttendance.value = null
    completionKey.value = null
    notice.value = isTheory.value ? 'Sesja teorii została zakończona.' : 'Jazda została zakończona.'
    emit('changed')
    await loadHours(result.data.course_enrollment_id)
  } catch (caught) {
    if (caught instanceof ApiError && caught.status < 500) {
      etag.value = null
      verifiedAttendance.value = null
      completionKey.value = null
    }
    error.value = describeError(caught)
  } finally {
    busy.value = false
  }
}

function dateTime(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: props.organizationTimezone }).format(new Date(value))
}

function statusLabel(status: string): string {
  if (status === 'planned') return 'Zaplanowana'
  if (status === 'completed') return 'Zakończona'
  if (status === 'cancelled') return 'Anulowana'
  return status
}

onMounted(async () => { await refresh(); await loadWaitlistCandidates() })
</script>

<template>
  <div
    class="session-backdrop"
    @click.self="!busy && emit('close')"
  >
    <section
      class="session-drawer"
      role="dialog"
      aria-modal="true"
      aria-labelledby="session-drawer-title"
    >
      <header class="session-header">
        <div>
          <span class="kicker">{{ isTheory ? 'Szkolenie teoretyczne' : 'Szkolenie praktyczne' }}</span>
          <h2 id="session-drawer-title">
            {{ title }}
          </h2>
          <p>{{ details }}</p>
        </div>
        <button
          v-if="editable && !isTheory && session?.status === 'planned'"
          type="button"
          class="secondary"
          :disabled="busy"
          @click="emit('edit')"
        >
          Edytuj / przesuń jazdę
        </button>
        <button
          v-if="!isTheory && (session?.status === 'completed' || session?.status === 'cancelled')"
          type="button"
          class="secondary"
          :disabled="busy"
          @click="emit('schedule-next')"
        >
          Umów kolejną jazdę
        </button>
        <button
          v-if="!isTheory && session?.status === 'cancelled'"
          type="button"
          class="secondary"
          :disabled="busy || waitlistLoading"
          @click="loadWaitlistCandidates"
        >
          {{ waitlistLoading ? 'Sprawdzanie kolejki…' : 'Wypełnij zwolniony termin z kolejki' }}
        </button>
        <button
          type="button"
          class="secondary"
          :disabled="busy"
          :aria-label="isTheory ? 'Zamknij szczegóły sesji teorii' : 'Zamknij szczegóły jazdy'"
          @click="emit('close')"
        >
          ×
        </button>
      </header>
      <section
        v-if="!isTheory && session?.status === 'cancelled'"
        class="waitlist-vacancy"
        data-testid="cancelled-slot-waitlist"
      >
        <h3>Kandydaci z kolejki oczekujących</h3>
        <p>
          Możesz utworzyć 30-minutową ofertę albo otworzyć edytor. Akceptacja oferty tworzy jazdę dopiero po osobnym potwierdzeniu biura.
        </p>
        <p
          v-if="waitlistLoading"
          role="status"
        >
          Sprawdzanie zgodności kursów i terminu…
        </p>
        <p
          v-if="waitlistError"
          role="status"
        >
          {{ waitlistError }}
        </p>
        <ul v-if="waitlistCandidates.length">
          <li
            v-for="candidate in waitlistCandidates"
            :key="candidate.waitlist_entry_id"
          >
            <span>{{ candidate.position }}. {{ candidate.first_name }} {{ candidate.last_name }}</span>
            <button
              type="button"
              class="secondary"
              :disabled="busy"
              @click="offerWaitlistCandidate(candidate)"
            >
              Przedstaw ofertę na 30 minut
            </button>
            <button
              type="button"
              class="secondary"
              :disabled="busy"
              @click="chooseWaitlistCandidate(candidate)"
            >
              Wybierz i otwórz edytor
            </button>
          </li>
        </ul>
      </section>
      <p
        v-if="error"
        role="alert"
        class="error"
      >
        {{ error }}
      </p>
      <p
        v-if="notice"
        role="status"
        class="notice"
      >
        {{ notice }}
      </p>
      <p v-if="busy && !session">
        Wczytywanie szczegółów…
      </p>
      <template v-if="session">
        <dl class="facts">
          <div>
            <dt>{{ isTheory ? 'Status sesji' : 'Status jazdy' }}</dt>
            <dd data-testid="training-session-status">
              {{ statusLabel(session.status) }}
            </dd>
          </div>
          <div>
            <dt>Rozpoczęcie</dt>
            <dd>{{ dateTime(session.starts_at) }}</dd>
          </div>
          <div>
            <dt>Zakończenie</dt>
            <dd>{{ dateTime(session.ends_at) }}</dd>
          </div>
          <div>
            <dt>{{ isTheory ? 'Czas sesji' : 'Czas jazdy' }}</dt>
            <dd data-testid="training-session-duration">
              {{ session.duration_minutes }} min
            </dd>
          </div>
        </dl>
        <section class="hours">
          <h3>{{ isTheory ? 'Godziny teoretyczne kursu' : 'Godziny praktyczne kursu' }}</h3>
          <dl
            v-if="hours"
            class="facts"
          >
            <div>
              <dt>Zaliczone w tym OSK</dt>
              <dd :data-testid="isTheory ? 'current-theory-minutes' : 'current-practical-minutes'">
                {{ isTheory ? hours.current_osk.theory_minutes : hours.current_osk.practical_minutes }} min
              </dd>
            </div>
            <div>
              <dt>Łącznie z uznanym szkoleniem</dt>
              <dd>{{ isTheory ? hours.totals.theory_minutes : hours.totals.practical_minutes }} min</dd>
            </div>
          </dl>
          <p v-else>
            {{ hoursError || 'Wczytywanie godzin…' }}
          </p>
        </section>
        <section
          v-if="!readOnly && session.status === 'planned' && etag"
          class="attendance"
        >
          <h3>Potwierdzenie obecności</h3>
          <p>Wybierz rzeczywistą obecność kursanta. Wcześniejszy stan obecności nie jest dostępny w odczycie sesji.</p>
          <fieldset :disabled="busy">
            <legend>Obecność kursanta</legend>
            <label>
              <input
                v-model="selectedAttendance"
                type="radio"
                value="present"
                @change="changeAttendance"
              > Obecny
            </label>
            <label>
              <input
                v-model="selectedAttendance"
                type="radio"
                value="absent"
                @change="changeAttendance"
              > Nieobecny
            </label>
          </fieldset>
          <button
            type="button"
            class="secondary"
            :disabled="busy || !selectedAttendance"
            @click="confirmAttendance"
          >
            Potwierdź obecność
          </button>
          <p v-if="verifiedAttendance">
            Potwierdzono: {{ verifiedAttendance.status === 'present' ? 'obecny' : 'nieobecny' }}.
            Zakończenie jest operacją formalną. Nieobecność nie zalicza czasu.
          </p>
          <button
            type="button"
            class="primary"
            :disabled="busy || !verifiedAttendance"
            @click="complete"
          >
            {{ isTheory ? 'Zakończ sesję teorii' : 'Zakończ jazdę' }}
          </button>
        </section>
      </template>
      <footer>
        <button
          type="button"
          class="secondary"
          :disabled="busy"
          @click="refresh"
        >
          Odśwież szczegóły
        </button>
        <button
          type="button"
          class="secondary"
          :disabled="busy"
          @click="emit('close')"
        >
          Zamknij
        </button>
      </footer>
    </section>
  </div>
</template>

<style scoped>
.session-backdrop { position: fixed; inset: 0; z-index: 40; display: flex; justify-content: flex-end; background: #11182766; }
.session-drawer { width: min(100%, 520px); height: 100%; overflow-y: auto; padding: 24px; background: #fff; color: #1f2937; box-shadow: -8px 0 24px #11182720; }
.session-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
h2 { margin: 6px 0; font-size: 24px; }
h3 { font-size: 16px; margin: 0 0 12px; }
p { margin: 8px 0; color: #4b5563; font-size: 14px; }
.kicker { font-size: 12px; color: #6b7280; }
.facts { display: grid; gap: 10px; margin: 16px 0; }
.facts div { display: flex; justify-content: space-between; gap: 12px; }
dt { color: #6b7280; }
dd { margin: 0; font-weight: 600; text-align: right; }
.hours, .attendance { margin: 20px 0; padding: 16px; border: 1px solid #e5e7eb; border-radius: 8px; }
fieldset { display: grid; gap: 8px; margin: 12px 0; border: 0; padding: 0; }
legend { font-size: 14px; font-weight: 600; margin-bottom: 8px; }
button { padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 7px; cursor: pointer; font-weight: 600; }
.secondary { background: white; color: #374151; }
.primary { display: block; margin-top: 12px; background: #efc54f; color: #292211; border-color: #efc54f; }
button:disabled { opacity: .5; cursor: not-allowed; }
.error { color: #991b1b; padding: 10px; background: #fef2f2; }
.notice { color: #166534; padding: 10px; background: #f0fdf4; }
footer { display: flex; flex-wrap: wrap; gap: 8px; }
</style>
