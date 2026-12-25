<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
type Period = { from: string; to: string; timezone: string; comparison_from: string; comparison_to: string; as_of: string }
type SalesMetrics = { available: boolean; acquired?: number; stages?: { qualified: number; offer_sent: number; enrolled: number }; converted?: number; conversion_rate_percent?: number | null; conversion_denominator?: number; by_source?: Array<{ source: string | null; total: number }>; by_category?: Array<{ code: string | null; label: string | null; total: number }> }
type FinanceMetrics = { available: boolean; currency?: string; received_minor?: number; recorded_expenses_minor?: number; net_cash_flow_minor?: number; expenses_by_category?: Array<{ category: string; amount_minor: number; entries: number }>; definitions?: Record<string, string> }
type CapacityMetric = { numerator_minutes: number; denominator_minutes: number; occupancy_percent: number | null; state: 'available' | 'no_comparison_basis' }
type CapacityMetrics = { available: boolean; instructor_slots?: CapacityMetric; vehicle_slots?: CapacityMetric; definition?: string }
type ExamOutcome = { exam_part: string; category: string | null; passed: number; failed: number; denominator: number; pass_rate_percent: number | null; state: 'available' | 'no_comparison_basis' }
type TrainingOutcomeMetrics = { available: boolean; first_attempts?: ExamOutcome[]; first_attempts_state?: 'available' | 'no_comparison_basis'; all_valid_attempts?: ExamOutcome[]; all_valid_attempts_state?: 'available' | 'no_comparison_basis'; excluded_evidence_count?: number; definition?: string }
type ReceivableBucket = { amount_minor: number; charges: number }
type ReceivablesMetrics = { available: boolean; snapshot_date?: string; timezone?: string; currency?: string; buckets?: Record<'not_due' | 'due_today' | 'overdue_1_30' | 'overdue_31_60' | 'overdue_61_90' | 'overdue_over_90' | 'no_due_date', ReceivableBucket>; total_open_minor?: number; total_open_charges?: number; overdue_minor?: number; overdue_charges?: number; definition?: string }
type CourseCostMetrics = { available: boolean; currency?: string; direct?: { amount_minor: number; entries: number }; shared_unallocated?: { amount_minor: number; entries: number }; direct_by_expense_category?: Array<{ category: string; amount_minor: number; entries: number }>; shared_by_expense_category?: Array<{ category: string; amount_minor: number; entries: number }>; definition?: string }
type DocumentFreshnessCounts = { fresh: number | null; missing: number | null; regeneration_required: number | null; unavailable: number | null }
type FormalDocumentFreshness = { available: boolean; as_of: string; timezone: string; counts_are_non_additive: true; population_count: number | null; document_types: Record<'training_record_card' | 'theory_delivery_journal', DocumentFreshnessCounts>; courses_requiring_regeneration: number | null; courses_both_fresh: number | null; courses_freshness_unavailable: number | null }
type Snapshot<T> = { available: boolean; current?: T; comparison?: T }
type Cockpit = { period: Period; sales: Snapshot<SalesMetrics> | null; finance: Snapshot<FinanceMetrics> | null; capacity: Snapshot<CapacityMetrics> | null; training_outcomes: Snapshot<TrainingOutcomeMetrics> | null; receivables: Snapshot<ReceivablesMetrics> | null; formal_document_freshness: FormalDocumentFreshness | null; course_costs: Snapshot<CourseCostMetrics> | null }
const report = ref<Cockpit | null>(null), from = ref(''), to = ref('')
const loading = ref(false), error = ref('')
const salesLoading = ref(false), financeLoading = ref(false), capacityLoading = ref(false), outcomesLoading = ref(false), receivablesLoading = ref(false), formalFreshnessLoading = ref(false), courseCostsLoading = ref(false)
const salesError = ref(''), financeError = ref(''), capacityError = ref(''), outcomesError = ref(''), receivablesError = ref(''), formalFreshnessError = ref(''), courseCostsError = ref('')
const money = (minor: number | undefined) => new Intl.NumberFormat('pl-PL', { style: 'currency', currency: 'PLN' }).format((minor ?? 0) / 100)
const pct = (current: number | null | undefined, previous: number | null | undefined) => previous === null || previous === undefined || previous === 0 ? 'Brak podstawy do porównania' : ((((current ?? 0) - previous) / Math.abs(previous)) * 100).toFixed(1).replace('.', ',') + '%'
const delta = (current: number | undefined, previous: number | undefined) => (current ?? 0) - (previous ?? 0)
const rateDelta = (current: number | null | undefined, previous: number | null | undefined) => current === null || current === undefined || previous === null || previous === undefined ? 'Brak podstawy do porównania' : ((current - previous) > 0 ? '+' : '') + (current - previous).toFixed(2).replace('.', ',') + ' pp'
const salesAvailable = computed(() => report.value?.sales?.available === true && report.value.sales.current?.available === true)
const financeAvailable = computed(() => report.value?.finance?.available === true && report.value.finance.current?.available === true)
const capacityAvailable = computed(() => report.value?.capacity?.available === true && report.value.capacity.current?.available === true)
const outcomesAvailable = computed(() => report.value?.training_outcomes?.available === true && report.value.training_outcomes.current?.available === true)
const receivablesAvailable = computed(() => report.value?.receivables?.available === true && report.value.receivables.current?.available === true)
const formalFreshnessAvailable = computed(() => report.value?.formal_document_freshness?.available === true)
const courseCostsAvailable = computed(() => report.value?.course_costs?.available === true && report.value.course_costs.current?.available === true)
const receivableBuckets: Array<{ key: keyof NonNullable<ReceivablesMetrics['buckets']>; label: string }> = [
  { key: 'not_due', label: 'Jeszcze niewymagalne' },
  { key: 'due_today', label: 'Termin dzisiaj' },
  { key: 'overdue_1_30', label: 'Zaległe 1–30 dni' },
  { key: 'overdue_31_60', label: 'Zaległe 31–60 dni' },
  { key: 'overdue_61_90', label: 'Zaległe 61–90 dni' },
  { key: 'overdue_over_90', label: 'Zaległe ponad 90 dni' },
  { key: 'no_due_date', label: 'Bez terminu płatności' },
]
const percent = (value: number | null | undefined) => value === null || value === undefined ? 'Brak podstawy do porównania' : value.toFixed(2).replace('.', ',') + '%'
const minutes = (value: number | undefined) => Math.round(value ?? 0).toLocaleString('pl-PL')
onMounted(() => { void load() })
async function load(): Promise<void> {
  error.value = ''
  if ((from.value && !to.value) || (!from.value && to.value)) {
    error.value = 'Wybierz początek i koniec okresu.'
    return
  }
  if (from.value && to.value && from.value > to.value) {
    error.value = 'Data początkowa nie może być późniejsza niż końcowa.'
    return
  }
  loading.value = true
  salesLoading.value = report.value?.sales !== null
  financeLoading.value = report.value?.finance !== null
  capacityLoading.value = report.value?.capacity !== null
  outcomesLoading.value = report.value?.training_outcomes !== null
  receivablesLoading.value = report.value?.receivables !== null
  formalFreshnessLoading.value = report.value?.formal_document_freshness !== null
  courseCostsLoading.value = report.value?.course_costs !== null
  salesError.value = ''; financeError.value = ''; capacityError.value = ''; outcomesError.value = ''; receivablesError.value = ''; formalFreshnessError.value = ''; courseCostsError.value = ''
  try {
    const params = new URLSearchParams()
    if (from.value && to.value) { params.set('from', from.value); params.set('to', to.value) }
    const query = params.size ? '?' + params.toString() : ''
    const result = await api<Cockpit>('/api/v1/owner-cockpit' + query)
    report.value = result.data
    from.value = result.data.period.from; to.value = result.data.period.to
    salesLoading.value = false; financeLoading.value = false; capacityLoading.value = false; outcomesLoading.value = false; receivablesLoading.value = false; formalFreshnessLoading.value = false; courseCostsLoading.value = false
    if (result.data.formal_document_freshness && !result.data.formal_document_freshness.available) formalFreshnessError.value = 'Dane świeżości dokumentów formalnych są chwilowo niedostępne.'
    if (result.data.capacity && result.data.capacity.current?.available === false) capacityError.value = 'Dane obłożenia są chwilowo niedostępne.'
    if (result.data.training_outcomes && result.data.training_outcomes.current?.available === false) outcomesError.value = 'Wyniki egzaminów są chwilowo niedostępne.'
    if (result.data.sales && result.data.sales.current?.available === false) salesError.value = 'Dane CRM są chwilowo niedostępne.'
    if (result.data.finance && result.data.finance.current?.available === false) financeError.value = 'Dane finansowe są chwilowo niedostępne lub używają nieobsługiwanej waluty.'
    if (result.data.receivables && result.data.receivables.current?.available === false) receivablesError.value = 'Dane należności są chwilowo niedostępne lub niespójne.'
    if (result.data.course_costs && result.data.course_costs.current?.available === false) courseCostsError.value = 'Dane kosztów przypisanych do kursów są chwilowo niedostępne lub niespójne.'
  } catch (caught: unknown) {
    error.value = caught instanceof ApiError && caught.status === 422 ? 'Nieprawidłowy zakres dat.' : caught instanceof Error ? caught.message : 'Nie udało się pobrać pulpitu właściciela.'
  } finally { loading.value = false; salesLoading.value = false; financeLoading.value = false; capacityLoading.value = false; outcomesLoading.value = false; receivablesLoading.value = false; formalFreshnessLoading.value = false; courseCostsLoading.value = false }
}
async function retryCapacity(): Promise<void> {
  if (!report.value) return
  capacityLoading.value = true; capacityError.value = ''
  try {
    const params = new URLSearchParams({ from: from.value, to: to.value, domain: 'capacity' })
    const result = await api<Cockpit>('/api/v1/owner-cockpit?' + params.toString())
    report.value = { ...report.value, capacity: result.data.capacity }
    if (result.data.capacity && result.data.capacity.current?.available === false) capacityError.value = 'Dane obłożenia są chwilowo niedostępne.'
  } catch (caught: unknown) { capacityError.value = caught instanceof Error ? caught.message : 'Nie udało się odświeżyć obłożenia.' }
  finally { capacityLoading.value = false }
}
async function retryOutcomes(): Promise<void> {
  if (!report.value) return
  outcomesLoading.value = true; outcomesError.value = ''
  try {
    const params = new URLSearchParams({ from: from.value, to: to.value, domain: 'training_outcomes' })
    const result = await api<Cockpit>('/api/v1/owner-cockpit?' + params.toString())
    report.value = { ...report.value, training_outcomes: result.data.training_outcomes }
    if (result.data.training_outcomes && result.data.training_outcomes.current?.available === false) outcomesError.value = 'Wyniki egzaminów są chwilowo niedostępne.'
  } catch (caught: unknown) { outcomesError.value = caught instanceof Error ? caught.message : 'Nie udało się odświeżyć wyników egzaminów.' }
  finally { outcomesLoading.value = false }
}
async function retryCourseCosts(): Promise<void> {
  if (!report.value || report.value.course_costs === null || courseCostsLoading.value) return
  courseCostsLoading.value = true
  courseCostsError.value = ''
  try {
    const params = new URLSearchParams({ from: from.value, to: to.value, domain: 'course_costs' })
    const result = await api<Cockpit>('/api/v1/owner-cockpit?' + params.toString())
    report.value = { ...report.value, course_costs: result.data.course_costs }
    if (result.data.course_costs && result.data.course_costs.current?.available === false) courseCostsError.value = 'Dane kosztów przypisanych do kursów są chwilowo niedostępne lub niespójne.'
  } catch (caught: unknown) {
    courseCostsError.value = caught instanceof Error ? caught.message : 'Nie udało się odświeżyć kosztów przypisanych do kursów.'
  } finally { courseCostsLoading.value = false }
}
async function retryFormalFreshness(): Promise<void> {
  if (!report.value || report.value.formal_document_freshness === null || formalFreshnessLoading.value) return
  formalFreshnessLoading.value = true
  formalFreshnessError.value = ''
  try {
    const params = new URLSearchParams({ from: from.value, to: to.value, domain: 'formal_document_freshness' })
    const result = await api<Cockpit>('/api/v1/owner-cockpit?' + params.toString())
    report.value = { ...report.value, formal_document_freshness: result.data.formal_document_freshness }
    if (result.data.formal_document_freshness && !result.data.formal_document_freshness.available) formalFreshnessError.value = 'Dane świeżości dokumentów formalnych są chwilowo niedostępne.'
  } catch (caught: unknown) {
    formalFreshnessError.value = caught instanceof Error ? caught.message : 'Nie udało się odświeżyć świeżości dokumentów.'
  } finally { formalFreshnessLoading.value = false }
}
function documentCount(value: number | null): string {
  return value === null ? 'Niedostępne' : value.toLocaleString('pl-PL')
}
async function retryDomain(domain: 'sales' | 'finance' | 'receivables'): Promise<void> {
  if (!report.value) return
  if (domain === 'sales') { salesLoading.value = true; salesError.value = '' }
  else if (domain === 'finance') { financeLoading.value = true; financeError.value = '' }
  else { receivablesLoading.value = true; receivablesError.value = '' }
  try {
    const params = new URLSearchParams({ from: from.value, to: to.value, domain })
    const result = await api<Cockpit>('/api/v1/owner-cockpit?' + params.toString())
    if (domain === 'sales') {
      report.value = { ...report.value, sales: result.data.sales }
      if (result.data.sales && result.data.sales.current?.available === false) salesError.value = 'Dane CRM są chwilowo niedostępne.'
    } else if (domain === 'finance') {
      report.value = { ...report.value, finance: result.data.finance }
      if (result.data.finance && result.data.finance.current?.available === false) financeError.value = 'Dane finansowe są chwilowo niedostępne lub używają nieobsługiwanej waluty.'
    } else {
      report.value = { ...report.value, receivables: result.data.receivables }
      if (result.data.receivables && result.data.receivables.current?.available === false) receivablesError.value = 'Dane należności są chwilowo niedostępne lub niespójne.'
    }
  } catch (caught: unknown) {
    if (domain === 'sales') salesError.value = caught instanceof Error ? caught.message : 'Nie udało się odświeżyć danych CRM.'
    else if (domain === 'finance') financeError.value = caught instanceof Error ? caught.message : 'Nie udało się odświeżyć danych finansowych.'
    else receivablesError.value = caught instanceof Error ? caught.message : 'Nie udało się odświeżyć należności.'
  } finally {
    if (domain === 'sales') salesLoading.value = false
    else if (domain === 'finance') financeLoading.value = false
    else receivablesLoading.value = false
  }
}
</script>
<template>
  <div class="app-shell owner-cockpit">
    <aside class="sidebar">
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
        <a href="/">
          Panel główny
        </a>
        <a
          v-if="report && report.sales !== null"
          href="/sprzedaz"
        >
          CRM sprzedaży
        </a>
        <a href="/kursanci">
          Kursanci
        </a>
        <a href="/kalendarz">
          Kalendarz
        </a>
        <a href="/wydatki">
          Wydatki OSK
        </a>
        <a
          v-if="report && report.finance !== null"
          href="/raporty-finansowe"
        >
          Raporty finansowe
        </a>
        <a
          class="active"
          href="/raporty/wlasciciela"
          aria-current="page"
        >
          Pulpit właściciela
        </a>
      </nav>
      <div class="sidebar-foot">
        CRM · A22.1–A22.4
      </div>
    </aside>

    <main class="workspace owner-cockpit-workspace">
      <header class="workspace-header">
        <div>
          <div class="eyebrow">
            PrawkoNaRaz · OSK
          </div>
          <h1>
            Pulpit właściciela
          </h1>
          <p>
            Porównanie lejka sprzedaży i rzeczywistych przepływów pieniężnych.
          </p>
        </div>
      </header>

      <section
        class="cockpit-period"
        aria-label="Okres raportu"
      >
        <label>
          Od dnia
          <input
            v-model="from"
            type="date"
            data-testid="owner-cockpit-from"
          >
        </label>
        <label>
          Do dnia
          <input
            v-model="to"
            type="date"
            data-testid="owner-cockpit-to"
          >
        </label>
        <button
          class="button primary"
          type="button"
          :disabled="loading"
          @click="load"
        >
          {{ loading ? 'Pobieranie…' : 'Pokaż raport' }}
        </button>
      </section>

      <p
        v-if="error"
        role="alert"
        class="report-error"
      >
        {{ error }}
      </p>
      <section
        v-if="loading && !report"
        class="report-panel"
        role="status"
      >
        Ładowanie pulpitu właściciela…
      </section>

      <template v-if="report">
        <p class="cockpit-meta">
          {{ report.period.from }} – {{ report.period.to }} · poprzedni okres:
          {{ report.period.comparison_from }} – {{ report.period.comparison_to }} ·
          {{ report.period.timezone }}<span
            v-if="financeAvailable"
          >
            · Waluta: {{ report.finance?.current?.currency }}
          </span> · stan na {{ report.period.as_of }}
        </p>

        <section
          v-if="salesAvailable"
          class="cockpit-domain"
          aria-labelledby="cockpit-sales-title"
          data-testid="owner-cockpit-sales"
        >
          <div class="cockpit-domain-head">
            <div>
              <span class="eyebrow">
                Sprzedaż
              </span>
              <h2 id="cockpit-sales-title">
                Lejek CRM
              </h2>
            </div>
            <a
              class="text-link strong"
              href="/sprzedaz"
            >
              Otwórz CRM
            </a>
          </div>

          <p
            v-if="salesLoading"
            role="status"
          >
            Odświeżanie danych CRM…
          </p>
          <div class="cockpit-metrics">
            <article>
              <span>
                Nowe zapytania
              </span>
              <strong>
                {{ report.sales?.current?.acquired }}
              </strong>
              <small>
                Poprzednio: {{ report.sales?.comparison?.acquired ?? 0 }} ·
                zmiana: {{ delta(report.sales?.current?.acquired, report.sales?.comparison?.acquired) }}
              </small>
            </article>
            <article>
              <span>
                Zakwalifikowane
              </span>
              <strong>
                {{ report.sales?.current?.stages?.qualified }}
              </strong>
              <small>
                Poprzednio: {{ report.sales?.comparison?.stages?.qualified ?? 0 }} ·
                zmiana: {{ delta(report.sales?.current?.stages?.qualified, report.sales?.comparison?.stages?.qualified) }} ·
                {{ pct(report.sales?.current?.stages?.qualified, report.sales?.comparison?.stages?.qualified) }}
              </small>
            </article>
            <article>
              <span>
                Wysłane oferty
              </span>
              <strong>
                {{ report.sales?.current?.stages?.offer_sent }}
              </strong>
              <small>
                Poprzednio: {{ report.sales?.comparison?.stages?.offer_sent ?? 0 }} ·
                zmiana: {{ delta(report.sales?.current?.stages?.offer_sent, report.sales?.comparison?.stages?.offer_sent) }} ·
                {{ pct(report.sales?.current?.stages?.offer_sent, report.sales?.comparison?.stages?.offer_sent) }}
              </small>
            </article>
            <article>
              <span>
                Zapisani
              </span>
              <strong>
                {{ report.sales?.current?.stages?.enrolled }}
              </strong>
              <small>
                Poprzednio: {{ report.sales?.comparison?.stages?.enrolled ?? 0 }} ·
                zmiana: {{ delta(report.sales?.current?.stages?.enrolled, report.sales?.comparison?.stages?.enrolled) }} ·
                {{ pct(report.sales?.current?.stages?.enrolled, report.sales?.comparison?.stages?.enrolled) }}
              </small>
            </article>
            <article>
              <span>
                Konwersje
              </span>
              <strong>
                {{ report.sales?.current?.converted }}
              </strong>
              <small>
                Wskaźnik: {{ report.sales?.current?.conversion_rate_percent === null ? 'Brak podstawy do porównania' : String(report.sales?.current?.conversion_rate_percent) + '%' }} ·
                poprzednio: {{ report.sales?.comparison?.conversion_rate_percent === null ? 'Brak podstawy do porównania' : String(report.sales?.comparison?.conversion_rate_percent) + '%' }} ·
                zmiana wskaźnika: {{ rateDelta(report.sales?.current?.conversion_rate_percent, report.sales?.comparison?.conversion_rate_percent) }} ·
                baza: {{ report.sales?.current?.conversion_denominator }} ·
                zmiana: {{ delta(report.sales?.current?.converted, report.sales?.comparison?.converted) }} ·
                {{ pct(report.sales?.current?.converted, report.sales?.comparison?.converted) }}
              </small>
            </article>
          </div>

          <p class="cockpit-delta">
            Zmiana liczby nowych zapytań:
            {{ pct(report.sales?.current?.acquired, report.sales?.comparison?.acquired) }}
          </p>
          <div class="cockpit-breakdowns">
            <div>
              <h3>
                Źródła zapytań
              </h3>
              <ul>
                <li
                  v-for="row in report.sales?.current?.by_source ?? []"
                  :key="String(row.source)"
                >
                  {{ row.source || 'Nieokreślone' }}
                  <strong>
                    {{ row.total }}
                  </strong>
                </li>
                <li v-if="!report.sales?.current?.by_source?.length">
                  Brak zapytań w okresie.
                </li>
              </ul>
            </div>
            <div>
              <h3>
                Kategorie prawa jazdy
              </h3>
              <ul>
                <li
                  v-for="row in report.sales?.current?.by_category ?? []"
                  :key="String(row.code)"
                >
                  {{ row.label || row.code || 'Nieokreślona' }}
                  <strong>
                    {{ row.total }}
                  </strong>
                </li>
                <li v-if="!report.sales?.current?.by_category?.length">
                  Brak zapytań w okresie.
                </li>
              </ul>
            </div>
          </div>
        </section>
        <section
          v-else-if="report.sales !== null"
          class="cockpit-domain"
        >
          <h2>
            Lejek CRM
          </h2>
          <p role="status">
            {{ salesLoading ? 'Odświeżanie danych CRM…' : salesError || 'Dane CRM są niedostępne.' }}
          </p>
          <button
            class="button ghost"
            type="button"
            :disabled="salesLoading"
            @click="retryDomain('sales')"
          >
            Ponów
          </button>
        </section>

        <section
          v-if="capacityAvailable"
          class="cockpit-domain"
          aria-labelledby="cockpit-capacity-title"
          data-testid="owner-cockpit-capacity"
        >
          <div class="cockpit-domain-head">
            <div>
              <span class="eyebrow">
                Grafik
              </span>
              <h2 id="cockpit-capacity-title">
                Obłożenie zapisanych okien dostępności
              </h2>
            </div>
            <a
              class="text-link strong"
              href="/kalendarz"
            >
              Otwórz kalendarz
            </a>
          </div>
          <div class="cockpit-metrics">
            <article>
              <span>
                Instruktorzy
              </span>
              <strong>
                {{ percent(report.capacity?.current?.instructor_slots?.occupancy_percent) }}
              </strong>
              <small>
                {{ minutes(report.capacity?.current?.instructor_slots?.numerator_minutes) }} /
                {{ minutes(report.capacity?.current?.instructor_slots?.denominator_minutes) }} min ·
                poprzednio {{ percent(report.capacity?.comparison?.instructor_slots?.occupancy_percent) }} ·
                zmiana wskaźnika:
                {{ rateDelta(report.capacity?.current?.instructor_slots?.occupancy_percent, report.capacity?.comparison?.instructor_slots?.occupancy_percent) }} ·
                zmiana minut zajętych:
                {{ minutes(delta(report.capacity?.current?.instructor_slots?.numerator_minutes, report.capacity?.comparison?.instructor_slots?.numerator_minutes)) }}
              </small>
            </article>
            <article>
              <span>
                Pojazdy
              </span>
              <strong>
                {{ percent(report.capacity?.current?.vehicle_slots?.occupancy_percent) }}
              </strong>
              <small>
                {{ minutes(report.capacity?.current?.vehicle_slots?.numerator_minutes) }} /
                {{ minutes(report.capacity?.current?.vehicle_slots?.denominator_minutes) }} min ·
                poprzednio {{ percent(report.capacity?.comparison?.vehicle_slots?.occupancy_percent) }} ·
                zmiana wskaźnika:
                {{ rateDelta(report.capacity?.current?.vehicle_slots?.occupancy_percent, report.capacity?.comparison?.vehicle_slots?.occupancy_percent) }} ·
                zmiana minut zajętych:
                {{ minutes(delta(report.capacity?.current?.vehicle_slots?.numerator_minutes, report.capacity?.comparison?.vehicle_slots?.numerator_minutes)) }}
              </small>
            </article>
          </div>
          <p class="cockpit-disclaimer">
            {{ report.capacity?.current?.definition }}
          </p>
        </section>
        <section
          v-else-if="report.capacity !== null"
          class="cockpit-domain"
          data-testid="owner-cockpit-capacity-unavailable"
        >
          <h2>
            Obłożenie zapisanych okien dostępności
          </h2>
          <p role="status">
            {{ capacityLoading ? 'Odświeżanie obłożenia…' : capacityError || 'Dane obłożenia są niedostępne.' }}
          </p>
          <button
            class="button ghost"
            type="button"
            :disabled="capacityLoading"
            @click="retryCapacity"
          >
            Ponów
          </button>
        </section>

        <section
          v-if="outcomesAvailable"
          class="cockpit-domain"
          aria-labelledby="cockpit-outcomes-title"
          data-testid="owner-cockpit-outcomes"
        >
          <div class="cockpit-domain-head">
            <div>
              <span class="eyebrow">
                Szkolenie
              </span>
              <h2 id="cockpit-outcomes-title">
                Wyniki egzaminów wewnętrznych
              </h2>
            </div>
            <a
              class="text-link strong"
              href="/kursanci"
            >
              Otwórz kursantów
            </a>
          </div>
          <h3>
            Pierwsze podejścia
          </h3>
          <div class="cockpit-metrics">
            <article
              v-for="row in report.training_outcomes?.current?.first_attempts ?? []"
              :key="'first-' + row.exam_part + '-' + (row.category ?? 'all')"
            >
              <span>
                {{ row.exam_part === 'theory' ? 'Teoria' : 'Praktyka' }} ·
                {{ row.category || 'Wszystkie kategorie' }}
              </span>
              <strong>
                {{ percent(row.pass_rate_percent) }}
              </strong>
              <small>
                {{ row.passed }} zdanych / {{ row.denominator }} prób ·
                niezdane: {{ row.failed }} · poprzednio:
                {{ percent(report.training_outcomes?.comparison?.first_attempts?.find(item => item.exam_part === row.exam_part && item.category === row.category)?.pass_rate_percent) }} ·
                zmiana wskaźnika:
                {{ rateDelta(row.pass_rate_percent, report.training_outcomes?.comparison?.first_attempts?.find(item => item.exam_part === row.exam_part && item.category === row.category)?.pass_rate_percent) }} ·
                zmiana liczby prób:
                {{ delta(row.denominator, report.training_outcomes?.comparison?.first_attempts?.find(item => item.exam_part === row.exam_part && item.category === row.category)?.denominator) }}
              </small>
            </article>
            <p v-if="!report.training_outcomes?.current?.first_attempts?.length">
              Brak ważnych pierwszych podejść w okresie.
            </p>
          </div>
          <h3>
            Wszystkie ważne podejścia
          </h3>
          <div class="cockpit-metrics">
            <article
              v-for="row in report.training_outcomes?.current?.all_valid_attempts ?? []"
              :key="'all-' + row.exam_part + '-' + (row.category ?? 'all')"
            >
              <span>
                {{ row.exam_part === 'theory' ? 'Teoria' : 'Praktyka' }} ·
                {{ row.category || 'Wszystkie kategorie' }}
              </span>
              <strong>
                {{ percent(row.pass_rate_percent) }}
              </strong>
              <small>
                {{ row.passed }} zdanych / {{ row.denominator }} prób ·
                niezdane: {{ row.failed }} · poprzednio:
                {{ percent(report.training_outcomes?.comparison?.all_valid_attempts?.find(item => item.exam_part === row.exam_part && item.category === row.category)?.pass_rate_percent) }} ·
                zmiana wskaźnika:
                {{ rateDelta(row.pass_rate_percent, report.training_outcomes?.comparison?.all_valid_attempts?.find(item => item.exam_part === row.exam_part && item.category === row.category)?.pass_rate_percent) }} ·
                zmiana liczby prób:
                {{ delta(row.denominator, report.training_outcomes?.comparison?.all_valid_attempts?.find(item => item.exam_part === row.exam_part && item.category === row.category)?.denominator) }}
              </small>
            </article>
            <p v-if="!report.training_outcomes?.current?.all_valid_attempts?.length">
              Brak ważnych podejść w okresie.
            </p>
          </div>
          <p class="cockpit-disclaimer">
            Wyłączone dowody: {{ report.training_outcomes?.current?.excluded_evidence_count ?? 0 }}.
            Wskaźniki są liczone na poziomie prób, nie kursantów.
            Wynik opiera się na niezmiennym zapisie wyniku konkretnej próby.
          </p>
        </section>
        <section
          v-else-if="report.training_outcomes !== null"
          class="cockpit-domain"
          data-testid="owner-cockpit-outcomes-unavailable"
        >
          <h2>
            Wyniki egzaminów wewnętrznych
          </h2>
          <p role="status">
            {{ outcomesLoading ? 'Odświeżanie wyników…' : outcomesError || 'Wyniki egzaminów są niedostępne.' }}
          </p>
          <button
            class="button ghost"
            type="button"
            :disabled="outcomesLoading"
            @click="retryOutcomes"
          >
            Ponów
          </button>
        </section>


        <section
          v-if="receivablesAvailable"
          class="cockpit-domain"
          aria-labelledby="cockpit-receivables-title"
          data-testid="owner-cockpit-receivables"
        >
          <div class="cockpit-domain-head">
            <div>
              <span class="eyebrow">
                Finanse · należności
              </span>
              <h2 id="cockpit-receivables-title">
                Należności — stan na koniec okresu
              </h2>
            </div>
            <a
              class="text-link strong"
              href="/kursanci"
            >
              Otwórz finanse kursantów
            </a>
          </div>
          <p
            v-if="receivablesLoading"
            role="status"
          >
            Odświeżanie należności…
          </p>
          <p class="cockpit-disclaimer">
            Stan na {{ report.receivables?.current?.snapshot_date }} · {{ report.receivables?.current?.timezone }} ·
            porównanie na {{ report.receivables?.comparison?.snapshot_date }}.
          </p>
          <div class="cockpit-metrics">
            <article>
              <span>Otwarte należności</span>
              <strong>{{ money(report.receivables?.current?.total_open_minor) }}</strong>
              <small>
                {{ report.receivables?.current?.total_open_charges ?? 0 }} należności · poprzednio
                {{ money(report.receivables?.comparison?.total_open_minor) }} / {{ report.receivables?.comparison?.total_open_charges ?? 0 }} · zmiana
                {{ money(delta(report.receivables?.current?.total_open_minor, report.receivables?.comparison?.total_open_minor)) }} ·
                {{ delta(report.receivables?.current?.total_open_charges, report.receivables?.comparison?.total_open_charges) }} należności ·
                {{ pct(report.receivables?.current?.total_open_minor, report.receivables?.comparison?.total_open_minor) }}
              </small>
            </article>
            <article>
              <span>Przeterminowane</span>
              <strong>{{ money(report.receivables?.current?.overdue_minor) }}</strong>
              <small>
                {{ report.receivables?.current?.overdue_charges ?? 0 }} należności · poprzednio
                {{ money(report.receivables?.comparison?.overdue_minor) }} / {{ report.receivables?.comparison?.overdue_charges ?? 0 }} · zmiana
                {{ money(delta(report.receivables?.current?.overdue_minor, report.receivables?.comparison?.overdue_minor)) }} ·
                {{ delta(report.receivables?.current?.overdue_charges, report.receivables?.comparison?.overdue_charges) }} należności ·
                {{ pct(report.receivables?.current?.overdue_minor, report.receivables?.comparison?.overdue_minor) }}
              </small>
            </article>
          </div>
          <div class="cockpit-breakdowns">
            <div>
              <h3>Struktura należności</h3>
              <ul>
                <li
                  v-for="bucket in receivableBuckets"
                  :key="bucket.key"
                >
                  {{ bucket.label }}
                  <strong>
                    {{ money(report.receivables?.current?.buckets?.[bucket.key]?.amount_minor) }}
                    · {{ report.receivables?.current?.buckets?.[bucket.key]?.charges ?? 0 }}
                  </strong>
                </li>
              </ul>
            </div>
            <div>
              <h3>Zmiana względem poprzedniego okresu</h3>
              <ul>
                <li
                  v-for="bucket in receivableBuckets"
                  :key="'delta-' + bucket.key"
                >
                  {{ bucket.label }}
                  <strong>
                    {{ money(delta(report.receivables?.current?.buckets?.[bucket.key]?.amount_minor, report.receivables?.comparison?.buckets?.[bucket.key]?.amount_minor)) }} ·
                    {{ delta(report.receivables?.current?.buckets?.[bucket.key]?.charges, report.receivables?.comparison?.buckets?.[bucket.key]?.charges) }} należności ·
                    {{ pct(report.receivables?.current?.buckets?.[bucket.key]?.amount_minor, report.receivables?.comparison?.buckets?.[bucket.key]?.amount_minor) }}
                  </strong>
                </li>
              </ul>
            </div>
          </div>
          <p class="cockpit-disclaimer">
            {{ report.receivables?.current?.definition }}
            Nie pokazujemy danych pojedynczych kursantów ani uruchamiamy przypomnień.
          </p>
        </section>
        <section
          v-else-if="report.receivables !== null"
          class="cockpit-domain"
          data-testid="owner-cockpit-receivables-unavailable"
        >
          <h2>Należności</h2>
          <p role="status">
            {{ receivablesLoading ? 'Odświeżanie należności…' : receivablesError || 'Dane należności są niedostępne.' }}
          </p>
          <button
            class="button ghost"
            type="button"
            :disabled="receivablesLoading"
            @click="retryDomain('receivables')"
          >
            Ponów
          </button>
        </section>

        <section
          v-if="courseCostsAvailable"
          class="cockpit-domain"
          aria-labelledby="cockpit-course-costs-title"
          data-testid="owner-cockpit-course-costs"
        >
          <div class="cockpit-domain-head">
            <div>
              <span class="eyebrow">
                Finanse · szkolenie
              </span>
              <h2 id="cockpit-course-costs-title">
                Koszty przypisane do kursów
              </h2>
            </div>
            <a
              class="text-link strong"
              href="/wydatki"
            >
              Ewidencja wydatków
            </a>
          </div>
          <div class="cockpit-metrics">
            <article>
              <span>
                Koszty bezpośrednio przypisane
              </span>
              <strong>
                {{ money(report?.course_costs?.current?.direct?.amount_minor) }}
              </strong>
              <small>
                Poprzednio: {{ money(report?.course_costs?.comparison?.direct?.amount_minor) }} ·
                zmiana: {{ money(delta(report?.course_costs?.current?.direct?.amount_minor, report?.course_costs?.comparison?.direct?.amount_minor)) }}
              </small>
              <small>
                Wpisy: {{ report?.course_costs?.current?.direct?.entries ?? 0 }}
              </small>
            </article>
            <article>
              <span>
                Koszty wspólne — bez alokacji
              </span>
              <strong>
                {{ money(report?.course_costs?.current?.shared_unallocated?.amount_minor) }}
              </strong>
              <small>
                Poprzednio: {{ money(report?.course_costs?.comparison?.shared_unallocated?.amount_minor) }} ·
                zmiana: {{ money(delta(report?.course_costs?.current?.shared_unallocated?.amount_minor, report?.course_costs?.comparison?.shared_unallocated?.amount_minor)) }}
              </small>
              <small>
                Wpisy: {{ report?.course_costs?.current?.shared_unallocated?.entries ?? 0 }}
              </small>
            </article>
          </div>
          <div class="cockpit-breakdowns">
            <div>
              <h3>
                Koszty bezpośrednie według kategorii wydatku
              </h3>
              <ul>
                <li
                  v-for="row in report?.course_costs?.current?.direct_by_expense_category ?? []"
                  :key="row.category"
                >
                  {{ row.category }}
                  <strong>
                    {{ money(row.amount_minor) }} · {{ row.entries }}
                  </strong>
                </li>
                <li v-if="!report?.course_costs?.current?.direct_by_expense_category?.length">
                  Brak bezpośrednio przypisanych kosztów w okresie.
                </li>
              </ul>
            </div>
            <div>
              <h3>
                Koszty wspólne według kategorii
              </h3>
              <ul>
                <li
                  v-for="row in report?.course_costs?.current?.shared_by_expense_category ?? []"
                  :key="row.category"
                >
                  {{ row.category }}
                  <strong>
                    {{ money(row.amount_minor) }} · {{ row.entries }}
                  </strong>
                </li>
                <li v-if="!report?.course_costs?.current?.shared_by_expense_category?.length">
                  Brak kosztów wspólnych w okresie.
                </li>
              </ul>
            </div>
          </div>
          <p class="cockpit-disclaimer">
            {{ report?.course_costs?.current?.definition }}
            Zestawienie nie ujawnia danych kursantów ani identyfikatorów kursów.
          </p>
        </section>
        <section
          v-else-if="report?.course_costs !== null"
          class="cockpit-domain"
          data-testid="owner-cockpit-course-costs-unavailable"
        >
          <h2>
            Koszty przypisane do kursów
          </h2>
          <p role="status">
            {{ courseCostsLoading ? 'Odświeżanie kosztów kursów…' : courseCostsError || 'Dane kosztów przypisanych do kursów są niedostępne.' }}
          </p>
          <button
            class="button ghost"
            type="button"
            :disabled="courseCostsLoading"
            @click="retryCourseCosts"
          >
            Ponów
          </button>
        </section>

        <section
          v-if="formalFreshnessAvailable"
          class="cockpit-domain"
          aria-labelledby="cockpit-document-freshness-title"
          data-testid="owner-cockpit-document-freshness"
        >
          <div class="cockpit-domain-head">
            <div>
              <span class="eyebrow">
                Szkolenie · dokumenty
              </span>
              <h2 id="cockpit-document-freshness-title">
                Świeżość dokumentów formalnych
              </h2>
            </div>
            <a
              class="text-link strong"
              href="/kursanci"
            >
              Otwórz kursantów
            </a>
          </div>
          <p class="cockpit-disclaimer">
            Aktywne kursy: {{ documentCount(report?.formal_document_freshness?.population_count ?? null) }} ·
            stan na {{ report?.formal_document_freshness?.as_of }} · {{ report?.formal_document_freshness?.timezone }}.
            Liczniki dokumentów i kursów nakładają się i nie sumują się do populacji.
          </p>
          <div class="cockpit-breakdowns">
            <div>
              <h3>
                Karta przeprowadzonych zajęć
              </h3>
              <ul>
                <li>
                  Aktualne
                  <strong>{{ documentCount(report?.formal_document_freshness?.document_types.training_record_card.fresh ?? null) }}</strong>
                </li>
                <li>
                  Brak dokumentu
                  <strong>{{ documentCount(report?.formal_document_freshness?.document_types.training_record_card.missing ?? null) }}</strong>
                </li>
                <li>
                  Wymaga odtworzenia
                  <strong>{{ documentCount(report?.formal_document_freshness?.document_types.training_record_card.regeneration_required ?? null) }}</strong>
                </li>
                <li>
                  Niedostępne
                  <strong>{{ documentCount(report?.formal_document_freshness?.document_types.training_record_card.unavailable ?? null) }}</strong>
                </li>
              </ul>
            </div>
            <div>
              <h3>
                Dziennik zajęć teoretycznych
              </h3>
              <ul>
                <li>
                  Aktualny
                  <strong>{{ documentCount(report?.formal_document_freshness?.document_types.theory_delivery_journal.fresh ?? null) }}</strong>
                </li>
                <li>
                  Brak dokumentu
                  <strong>{{ documentCount(report?.formal_document_freshness?.document_types.theory_delivery_journal.missing ?? null) }}</strong>
                </li>
                <li>
                  Wymaga odtworzenia
                  <strong>{{ documentCount(report?.formal_document_freshness?.document_types.theory_delivery_journal.regeneration_required ?? null) }}</strong>
                </li>
                <li>
                  Niedostępne
                  <strong>{{ documentCount(report?.formal_document_freshness?.document_types.theory_delivery_journal.unavailable ?? null) }}</strong>
                </li>
              </ul>
            </div>
          </div>
          <div class="cockpit-metrics">
            <article>
              <span>
                Kursy wymagające sprawdzenia lub odtworzenia
              </span>
              <strong>{{ documentCount(report?.formal_document_freshness?.courses_requiring_regeneration ?? null) }}</strong>
            </article>
            <article>
              <span>
                Kursy z oboma aktualnymi dokumentami
              </span>
              <strong>{{ documentCount(report?.formal_document_freshness?.courses_both_fresh ?? null) }}</strong>
            </article>
            <article>
              <span>
                Kursy z niedostępną oceną świeżości
              </span>
              <strong>{{ documentCount(report?.formal_document_freshness?.courses_freshness_unavailable ?? null) }}</strong>
            </article>
          </div>
          <p class="cockpit-disclaimer">
            Stan świeżości porównuje aktualne źródła z ostatnią zatwierdzoną, niezmienną rewizją.
            Wymaga przeglądu w istniejącym module dokumentów; ten raport niczego nie zatwierdza, nie generuje ani nie dostarcza.
          </p>
        </section>
        <section
          v-else-if="report?.formal_document_freshness !== null"
          class="cockpit-domain"
          data-testid="owner-cockpit-document-freshness-unavailable"
        >
          <h2>
            Świeżość dokumentów formalnych
          </h2>
          <p role="status">
            {{ formalFreshnessLoading ? 'Odświeżanie świeżości dokumentów…' : formalFreshnessError || 'Dane świeżości dokumentów są niedostępne.' }}
          </p>
          <button
            class="button ghost"
            type="button"
            :disabled="formalFreshnessLoading"
            @click="retryFormalFreshness"
          >
            Ponów
          </button>
        </section>

        <section
          v-if="financeAvailable"
          class="cockpit-domain"
          aria-labelledby="cockpit-finance-title"
          data-testid="owner-cockpit-finance"
        >
          <div class="cockpit-domain-head">
            <div>
              <span class="eyebrow">
                Finanse
              </span>
              <h2 id="cockpit-finance-title">
                Przepływy pieniężne
              </h2>
            </div>
            <a
              class="text-link strong"
              href="/raporty-finansowe"
            >
              Raport finansowy
            </a>
          </div>

          <p
            v-if="financeLoading"
            role="status"
          >
            Odświeżanie danych finansowych…
          </p>
          <div class="cockpit-metrics">
            <article>
              <span>
                Otrzymane wpłaty
              </span>
              <strong>
                {{ money(report.finance?.current?.received_minor) }}
              </strong>
              <small>
                Poprzednio: {{ money(report.finance?.comparison?.received_minor) }} ·
                zmiana: {{ money(delta(report.finance?.current?.received_minor, report.finance?.comparison?.received_minor)) }} ·
                {{ pct(report.finance?.current?.received_minor, report.finance?.comparison?.received_minor) }}
              </small>
            </article>
            <article>
              <span>
                Zarejestrowane wydatki
              </span>
              <strong>
                {{ money(report.finance?.current?.recorded_expenses_minor) }}
              </strong>
              <small>
                Poprzednio: {{ money(report.finance?.comparison?.recorded_expenses_minor) }} ·
                zmiana: {{ money(delta(report.finance?.current?.recorded_expenses_minor, report.finance?.comparison?.recorded_expenses_minor)) }} ·
                {{ pct(report.finance?.current?.recorded_expenses_minor, report.finance?.comparison?.recorded_expenses_minor) }}
              </small>
            </article>
            <article>
              <span>
                Przepływ netto
              </span>
              <strong>
                {{ money(report.finance?.current?.net_cash_flow_minor) }}
              </strong>
              <small>
                Poprzednio: {{ money(report.finance?.comparison?.net_cash_flow_minor) }} ·
                zmiana: {{ money(delta(report.finance?.current?.net_cash_flow_minor, report.finance?.comparison?.net_cash_flow_minor)) }} ·
                {{ pct(report.finance?.current?.net_cash_flow_minor, report.finance?.comparison?.net_cash_flow_minor) }}
              </small>
            </article>
          </div>

          <div class="cockpit-breakdowns">
            <div>
              <h3>
                Wydatki według kategorii
              </h3>
              <ul>
                <li
                  v-for="row in report.finance?.current?.expenses_by_category ?? []"
                  :key="row.category"
                >
                  {{ row.category }}
                  <strong>
                    {{ money(row.amount_minor) }} · {{ row.entries }}
                  </strong>
                </li>
                <li v-if="!report.finance?.current?.expenses_by_category?.length">
                  Brak wydatków w okresie.
                </li>
              </ul>
            </div>
          </div>
          <p class="cockpit-disclaimer">
            Wpłaty oznaczają faktycznie otrzymane płatności, a wydatki — zarejestrowane koszty.
            Przepływ netto nie jest zyskiem księgowym ani sprawozdaniem finansowym.
          </p>
        </section>
        <section
          v-else-if="report.finance !== null"
          class="cockpit-domain"
        >
          <h2>
            Finanse
          </h2>
          <p role="status">
            {{ financeLoading ? 'Odświeżanie danych finansowych…' : financeError || 'Dane finansowe są niedostępne.' }}
          </p>
          <button
            class="button ghost"
            type="button"
            :disabled="financeLoading"
            @click="retryDomain('finance')"
          >
            Ponów
          </button>
        </section>
      </template>
    </main>
  </div>
</template>

<style scoped>
.owner-cockpit-workspace {
  max-width: 1440px;
}
.cockpit-period {
  display: flex;
  flex-wrap: wrap;
  align-items: end;
  gap: 1rem;
  margin: 1.5rem 0;
  padding: 1rem;
  background: var(--surface, #fff);
  border: 1px solid var(--border, #ddd);
  border-radius: 14px;
}
.cockpit-period label {
  display: grid;
  gap: .35rem;
  font-size: .875rem;
}
.cockpit-period input {
  min-height: 42px;
  padding: .45rem .65rem;
  border: 1px solid var(--border, #ccc);
  border-radius: 8px;
}
.cockpit-meta {
  color: var(--muted, #666);
  font-size: .875rem;
  margin: 1rem 0;
}
.cockpit-domain {
  margin: 1.25rem 0;
  padding: 1.25rem;
  border: 1px solid var(--border, #ddd);
  border-radius: 16px;
  background: var(--surface, #fff);
}
.cockpit-domain-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  margin-bottom: 1rem;
}
.cockpit-domain h2 {
  margin: .25rem 0;
  font-size: 1.35rem;
}
.cockpit-domain h3 {
  font-size: 1rem;
  margin: .5rem 0;
}
.cockpit-metrics {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
  gap: .75rem;
}
.cockpit-metrics article {
  display: grid;
  gap: .4rem;
  padding: 1rem;
  border: 1px solid var(--border, #ddd);
  border-radius: 12px;
}
.cockpit-metrics article span,
.cockpit-metrics small {
  color: var(--muted, #666);
  font-size: .82rem;
}
.cockpit-metrics strong {
  font-size: 1.55rem;
}
.cockpit-breakdowns {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
  gap: 1rem;
  margin-top: 1rem;
}
.cockpit-breakdowns ul {
  list-style: none;
  padding: 0;
  margin: 0;
}
.cockpit-breakdowns li {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
  padding: .45rem 0;
  border-bottom: 1px solid var(--border, #eee);
}
.cockpit-delta,
.cockpit-disclaimer {
  color: var(--muted, #666);
  font-size: .85rem;
  margin: .9rem 0 0;
}
@media (max-width: 640px) {
  .cockpit-domain {
    padding: .85rem;
  }
  .cockpit-domain-head {
    align-items: flex-start;
  }
}
</style>
