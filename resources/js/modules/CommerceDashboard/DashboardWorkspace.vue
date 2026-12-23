<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import FinanceSummaryCard from './FinanceSummaryCard.vue'

type ActivityItem = {
  id: string
  event_type: string
  timestamp: string
  actor_display_name: string | null
  related_entity_type: string | null
  related_entity_id: string | null
  description: string
  safe_details: Record<string, unknown> | null
}

type NotificationItem = {
  id: string
  type: string
  payload: Record<string, unknown>
  read_at: string | null
  created_at: string
}

type NotificationList = { data: NotificationItem[]; meta: { total: number; page: number; per_page: number; last_page: number } }

type CalendarItem = {
  id: string
  event_type: string
  name: string | null
  starts_at: string
  ends_at: string
  status: string
}

type CourseAttentionMetric = { state: 'available' | 'unavailable'; count: number | null }
type CourseAttentionPayload = {
  available: boolean
  as_of: string
  timezone: string
  metrics: {
    no_upcoming_practical_lesson: CourseAttentionMetric
    unfinished_past_sessions: CourseAttentionMetric
    no_confirmed_attendance: CourseAttentionMetric
    exam_requirements_outstanding: CourseAttentionMetric
    exam_evidence_unavailable: CourseAttentionMetric
    requirements_profile_needs_review: CourseAttentionMetric
  }
}

type FormalDocumentFreshnessPayload = {
  available: boolean
  as_of: string
  timezone: string
  counts_are_non_additive: true
  population_count: number | null
  document_types: Record<'training_record_card' | 'theory_delivery_journal', {
    fresh: number | null
    missing: number | null
    regeneration_required: number | null
    unavailable: number | null
  }>
  courses_requiring_regeneration: number | null
  courses_both_fresh: number | null
  courses_freshness_unavailable: number | null
}

type DashboardPayload = {
  course_attention?: CourseAttentionPayload
  formal_document_freshness?: FormalDocumentFreshnessPayload
  licenses: {
    active_count: number
    available_count: number
  }
  internal_exams: {
    available_count: number
  }
  activity: ActivityItem[]
  calendar: {
    period_start: string
    period_end: string
    events: CalendarItem[]
  }
}

type CalendarView = 'month' | 'week' | 'day'
type SalesWorkQueueSummary = {
  next_actions: {
    unassigned_active_leads: number
    today_tasks: number
    overdue_tasks: number
    overdue_leads: number
    unplanned_leads: number
    upcoming_leads: number
  }
}

const PRODUCT_TIME_ZONE = 'Europe/Warsaw'
const salesPermissions = new Set((document.querySelector<HTMLMetaElement>('meta[name="sales-permissions"]')?.content ?? '').split(','))
const salesVisible = salesPermissions.has('sales_leads.view')
const salesWorkQueueVisible = salesVisible && salesPermissions.has('sales_lead_tasks.view')
const ownerCockpitVisible = document.querySelector<HTMLMetaElement>('meta[name="owner-cockpit-visible"]')?.content === 'true'
const loading = ref(true)
const courseAttentionLoading = ref(false)
const courseAttentionError = ref('')
const formalFreshnessLoading = ref(false)
const formalFreshnessError = ref('')
const calendarLoading = ref(false)
const error = ref('')
const data = ref<DashboardPayload | null>(null)
const calendarView = ref<CalendarView>('month')
// The cursor is a Warsaw civil date stored at UTC midnight, not a browser-local instant.
const calendarCursor = ref(warsawToday())
const calendarEvents = ref<CalendarItem[]>([])
const notifications = ref<NotificationItem[]>([])
const notificationTotal = ref(0)
const notificationsLoading = ref(false)
const notificationError = ref('')
const markingRead = ref<string | null>(null)
const salesSummary = ref<SalesWorkQueueSummary | null>(null)
const salesSummaryLoading = ref(false)
const salesSummaryError = ref('')
let calendarRequest = 0

const period = computed(() => calendarPeriod(calendarCursor.value, calendarView.value))
const periodLabel = computed(() => {
  const formatter = new Intl.DateTimeFormat('pl-PL', {
    month: 'long',
    year: 'numeric',
    day: calendarView.value === 'day' ? 'numeric' : undefined,
    timeZone: 'UTC',
  })

  if (calendarView.value === 'week') {
    const end = new Date(period.value.end.getTime() - 1)
    return `${formatShortDate(period.value.start)} – ${formatShortDate(end)}`
  }

  return formatter.format(calendarCursor.value)
})

onMounted(() => {
  void load()
  void loadNotifications()
  if (salesWorkQueueVisible) void loadSalesSummary()
})

async function load(): Promise<void> {
  loading.value = true
  error.value = ''

  try {
    const result = await api<DashboardPayload>('/api/v1/dashboard')
    data.value = result.data
    calendarEvents.value = plannedAgenda(result.data.calendar.events)
  } catch (caught: unknown) {
    error.value = messageFor(caught, 'Nie udało się pobrać panelu głównego.')
  } finally {
    loading.value = false
  }
}

async function retryCourseAttention(): Promise<void> {
  if (!data.value?.course_attention || courseAttentionLoading.value) return
  courseAttentionLoading.value = true
  courseAttentionError.value = ''
  try {
    const result = await api<DashboardPayload>('/api/v1/dashboard')
    if (result.data.course_attention) data.value.course_attention = result.data.course_attention
    else data.value.course_attention = undefined
  } catch (caught: unknown) {
    courseAttentionError.value = messageFor(caught, 'Nie udało się odświeżyć kursów wymagających uwagi.')
  } finally {
    courseAttentionLoading.value = false
  }
}

async function retryFormalFreshness(): Promise<void> {
  if (!data.value?.formal_document_freshness || formalFreshnessLoading.value) return
  formalFreshnessLoading.value = true
  formalFreshnessError.value = ''
  try {
    const result = await api<DashboardPayload>('/api/v1/dashboard')
    if (result.data.formal_document_freshness) data.value.formal_document_freshness = result.data.formal_document_freshness
    else data.value.formal_document_freshness = undefined
  } catch (caught: unknown) {
    formalFreshnessError.value = messageFor(caught, 'Nie udało się odświeżyć świeżości dokumentów formalnych.')
  } finally {
    formalFreshnessLoading.value = false
  }
}

function formalDocumentCount(value: number | null): string {
  return value === null ? 'Niedostępne' : String(value)
}

function courseAttentionDate(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' }).format(new Date(value))
}

function attentionCount(metric: CourseAttentionMetric): string {
  return metric.state === 'available' && metric.count !== null ? String(metric.count) : 'Niedostępne'
}

async function loadSalesSummary(): Promise<void> {
  if (!salesWorkQueueVisible) return
  salesSummaryLoading.value = true
  salesSummaryError.value = ''
  try {
    const result = await api<SalesWorkQueueSummary>('/api/v1/sales/report')
    salesSummary.value = result.data
  } catch (caught: unknown) {
    salesSummaryError.value = messageFor(caught, 'Nie udało się pobrać kolejki CRM.')
  } finally {
    salesSummaryLoading.value = false
  }
}

// Match DashboardService::calendarSummary without restricting the full calendar.
function plannedAgenda(items: CalendarItem[]): CalendarItem[] {
  return items.filter(item =>
    (item.event_type === 'general_event' && item.status === 'scheduled')
    || (item.event_type === 'driving_lesson' && item.status === 'planned'),
  ).slice(0, 50)
}

async function loadNotifications(): Promise<void> {
  notificationsLoading.value = true
  notificationError.value = ''
  try {
    const result = await api<NotificationList>('/api/v1/notifications?per_page=20')
    notifications.value = result.data.data
    notificationTotal.value = result.data.meta.total
  } catch (caught: unknown) {
    notificationError.value = messageFor(caught, 'Nie udało się pobrać powiadomień.')
  } finally {
    notificationsLoading.value = false
  }
}

async function markNotificationRead(item: NotificationItem): Promise<void> {
  if (item.read_at || markingRead.value !== null) return
  markingRead.value = item.id
  notificationError.value = ''
  try {
    const result = await api<NotificationItem>('/api/v1/notifications/' + encodeURIComponent(item.id) + '/read', {
      method: 'POST', headers: { 'Idempotency-Key': crypto.randomUUID() },
    })
    notifications.value = notifications.value.map(current => current.id === item.id ? result.data : current)
  } catch (caught: unknown) {
    notificationError.value = messageFor(caught, 'Nie udało się oznaczyć powiadomienia jako przeczytanego.')
  } finally {
    markingRead.value = null
  }
}

function notificationTitle(item: NotificationItem): string {
  const labels: Record<string, string> = {
    'finance.payment_due': 'Zbliża się termin płatności',
    'finance.payment_overdue': 'Należność po terminie płatności',
    'availability.slot.booked': 'Zarezerwowano termin jazdy',
    'availability.slot.cancelled': 'Anulowano termin jazdy',
    'availability.slot.rescheduled': 'Zmieniono termin jazdy',
  }
  return labels[item.type] ?? 'Powiadomienie'
}
async function loadCalendar(): Promise<void> {
  const request = ++calendarRequest
  calendarLoading.value = true
  error.value = ''

  try {
    const params = new URLSearchParams({
      from: period.value.start.toISOString(),
      to: period.value.end.toISOString(),
    })
    params.append('event_type[]', 'general_event')
    params.append('event_type[]', 'driving_lesson')
    const result = await api<CalendarItem[]>(`/api/v1/calendar/events?${params.toString()}`)
    if (request === calendarRequest) calendarEvents.value = plannedAgenda(result.data)
  } catch (caught: unknown) {
    if (request !== calendarRequest) return
    calendarEvents.value = []
    // The initial dashboard likewise returns an empty agenda without calendar.view.
    if (!(caught instanceof ApiError && caught.status === 403)) {
      error.value = messageFor(caught, 'Nie udało się odświeżyć kalendarza.')
    }
  } finally {
    if (request === calendarRequest) calendarLoading.value = false
  }
}

function navigateCalendar(direction: -1 | 1): void {
  const next = new Date(calendarCursor.value)
  if (calendarView.value === 'month') {
    const day = next.getUTCDate()
    next.setUTCDate(1)
    next.setUTCMonth(next.getUTCMonth() + direction)
    const lastDay = new Date(Date.UTC(next.getUTCFullYear(), next.getUTCMonth() + 1, 0)).getUTCDate()
    next.setUTCDate(Math.min(day, lastDay))
  } else if (calendarView.value === 'week') {
    next.setUTCDate(next.getUTCDate() + (7 * direction))
  } else {
    next.setUTCDate(next.getUTCDate() + direction)
  }
  calendarCursor.value = next
  void loadCalendar()
}

function calendarToday(): void {
  calendarCursor.value = warsawToday()
  void loadCalendar()
}

function setCalendarView(view: CalendarView): void {
  calendarView.value = view
  void loadCalendar()
}

function warsawToday(): Date {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: PRODUCT_TIME_ZONE, year: 'numeric', month: '2-digit', day: '2-digit',
  }).formatToParts(new Date())
  const value = (type: 'year' | 'month' | 'day') => Number(parts.find(part => part.type === type)?.value)
  return new Date(Date.UTC(value('year'), value('month') - 1, value('day')))
}

function warsawMidnight(civil: Date): Date {
  // Warsaw's modern DST changes occur after midnight. Resolve each endpoint's
  // offset separately, so a day/week/month spanning a clock change stays correct.
  const offset = new Intl.DateTimeFormat('en-GB', {
    timeZone: PRODUCT_TIME_ZONE, timeZoneName: 'longOffset',
  }).formatToParts(civil).find(part => part.type === 'timeZoneName')?.value
  if (!offset) throw new Error('Nie udało się ustalić strefy czasowej kalendarza.')
  return new Date(civil.toISOString().slice(0, 10) + 'T00:00:00' + (offset === 'GMT' ? 'Z' : offset.slice(3)))
}

function calendarPeriod(cursor: Date, view: CalendarView): { start: Date; end: Date } {
  const start = new Date(cursor)
  if (view === 'month') {
    start.setUTCDate(1)
  } else if (view === 'week') {
    start.setUTCDate(start.getUTCDate() - ((start.getUTCDay() + 6) % 7))
  }
  const end = new Date(start)
  if (view === 'month') {
    end.setUTCMonth(end.getUTCMonth() + 1)
  } else {
    end.setUTCDate(end.getUTCDate() + (view === 'week' ? 7 : 1))
  }
  return { start: warsawMidnight(start), end: warsawMidnight(end) }
}

function eventTitle(item: CalendarItem): string {
  if (item.name?.trim()) return item.name
  return item.event_type === 'driving_lesson' ? 'Jazda' : 'Wydarzenie'
}

function eventDate(item: CalendarItem): string {
  return new Intl.DateTimeFormat('pl-PL', {
    weekday: 'short',
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: PRODUCT_TIME_ZONE,
  }).format(new Date(item.starts_at))
}

function activityDate(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: PRODUCT_TIME_ZONE,
  }).format(new Date(value))
}

function formatShortDate(value: Date): string {
  return new Intl.DateTimeFormat('pl-PL', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    timeZone: PRODUCT_TIME_ZONE,
  }).format(value)
}

function messageFor(caught: unknown, fallback: string): string {
  if (caught instanceof ApiError) return caught.message
  if (caught instanceof Error) return caught.message
  return fallback
}
</script>

<template>
  <div
    class="app-shell dashboard-shell"
  >
    <a
      class="skip-link"
      href="#dashboard-page-title"
    >
      Przejdź do treści głównej
    </a>
    <aside
      class="sidebar"
    >
      <a
        class="brand"
        href="/"
      >
        OSK
        <strong>
          Panel
        </strong>
      </a>

      <nav
        class="main-nav"
        aria-label="Główna nawigacja"
      >
        <a
          class="active"
          href="/"
        >
          Panel główny
        </a>
        <a
          href="/kursanci"
        >
          Kursanci
        </a>
        <a
          v-if="salesVisible"
          href="/sprzedaz"
        >
          CRM sprzedaży
        </a>
        <a
          v-if="ownerCockpitVisible"
          href="/raporty/wlasciciela"
        >
          Pulpit właściciela
        </a>
        <a
          href="/licencje/panel"
        >
          Licencje
        </a>
        <a
          href="/egzamin-wewnetrzny/panel"
        >
          Egzaminy
        </a>
        <a
          href="/kalendarz"
        >
          Kalendarz
        </a>
        <a
          href="/historia-zakupow"
        >
          Historia zakupów
        </a>
        <a
          href="/lokalizacje"
        >
          Lokalizacje
        </a>
        <a
          href="/pracownicy"
        >
          Pracownicy
        </a>
        <a
          href="/pojazdy"
        >
          Pojazdy
        </a>
        <a
          href="/ustawienia"
        >
          Ustawienia
        </a>
      </nav>

      <div
        class="sidebar-foot"
      >
        Stage 5 · Core v1
      </div>
    </aside>

    <main
      id="dashboard-main-content"
      class="workspace dashboard-workspace"
      tabindex="-1"
      aria-labelledby="dashboard-page-title"
    >
      <header
        class="workspace-header dashboard-header"
      >
        <div>
          <div
            class="eyebrow"
          >
            PrawkoNaRaz · OSK
          </div>
          <h1
            id="dashboard-page-title"
            tabindex="-1"
          >
            Panel główny
          </h1>
          <p>
            Najważniejsze informacje z Twojej szkoły w jednym miejscu.
          </p>
        </div>
      </header>

      <div
        v-if="error"
        class="notice error"
        role="alert"
      >
        <span>
          {{ error }}
        </span>
        <button
          type="button"
          aria-label="Zamknij komunikat"
          @click="error = ''"
        >
          ×
        </button>
      </div>

      <div
        v-if="loading"
        class="loading-card"
      >
        Ładowanie panelu głównego…
      </div>

      <template
        v-else-if="data"
      >
        <section
          v-if="data.course_attention || data.formal_document_freshness || salesWorkQueueVisible"
          class="office-attention-hub"
          data-testid="office-attention-hub"
          aria-labelledby="office-attention-title"
        >
          <header class="dashboard-card office-attention-heading">
            <div>
              <span class="section-kicker">Praca biura · widok wspólny</span>
              <h2 id="office-attention-title">
                Kolejka spraw wymagających uwagi
              </h2>
              <p>Wspólny punkt wejścia do sprzedaży, realizacji szkolenia i dokumentacji. Każdy obszar zachowuje własne uprawnienia, zakres danych i stan dostępności; liczniki mogą się nakładać i nie są sumowane.</p>
            </div>
          </header>
          <div class="office-attention-domains">
            <section
              v-if="data.course_attention"
              class="dashboard-card course-attention-card"
              aria-label="Kursy wymagające uwagi"
              data-testid="course-attention"
            >
              <div
                class="dashboard-card-head"
              >
                <div>
                  <span
                    class="section-kicker"
                  >
                    Praca biura · Postęp szkolenia
                  </span>
                  <h2>
                    Kursy wymagające uwagi
                  </h2>
                  <p>
                    Stan na {{ courseAttentionDate(data.course_attention.as_of) }} ({{ data.course_attention.timezone }}). Kategorie mogą się nakładać.
                  </p>
                </div>
                <button
                  type="button"
                  class="button ghost"
                  :disabled="courseAttentionLoading"
                  @click="retryCourseAttention"
                >
                  {{ courseAttentionLoading ? 'Odświeżanie…' : 'Odśwież' }}
                </button>
              </div>
              <p
                v-if="courseAttentionError"
                role="alert"
                class="notice error"
              >
                {{ courseAttentionError }}
              </p>
              <p
                v-if="!data.course_attention.available"
                role="status"
              >
                Dane kursów wymagających uwagi są obecnie niedostępne. Nie zastępujemy braku danych zerem.
              </p>
              <div
                class="sales-work-queue-grid"
              >
                <a
                  class="sales-work-queue-metric"
                  href="/kursanci"
                >
                  <strong data-testid="attention-no-upcoming">
                    {{ attentionCount(data.course_attention.metrics.no_upcoming_practical_lesson) }}
                  </strong>
                  <span>
                    Aktywne kursy bez nadchodzącej jazdy praktycznej
                  </span>
                </a>
                <a
                  class="sales-work-queue-metric"
                  href="/kalendarz"
                >
                  <strong data-testid="attention-unfinished">
                    {{ attentionCount(data.course_attention.metrics.unfinished_past_sessions) }}
                  </strong>
                  <span>
                    Kursy z niedokończonymi przeszłymi sesjami
                  </span>
                </a>
                <a
                  class="sales-work-queue-metric"
                  href="/kursanci"
                >
                  <strong data-testid="attention-no-attendance">
                    {{ attentionCount(data.course_attention.metrics.no_confirmed_attendance) }}
                  </strong>
                  <span>
                    Kursy bez potwierdzonej obecności
                  </span>
                </a>
                <a
                  class="sales-work-queue-metric"
                  href="/kursanci"
                >
                  <strong data-testid="attention-exams-outstanding">
                    {{ attentionCount(data.course_attention.metrics.exam_requirements_outstanding) }}
                  </strong>
                  <span>
                    Kursy z zaległymi wymaganymi egzaminami
                  </span>
                </a>
                <div
                  class="sales-work-queue-metric"
                >
                  <strong data-testid="attention-exam-evidence-unavailable">
                    {{ attentionCount(data.course_attention.metrics.exam_evidence_unavailable) }}
                  </strong>
                  <span>
                    Kursy z niedostępnymi lub niespójnymi dowodami egzaminu
                  </span>
                </div>
                <a
                  class="sales-work-queue-metric"
                  href="/kursanci"
                >
                  <strong data-testid="attention-profile-review">
                    {{ attentionCount(data.course_attention.metrics.requirements_profile_needs_review) }}
                  </strong>
                  <span>
                    Kursy z profilem wymogów do przeglądu
                  </span>
                </a>
              </div>
            </section>

            <section
              v-if="data.formal_document_freshness"
              class="dashboard-card formal-document-freshness-card"
              aria-label="Świeżość dokumentów formalnych"
              data-testid="formal-document-freshness"
            >
              <div class="dashboard-card-head">
                <div>
                  <span class="section-kicker">Praca biura · Dokumentacja</span>
                  <h2>Świeżość dokumentów formalnych</h2>
                  <p>
                    Stan na {{ courseAttentionDate(data.formal_document_freshness.as_of) }} ({{ data.formal_document_freshness.timezone }}).
                    Liczby kursów mogą się nakładać. To kontrola zgodności dowodów, nie potwierdzenie podpisu ani doręczenia.
                  </p>
                </div>
                <button
                  type="button"
                  class="button ghost"
                  :disabled="formalFreshnessLoading"
                  @click="retryFormalFreshness"
                >
                  {{ formalFreshnessLoading ? 'Odświeżanie…' : 'Odśwież' }}
                </button>
              </div>
              <p
                v-if="formalFreshnessError"
                role="alert"
                class="notice error"
              >
                {{ formalFreshnessError }}
              </p>
              <p
                v-if="!data.formal_document_freshness.available"
                role="status"
              >
                Nie można ustalić świeżości dokumentów z kanonicznych źródeł. Brak danych nie jest traktowany jako zero.
              </p>
              <p
                v-else-if="data.formal_document_freshness.population_count === 0"
                role="status"
              >
                Brak aktywnych kursów wymagających sprawdzenia dokumentów.
              </p>
              <div
                v-if="data.formal_document_freshness.available"
                class="sales-work-queue-grid"
              >
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.document_types.training_record_card.fresh) }}</strong>
                  <span>Karty szkolenia — aktualne</span>
                </article>
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.document_types.training_record_card.missing) }}</strong>
                  <span>Karty szkolenia — brak zatwierdzonej wersji</span>
                </article>
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.document_types.training_record_card.regeneration_required) }}</strong>
                  <span>Karty szkolenia — wymagają ponownego wygenerowania</span>
                </article>
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.document_types.training_record_card.unavailable) }}</strong>
                  <span>Karty szkolenia — nie można ustalić świeżości</span>
                </article>
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.document_types.theory_delivery_journal.fresh) }}</strong>
                  <span>Dzienniki teorii — aktualne</span>
                </article>
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.document_types.theory_delivery_journal.missing) }}</strong>
                  <span>Dzienniki teorii — brak zatwierdzonej wersji</span>
                </article>
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.document_types.theory_delivery_journal.regeneration_required) }}</strong>
                  <span>Dzienniki teorii — wymagają ponownego wygenerowania</span>
                </article>
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.document_types.theory_delivery_journal.unavailable) }}</strong>
                  <span>Dzienniki teorii — nie można ustalić świeżości</span>
                </article>
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.courses_requiring_regeneration) }}</strong>
                  <span>Aktywne kursy z dokumentem do przeglądu lub regeneracji</span>
                </article>
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.courses_both_fresh) }}</strong>
                  <span>Kursy z oboma dokumentami aktualnymi</span>
                </article>
                <article class="sales-work-queue-metric">
                  <strong>{{ formalDocumentCount(data.formal_document_freshness.courses_freshness_unavailable) }}</strong>
                  <span>Kursy, dla których nie można ustalić świeżości</span>
                </article>
              </div>
              <p
                v-if="data.formal_document_freshness.available"
                class="muted"
              >
                Brak dokumentu lub niezgodność dowodów wymaga przeglądu w istniejącym obszarze dokumentów kursanta.
                Odczyt pulpitu nie generuje, nie zatwierdza ani nie dostarcza dokumentów.
              </p>
            </section>
            <section
              v-if="salesWorkQueueVisible"
              class="dashboard-card sales-work-queue-card"
              data-testid="sales-work-queue"
              aria-label="Kolejka pracy CRM"
            >
              <div class="dashboard-card-head">
                <div>
                  <span class="section-kicker">
                    CRM · Praca biura
                  </span>
                  <h2>
                    Kolejka sprzedaży
                  </h2>
                </div>
                <a
                  class="text-link strong"
                  href="/sprzedaz"
                >
                  Otwórz CRM sprzedaży
                </a>
              </div>
              <p
                v-if="salesSummaryError"
                class="sales-work-queue-error"
                role="alert"
              >
                {{ salesSummaryError }}
                <button
                  type="button"
                  @click="loadSalesSummary"
                >
                  Ponów pobieranie
                </button>
              </p>
              <div
                v-else-if="salesSummaryLoading"
                class="dashboard-empty"
              >
                Ładowanie kolejki CRM…
              </div>
              <div
                v-else-if="salesSummary"
                class="sales-work-queue-grid"
              >
                <a
                  class="sales-work-queue-metric"
                  href="/sprzedaz"
                  aria-label="Leady bez opiekuna — otwórz CRM"
                >
                  <strong data-testid="sales-queue-unassigned">
                    {{ salesSummary.next_actions.unassigned_active_leads }}
                  </strong>
                  <span>
                    Leady bez opiekuna
                  </span>
                </a>
                <a
                  class="sales-work-queue-metric"
                  href="/sprzedaz"
                  aria-label="Zadania kontaktowe na dziś — otwórz CRM"
                >
                  <strong data-testid="sales-queue-today">
                    {{ salesSummary.next_actions.today_tasks }}
                  </strong>
                  <span>
                    Zadania kontaktowe na dziś
                  </span>
                </a>
                <a
                  class="sales-work-queue-metric"
                  href="/sprzedaz"
                  aria-label="Zadania po terminie — otwórz CRM"
                >
                  <strong data-testid="sales-queue-overdue-tasks">
                    {{ salesSummary.next_actions.overdue_tasks }}
                  </strong>
                  <span>
                    Zadania po terminie
                  </span>
                </a>
                <a
                  class="sales-work-queue-metric"
                  href="/sprzedaz"
                  aria-label="Kontakty po terminie — otwórz CRM"
                >
                  <strong data-testid="sales-queue-overdue-leads">
                    {{ salesSummary.next_actions.overdue_leads }}
                  </strong>
                  <span>
                    Kontakty po terminie
                  </span>
                </a>
                <a
                  class="sales-work-queue-metric"
                  href="/sprzedaz"
                  aria-label="Leady bez kolejnego kroku — otwórz CRM"
                >
                  <strong data-testid="sales-queue-unplanned">
                    {{ salesSummary.next_actions.unplanned_leads }}
                  </strong>
                  <span>
                    Leady bez kolejnego kroku
                  </span>
                </a>
                <a
                  class="sales-work-queue-metric"
                  href="/sprzedaz"
                  aria-label="Zaplanowane kontakty — otwórz CRM"
                >
                  <strong data-testid="sales-queue-upcoming">
                    {{ salesSummary.next_actions.upcoming_leads }}
                  </strong>
                  <span>
                    Zaplanowane kontakty
                  </span>
                </a>
              </div>
            </section>
          </div>
        </section>


        <section
          class="dashboard-top-grid"
          aria-label="Podsumowanie"
        >
          <article
            class="dashboard-card metric-card"
          >
            <div
              class="dashboard-card-head"
            >
              <div>
                <span
                  class="section-kicker"
                >
                  Dostępy do nauki
                </span>
                <h2>
                  Licencje
                </h2>
              </div>
              <a
                class="text-link strong"
                href="/licencje/panel"
              >
                Więcej
              </a>
            </div>

            <div
              class="metric-pair"
            >
              <div>
                <strong>
                  {{ data.licenses.active_count }}
                </strong>
                <span>
                  Aktywne licencje
                </span>
              </div>
              <div>
                <strong>
                  {{ data.licenses.available_count }}
                </strong>
                <span>
                  Dostępne licencje
                </span>
              </div>
            </div>

            <div
              class="dashboard-actions"
            >
              <a
                class="button primary"
                href="/licencje/panel"
              >
                Przydziel licencję
              </a>
              <a
                class="button ghost"
                href="/licencje/panel"
              >
                Zarządzaj licencjami
              </a>
            </div>
          </article>

          <article
            class="dashboard-card metric-card"
          >
            <div
              class="dashboard-card-head"
            >
              <div>
                <span
                  class="section-kicker"
                >
                  Egzaminy wewnętrzne
                </span>
                <h2>
                  Egzaminy
                </h2>
              </div>
              <a
                class="text-link strong"
                href="/egzamin-wewnetrzny/panel"
              >
                Więcej
              </a>
            </div>

            <div
              class="exam-metric"
            >
              <strong>
                {{ data.internal_exams.available_count }}
              </strong>
              <span>
                Dostępne egzaminy
              </span>
            </div>

            <div
              class="dashboard-actions"
            >
              <a
                class="button primary"
                href="/egzamin-wewnetrzny/panel"
              >
                Przeprowadź egzamin
              </a>
              <a
                class="button ghost"
                href="/egzamin-wewnetrzny/panel"
              >
                Panel egzaminów
              </a>
            </div>
          </article>
        </section>

        <FinanceSummaryCard />

        <section
          class="dashboard-bottom-grid"
        >
          <article
            class="dashboard-card activity-card"
          >
            <div
              class="dashboard-card-head"
            >
              <div>
                <span
                  class="section-kicker"
                >
                  Aktywność OSK
                </span>
                <h2>
                  Aktywność i powiadomienia
                </h2>
              </div>
            </div>

            <div class="notification-section">
              <div class="notification-heading">
                <strong>Powiadomienia</strong>
                <span v-if="notificationTotal > 0">
                  {{ notificationTotal }} łącznie
                </span>
              </div>
              <p
                v-if="notificationError"
                class="notification-error"
                role="status"
              >
                {{ notificationError }}
              </p>
              <div
                v-if="notificationsLoading"
                class="notification-empty"
              >
                Ładowanie powiadomień…
              </div>
              <div
                v-else-if="notifications.length"
                class="notification-feed"
              >
                <article
                  v-for="item in notifications"
                  :key="item.id"
                  class="notification-item"
                  :class="{ unread: !item.read_at }"
                >
                  <div class="notification-copy">
                    <strong>{{ notificationTitle(item) }}</strong>
                    <p v-if="item.type === 'finance.payment_due' || item.type === 'finance.payment_overdue'">
                      Sprawdź aktualne rozliczenia w sekcji Finanse OSK.
                    </p>
                    <p>{{ activityDate(item.created_at) }}</p>
                  </div>
                  <button
                    v-if="!item.read_at"
                    type="button"
                    class="notification-read"
                    :disabled="markingRead !== null"
                    @click="markNotificationRead(item)"
                  >
                    {{ markingRead === item.id ? 'Zapisywanie…' : 'Oznacz jako przeczytane' }}
                  </button>
                  <span
                    v-else
                    class="notification-read-state"
                  >
                    Przeczytane
                  </span>
                </article>
              </div>
              <div
                v-else
                class="notification-empty"
              >
                Brak powiadomień.
              </div>
            </div>
            <div class="activity-subheading">
              Ostatnia aktywność OSK
            </div>
            <div
              v-if="data.activity.length"
              class="activity-feed"
            >
              <article
                v-for="item in data.activity"
                :key="item.id"
                class="activity-item"
              >
                <span
                  class="activity-dot"
                  aria-hidden="true"
                />
                <div>
                  <strong>
                    {{ item.description }}
                  </strong>
                  <p>
                    <span>
                      {{ activityDate(item.timestamp) }}
                    </span>
                    <span
                      v-if="item.actor_display_name"
                    >
                      · przez {{ item.actor_display_name }}
                    </span>
                  </p>
                </div>
              </article>
            </div>

            <div
              v-else
              class="dashboard-empty"
            >
              Brak nowych zdarzeń w aktywności organizacji.
            </div>
          </article>

          <article
            class="dashboard-card calendar-card"
          >
            <div
              class="dashboard-card-head calendar-card-head"
            >
              <div>
                <span
                  class="section-kicker"
                >
                  Plan pracy
                </span>
                <h2>
                  Kalendarz
                </h2>
              </div>
              <div
                class="dashboard-actions compact"
              >
                <a
                  class="button ghost"
                  href="/kalendarz"
                >
                  Pełny kalendarz
                </a>
                <a
                  class="button primary"
                  href="/kalendarz?action=create"
                >
                  Dodaj wydarzenie
                </a>
              </div>
            </div>

            <div
              class="dashboard-calendar-toolbar"
            >
              <div
                class="period-nav"
              >
                <button
                  type="button"
                  aria-label="Poprzedni okres"
                  @click="navigateCalendar(-1)"
                >
                  ←
                </button>
                <button
                  type="button"
                  @click="calendarToday"
                >
                  Dzisiaj
                </button>
                <button
                  type="button"
                  aria-label="Następny okres"
                  @click="navigateCalendar(1)"
                >
                  →
                </button>
              </div>

              <strong>
                {{ periodLabel }}
              </strong>

              <div
                class="view-switch"
              >
                <button
                  type="button"
                  :class="{ active: calendarView === 'month' }"
                  @click="setCalendarView('month')"
                >
                  Miesiąc
                </button>
                <button
                  type="button"
                  :class="{ active: calendarView === 'week' }"
                  @click="setCalendarView('week')"
                >
                  Tydzień
                </button>
                <button
                  type="button"
                  :class="{ active: calendarView === 'day' }"
                  @click="setCalendarView('day')"
                >
                  Dzień
                </button>
              </div>
            </div>

            <div
              v-if="calendarLoading"
              class="dashboard-empty"
            >
              Odświeżanie kalendarza…
            </div>

            <div
              v-else-if="calendarEvents.length"
              class="dashboard-agenda"
            >
              <article
                v-for="item in calendarEvents.slice(0, 12)"
                :key="item.id"
                class="dashboard-event"
              >
                <time>
                  {{ eventDate(item) }}
                </time>
                <div>
                  <strong>
                    {{ eventTitle(item) }}
                  </strong>
                  <span>
                    {{ item.event_type }}
                  </span>
                </div>
              </article>
            </div>

            <div
              v-else
              class="dashboard-empty"
            >
              Brak zaplanowanych wydarzeń w tym okresie.
            </div>
          </article>
        </section>
      </template>
    </main>
  </div>
</template>

<style scoped>
.office-attention-hub {
  display: grid;
  gap: 14px;
  margin-bottom: 18px;
}

.office-attention-heading {
  padding: 20px 24px;
}

.office-attention-heading h2 {
  margin: 5px 0 0;
  font-size: 23px;
  letter-spacing: -0.03em;
}

.office-attention-heading p {
  max-width: 1000px;
  margin: 8px 0 0;
  color: var(--muted);
}

.office-attention-domains {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
  align-items: start;
}

.office-attention-domains > .dashboard-card {
  padding: 20px;
}

@media (max-width: 900px) {
  .office-attention-domains {
    grid-template-columns: minmax(0, 1fr);
  }
}

.dashboard-workspace {
  width: min(1540px, 100%);
  min-width: 0;
}

.dashboard-workspace,
.dashboard-workspace * {
  min-width: 0;
}

.dashboard-workspace :is(h1, h2, p, a, button, strong, span, time) {
  overflow-wrap: anywhere;
}

.dashboard-workspace :is(a, button, input, select, textarea):focus-visible {
  outline: 3px solid #2563eb;
  outline-offset: 3px;
  scroll-margin-block: 96px;
}

.dashboard-workspace [role="status"],
.dashboard-workspace [role="alert"] {
  overflow-wrap: anywhere;
}

.dashboard-header {
  align-items: flex-end;
}

.dashboard-header p {
  margin: 8px 0 0;
  color: var(--muted);
}

.dashboard-top-grid,
.dashboard-bottom-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 18px;
}

.dashboard-bottom-grid {
  margin-top: 18px;
  align-items: start;
}

.dashboard-card {
  min-width: 0;
  border: 1px solid var(--line);
  border-radius: 18px;
  background: var(--surface);
  box-shadow: 0 8px 26px rgb(23 23 23 / 4%);
}

.metric-card {
  padding: 24px;
}

.dashboard-card-head,
.dashboard-calendar-toolbar,
.dashboard-actions,
.metric-pair,
.exam-metric {
  display: flex;
  align-items: center;
}

.dashboard-card-head {
  justify-content: space-between;
  gap: 18px;
}

.dashboard-card-head h2 {
  margin: 5px 0 0;
  font-size: 23px;
  letter-spacing: -0.03em;
}

.metric-pair {
  margin: 30px 0;
  gap: 14px;
}

.metric-pair > div,
.exam-metric {
  flex: 1;
  min-height: 118px;
  padding: 20px;
  border: 1px solid #eceae5;
  border-radius: 14px;
  background: #fbfaf7;
  display: grid;
  align-content: center;
  gap: 5px;
}

.metric-pair strong,
.exam-metric strong {
  font-size: clamp(32px, 4vw, 48px);
  line-height: 1;
  letter-spacing: -0.05em;
}

.metric-pair span,
.exam-metric span {
  color: var(--muted);
  font-size: 13px;
}

.exam-metric {
  margin: 30px 0;
  max-width: 300px;
}

.dashboard-actions {
  gap: 9px;
  flex-wrap: wrap;
}

.dashboard-actions.compact {
  justify-content: flex-end;
}

.sales-work-queue-card {
  margin-top: 18px;
  padding: 24px;
}

.sales-work-queue-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 10px;
  margin-top: 18px;
}

.sales-work-queue-metric {
  min-width: 0;
  min-height: 92px;
  padding: 14px;
  border: 1px solid #eceae5;
  border-radius: 12px;
  background: #fbfaf7;
  color: inherit;
  display: grid;
  align-content: center;
  gap: 6px;
  text-decoration: none;
}

.sales-work-queue-metric:hover,
.sales-work-queue-metric:focus-visible {
  border-color: var(--line-strong);
  outline-offset: 2px;
}

.sales-work-queue-metric strong {
  font-size: 30px;
  line-height: 1;
}

.sales-work-queue-metric span {
  color: var(--muted);
  font-size: 12px;
}

.sales-work-queue-error {
  margin-top: 16px;
  color: #a33;
  font-size: 13px;
}

.sales-work-queue-error button {
  margin-left: 8px;
  border: 0;
  background: transparent;
  color: inherit;
  cursor: pointer;
  text-decoration: underline;
}

.activity-card,
.calendar-card {
  min-height: 470px;
  padding: 24px;
}

.notification-section { margin-top: 18px; padding-bottom: 18px; border-bottom: 1px solid #efeeeb; }
.notification-heading, .notification-item { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
.notification-heading { margin-bottom: 10px; font-size: 13px; }
.notification-heading span, .notification-item p, .notification-read-state { color: var(--muted); font-size: 11px; }
.notification-feed { display: grid; gap: 8px; max-height: 220px; overflow-y: auto; }
.notification-item { padding: 10px 12px; border: 1px solid #efeeeb; border-radius: 9px; background: #fff; }
.notification-item.unread { border-color: #e8d28e; background: #fffdf6; }
.notification-copy { min-width: 0; }
.notification-copy strong { display: block; font-size: 12px; }
.notification-copy p { margin: 4px 0 0; }
.notification-read { flex: 0 0 auto; border: 0; background: transparent; color: #66521b; cursor: pointer; font-size: 11px; }
.notification-read:disabled { cursor: wait; opacity: .6; }
.notification-empty, .notification-error { padding: 10px 0; color: var(--muted); font-size: 12px; }
.notification-error { color: #a33; }
.activity-subheading { margin-top: 18px; color: var(--muted); font-size: 12px; font-weight: 600; }

.activity-feed {
  max-height: 386px;
  margin-top: 20px;
  padding-right: 5px;
  overflow-y: auto;
}

.activity-item {
  position: relative;
  min-height: 72px;
  padding: 13px 0 13px 25px;
  border-bottom: 1px solid #efeeeb;
}

.activity-item:last-child {
  border-bottom: 0;
}

.activity-item strong {
  display: block;
  font-size: 14px;
  line-height: 1.45;
}

.activity-item p {
  margin: 5px 0 0;
  color: var(--muted);
  font-size: 12px;
}

.activity-dot {
  position: absolute;
  top: 20px;
  left: 2px;
  width: 9px;
  height: 9px;
  border-radius: 999px;
  background: var(--accent);
  box-shadow: 0 0 0 4px rgb(239 197 79 / 18%);
}

.dashboard-calendar-toolbar {
  margin: 20px 0 14px;
  padding: 12px 0;
  border-top: 1px solid #efeeeb;
  border-bottom: 1px solid #efeeeb;
  justify-content: space-between;
  gap: 12px;
}

.period-nav,
.view-switch {
  display: inline-flex;
  gap: 5px;
}

.period-nav button,
.view-switch button {
  min-height: 33px;
  padding: 6px 10px;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: #fff;
  color: #4b4944;
  cursor: pointer;
  font-size: 12px;
}

.view-switch button.active {
  border-color: #232323;
  background: #232323;
  color: #fff;
}

.dashboard-agenda {
  display: grid;
  gap: 8px;
}

.dashboard-event {
  padding: 11px 12px;
  border: 1px solid #eceae5;
  border-radius: 10px;
  background: #fbfbfa;
  display: grid;
  grid-template-columns: 145px minmax(0, 1fr);
  gap: 12px;
  align-items: center;
}

.dashboard-event time {
  color: var(--muted);
  font-size: 12px;
}

.dashboard-event div {
  min-width: 0;
  display: grid;
  gap: 3px;
}

.dashboard-event strong {
  min-width: 0;
  overflow: visible;
  overflow-wrap: anywhere;
  text-overflow: clip;
  white-space: normal;
  font-size: 13px;
}

.dashboard-event span {
  color: var(--muted);
  font-size: 11px;
}

.dashboard-empty {
  margin-top: 18px;
  padding: 28px 18px;
  border: 1px dashed var(--line-strong);
  border-radius: 12px;
  background: #fbfaf7;
  color: var(--muted);
  text-align: center;
  font-size: 13px;
}

@media (max-width: 1100px) {
  .dashboard-top-grid,
  .dashboard-bottom-grid {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 720px) {
  .dashboard-workspace { padding-inline: 12px; }
  .dashboard-card, .metric-card, .sales-work-queue-card, .activity-card, .calendar-card { padding: 16px; }
  .dashboard-card-head,
  .dashboard-calendar-toolbar {
    align-items: stretch;
    flex-direction: column;
  }

  .metric-pair {
    align-items: stretch;
    flex-direction: column;
  }

  .dashboard-actions.compact {
    justify-content: flex-start;
  }

  .dashboard-event {
    grid-template-columns: 1fr;
    gap: 4px;
  }

  .view-switch,
  .period-nav {
    flex-wrap: wrap;
  }
}
</style>
