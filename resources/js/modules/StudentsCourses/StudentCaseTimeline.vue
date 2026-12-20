<script setup lang="ts">
import { channels, directions, outcomes } from '../SalesCrm/contactLabels'
import { computed, ref } from 'vue'
import { api, ApiError } from '../ResourcesCore/api'

type Entry = {
  id: string
  department: 'sales' | 'finance' | 'courses' | 'training' | 'documents' | 'exams'
  at: string
  type: string
  from: string | null
  to: string | null
  from_state: string | null
  to_state: string | null
  operator_name: string | null
  is_self: boolean
  assignment_from?: string | null
  assignment_to?: string
  contact_channel?: string
  contact_direction?: string
  contact_outcome?: string
  contact_follow_up?: string | null
  document_type?: string
  revision?: number
  session_type?: 'theory' | 'practical'
  duration_minutes?: number
  exam_part?: 'theory' | 'practical'
  attempt_sequence?: number
  exam_passed?: boolean
  exam_score?: number | null
  exam_max_score?: number | null
  operator_id: string | null
  reason: string | null
}
type Timeline = {
  organization_timezone: string
  course_id: string | null
  instructor_id: string | null
  stage: string | null
  state: string | null
  blockers: string[] | null
  documents_visible: boolean
  sales_visible: boolean
  open_charges: number | null
  events: Entry[]
}
const props = defineProps<{
  studentId: string
  courseId?: string
  instructors: Map<string, string>
  stageLabel: (value: string) => string
  archived: boolean
}>()
const timeline = ref<Timeline | null>(null)
const busy = ref(false)
const error = ref('')
const departments = { documents: 'Dokumenty', sales: 'Sprzedaż · historia osoby', courses: 'Kurs', training: 'Szkolenie', finance: 'Finanse', exams: 'Egzaminy wewnętrzne' }
const labels: Record<string, string> = {
  contact_recorded: 'Wpis kontaktu', contact_corrected: 'Kontakt po korekcie',
  session_scheduled: 'Zaplanowano zajęcia', attendance_confirmed: 'Potwierdzenie obecności',
  session_completed: 'Zakończono zajęcia', session_cancelled: 'Anulowano zajęcia',
  exam_attempt_created: 'Utworzono podejście', exam_attempt_started: 'Rozpoczęto egzamin',
  exam_attempt_finished: 'Zakończono egzamin', exam_technical_abort: 'Przerwano technicznie',
  exam_invalidated: 'Unieważniono podejście', exam_result: 'Wynik egzaminu',
  present: 'Obecny', absent: 'Nieobecny',
  training_record_card: 'Karta szkolenia', theory_delivery_journal: 'Dziennik teorii',
  generated: 'Wygenerowano', approved: 'Zatwierdzono', printed: 'Wydrukowano',
  signed_scan_attached: 'Dołączono podpisany skan', electronic_presented: 'Udostępniono elektronicznie',
  new: 'Nowe zapytanie', contacted: 'Po kontakcie', qualified: 'Zakwalifikowany', offer_sent: 'Wysłano ofertę',
  enrolled: 'Zapisany', lost: 'Utracony', status_transitioned: 'Zmiana statusu', assigned: 'Przypisanie',
  task_created: 'Dodanie zadania', task_completed: 'Wykonanie zadania', task_cancelled: 'Anulowanie zadania',
  active: 'Aktywny', created: 'Utworzenie', updated: 'Aktualizacja', cancelled: 'Anulowany',
  restored: 'Przywrócenie', completed: 'Zakończony', interrupted: 'Przerwany', stage_changed: 'Zmiana etapu',
  charged: 'Dodanie należności', open: 'Otwarta', payment: 'Wpłata', recorded: 'Zarejestrowana',
  reversal: 'Cofnięcie wpłaty', reversed: 'Cofnięta', charge_cancelled: 'Anulowanie należności',
}
const steps: Record<string, string> = {
  theory_minutes: 'Uzupełnij godziny teorii',
  practical_minutes: 'Zaplanuj brakujące jazdy',
  theory_exam: 'Sprawdź podejścia i zaplanuj egzamin teoretyczny',
  practical_exam: 'Sprawdź podejścia i zaplanuj egzamin praktyczny',
}
function formatEventDate(value: string): string {
  const timezone = timeline.value?.organization_timezone
  if (!timezone) return 'Czas niedostępny'
  return new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: timezone }).format(new Date(value))
}
function person(value?: string | null): string {
  if (!value) return 'Bez przypisania'
  return value === 'restricted' ? 'Dane niedostępne' : value
}
function label(value: string | null): string {
  return value ? labels[value] ?? props.stageLabel(value) : '—'
}
const next = computed(() => {
  const data = timeline.value
  if (!data) return ''
  if (props.archived) return 'Profil archiwalny'
  if (!data.course_id) return 'Ustal kategorię i dodaj kurs'
  if (data.state !== 'active') return 'Sprawdź dokumentację i historię kursu'
  if (!data.blockers) return 'Zweryfikuj wymagania i dostęp do danych szkolenia'
  return data.blockers.length ? steps[data.blockers[0]] ?? 'Sprawdź wymagania' : 'Zweryfikuj dokumenty przed zakończeniem kursu'
})
async function load(): Promise<void> {
  busy.value = true
  timeline.value = null
  error.value = ''
  const query = new URLSearchParams({ include_case_timeline: 'true' })
  if (props.courseId) query.set('course_id', props.courseId)
  try {
    const { data } = await api<{ id: string; case_timeline: Timeline }>('/api/v1/students/' + props.studentId + '?' + query.toString())
    if (data.id !== props.studentId || data.case_timeline.course_id !== (props.courseId ?? null)) {
      throw new Error('Niezgodny profil sprawy')
    }
    if (typeof data.case_timeline.organization_timezone !== 'string' || !data.case_timeline.organization_timezone.trim()) {
      throw new Error('Brak strefy czasowej organizacji')
    }
    new Intl.DateTimeFormat('pl-PL', { timeZone: data.case_timeline.organization_timezone })
    timeline.value = data.case_timeline
  } catch (caught: unknown) {
    error.value = caught instanceof ApiError && caught.status === 403
      ? 'Brak dostępu do osi sprawy.'
      : 'Nie udało się odczytać osi sprawy. Odśwież profil i spróbuj ponownie.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section
    class="drawer-section case-history"
    aria-label="Oś sprawy"
  >
    <button
      type="button"
      class="button ghost"
      :disabled="busy"
      @click="load"
    >
      {{ busy ? 'Pobieranie historii…' : timeline ? 'Odśwież oś sprawy' : 'Pokaż oś sprawy' }}
    </button>
    <p
      v-if="error"
      role="alert"
    >
      {{ error }}
    </p>
    <template v-if="timeline">
      <h3>{{ courseId ? 'Szkolenie · ' + label(timeline.stage) + ' · ' + label(timeline.state) : 'Biuro · oczekiwanie na zapis na kurs' }}</h3>
      <p v-if="timeline.instructor_id">
        Prowadzący: {{ instructors.get(timeline.instructor_id) ?? 'Dane niedostępne' }}
      </p>
      <p><strong>Następny krok:</strong> {{ next }}</p>
      <ul v-if="timeline.blockers?.length">
        <li
          v-for="code in timeline.blockers"
          :key="code"
        >
          {{ steps[code] ?? code }}
        </li>
      </ul>
      <p>
        Finanse {{ courseId ? 'kursu' : 'poza kursem' }} ·
        {{ timeline.open_charges === null ? 'brak dostępu' : 'otwarte należności: ' + timeline.open_charges }}
      </p>
      <p v-if="courseId && !timeline.documents_visible">
        Historia dokumentów niedostępna.
      </p>
      <p v-if="!timeline.sales_visible">
        Historia sprzedaży niedostępna.
      </p>
      <p v-else>
        Sprzedaż obejmuje zapytania powiązane z osobą, niezależnie od kursu.
      </p>
      <p v-if="!timeline.events.length">
        Brak widocznych zdarzeń.
      </p>
      <ol v-else>
        <li
          v-for="event in timeline.events"
          :key="event.id"
        >
          <time :datetime="event.at">{{ formatEventDate(event.at) }}</time>
          <strong>{{ departments[event.department] }} · {{ label(event.type) }}</strong>
          <div v-if="event.contact_channel && event.contact_direction && event.contact_outcome">
            {{ channels[event.contact_channel] }} · {{ directions[event.contact_direction] }} · {{ outcomes[event.contact_outcome] }}
            <div v-if="event.contact_follow_up">
              Dalszy termin: {{ date.format(new Date(event.contact_follow_up)) }}
            </div>
          </div>
          <div v-if="event.session_type">
            {{ event.session_type === 'practical' ? 'Jazda praktyczna' : 'Sesja teorii' }} · {{ event.duration_minutes }} min
          </div>
          <div v-if="event.exam_part">
            Egzamin {{ event.exam_part === 'theory' ? 'teoretyczny' : 'praktyczny' }} · podejście nr {{ event.attempt_sequence }}
          </div>
          <div v-if="typeof event.exam_passed === 'boolean'">
            Wynik: {{ event.exam_passed ? 'zdany' : 'niezdany' }}<span v-if="event.exam_score !== null && event.exam_score !== undefined"> · {{ event.exam_score }}/{{ event.exam_max_score }}</span>
          </div>
          <div v-if="event.document_type">
            {{ label(event.document_type) }} · R{{ event.revision }}
          </div>
          <div v-if="event.assignment_to">
            {{ event.department === 'sales' ? 'Opiekun sprzedaży' : 'Prowadzący' }}: {{ person(event.assignment_from) }} → {{ person(event.assignment_to) }}
          </div>
          <div v-if="event.from || event.to">
            {{ label(event.from) }} → {{ label(event.to) }}
          </div>
          <div v-if="event.to_state && event.from_state !== event.to_state">
            {{ label(event.from_state) }} → {{ label(event.to_state) }}
          </div>
          <div v-if="event.reason">
            Powód: {{ event.reason }}
          </div>
          <small v-if="event.operator_id">
            Operator: {{ event.operator_name || (event.is_self ? 'Ty' : 'Dane niedostępne') }}{{ event.is_self && event.operator_name ? ' (Ty)' : '' }}
            <span :title="event.operator_id"> · {{ event.department === 'sales' ? 'członkostwo' : 'konto' }} {{ event.operator_id.slice(-8) }}</span>
          </small>
        </li>
      </ol>
    </template>
  </section>
</template>

<style scoped>
.case-history { text-align: left; overflow-wrap: anywhere; }
ol { padding-left: 1.2rem; max-height: 28rem; overflow: auto; }
ol li { padding: .6rem 0; border-bottom: 1px solid #dae2eb; }
time, strong { display: block; }
time, small { font-size: .82rem; }
</style>
