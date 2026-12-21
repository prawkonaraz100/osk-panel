<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type MonthlyRow = { month: string; received_minor: number; expenses_minor: number; net_cash_flow_minor: number }
type CategoryRow = { category: string; amount_minor: number; entries: number }
type CourseExpenseRow = { course_enrollment_id: string; course_label: string; amount_minor: number; entries: number }
type CourseOption = { id: string; label: string }
type CourseExpenseReport = { course: { id: string; started_at: string }; period: { from: string; to: string; timezone: 'Europe/Warsaw' }; currency: 'PLN'; direct_expenses: { amount_minor: number; entries: number }; shared_expenses: { amount_minor: number; entries: number }; allocation: 'forbidden'; definitions: { direct_expenses: string; shared_expenses: string } }
type Report = {
  period: { from: string; to: string; timezone: 'Europe/Warsaw' }
  currency: 'PLN'
  received: { amount_minor: number }
  expenses: { amount_minor: number }
  unassigned_expenses: { amount_minor: number; entries: number }
  expenses_by_course: CourseExpenseRow[]
  net_cash_flow: { amount_minor: number }
  monthly: MonthlyRow[]
  expenses_by_category: CategoryRow[]
  definitions: { received: string; expenses: string; net_cash_flow: string }
}
type Period = { from: string; to: string }

const categoryLabels: Record<string, string> = {
  fuel: 'Paliwo', vehicle_service: 'Serwis pojazdów', payroll: 'Wynagrodzenia',
  leasing: 'Leasing', insurance: 'Ubezpieczenia', rent: 'Czynsz i media',
  marketing: 'Marketing', other: 'Pozostałe',
}
const period = ref<Period>(defaultPeriod())
const report = ref<Report | null>(null)
const loading = ref(false)
const error = ref('')
const notice = ref('')
const courseOptions = ref<CourseOption[]>([])
const selectedCourseId = ref('')
const courseExpenseReport = ref<CourseExpenseReport | null>(null)

const maxMonthly = computed(() => Math.max(1, ...((report.value?.monthly ?? []).flatMap(row => [row.received_minor, row.expenses_minor]))))
const maxCategory = computed(() => Math.max(1, ...(report.value?.expenses_by_category ?? []).map(row => row.amount_minor)))
const netPositive = computed(() => (report.value?.net_cash_flow.amount_minor ?? 0) >= 0)

onMounted(() => { void loadReport(); void loadCourseOptions() })

function defaultPeriod(): Period {
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
  return { from: today.slice(0, 4) + '-01-01', to: today }
}
function money(minor: number): string {
  return new Intl.NumberFormat('pl-PL', { style: 'currency', currency: 'PLN' }).format(minor / 100)
}
function monthLabel(value: string): string {
  const [year, month] = value.split('-').map(Number)
  return new Intl.DateTimeFormat('pl-PL', { month: 'short', year: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(year, month - 1, 1)))
}
function categoryLabel(value: string): string { return categoryLabels[value] ?? 'Pozostałe' }

async function loadCourseOptions(): Promise<void> {
  try { courseOptions.value = (await api<CourseOption[]>('/api/v1/organization-expenses/course-options')).data }
  catch { courseOptions.value = [] }
}
async function loadCourseExpenseReport(): Promise<void> {
  if (!selectedCourseId.value) { courseExpenseReport.value = null; return }
  const params = new URLSearchParams({ from: period.value.from, to: period.value.to })
  try {
    courseExpenseReport.value = (await api<CourseExpenseReport>('/api/v1/organization/financial-report/courses/' + encodeURIComponent(selectedCourseId.value) + '/expenses?' + params.toString())).data
  } catch (caught: unknown) {
    courseExpenseReport.value = null
    error.value = caught instanceof Error ? caught.message : 'Nie udało się pobrać finansów kursu.'
  }
}
async function loadReport(): Promise<void> {
  error.value = ''
  notice.value = ''
  if (!period.value.from || !period.value.to) { error.value = 'Wybierz początek i koniec okresu.'; return }
  if (period.value.from > period.value.to) { error.value = 'Data początkowa nie może być późniejsza niż końcowa.'; return }
  const days = (Date.parse(period.value.to + 'T00:00:00Z') - Date.parse(period.value.from + 'T00:00:00Z')) / 86400000
  if (days > 730) { error.value = 'Zakres raportu nie może przekraczać 731 dni.'; return }
  loading.value = true
  try {
    const params = new URLSearchParams({ from: period.value.from, to: period.value.to })
    report.value = (await api<Report>('/api/v1/organization/financial-report?' + params.toString())).data
    if (selectedCourseId.value) await loadCourseExpenseReport()
  } catch (caught: unknown) {
    report.value = null
    if (caught instanceof ApiError && caught.status === 403) error.value = 'Nie masz uprawnień do wyświetlenia raportów finansowych tej szkoły.'
    else if (caught instanceof ApiError && caught.status === 422) error.value = 'Wybrany okres jest nieprawidłowy. Sprawdź daty i spróbuj ponownie.'
    else error.value = caught instanceof Error ? caught.message : 'Nie udało się pobrać raportu finansowego.'
  } finally { loading.value = false }
}
function csvCell(value: string | number): string {
  const safe = String(value).replace(/[\r\n]+/g, ' ').replace(/"/g, '""')
  return '"' + safe + '"'
}
function exportCsv(): void {
  if (!report.value) return
  const rows: (string | number)[][] = [
    ['Raport finansowy OSK', 'PLN'],
    ['Okres od', report.value.period.from],
    ['Okres do', report.value.period.to],
    ['Strefa czasowa', report.value.period.timezone],
    [],
    ['Podsumowanie', 'Kwota PLN'],
    ['Otrzymane wpłaty', report.value.received.amount_minor / 100],
    ['Zarejestrowane wydatki', report.value.expenses.amount_minor / 100],
    ['Przepływ netto', report.value.net_cash_flow.amount_minor / 100],
    [],
    ['Miesiąc', 'Wpłaty PLN', 'Wydatki PLN', 'Przepływ netto PLN'],
    ...report.value.monthly.map(row => [row.month, row.received_minor / 100, row.expenses_minor / 100, row.net_cash_flow_minor / 100]),
    [],
    ['Kategoria wydatku', 'Kwota PLN', 'Liczba wpisów'],
    ...report.value.expenses_by_category.map(row => [categoryLabel(row.category), row.amount_minor / 100, row.entries]),
    [],
    ['Informacja', 'Raport przepływów pieniężnych, nie rachunek zysków i strat ani sprawozdanie księgowe.'],
  ]
  const csv = '\uFEFF' + rows.map(row => row.map(value => csvCell(value ?? '')).join(';')).join('\r\n')
  const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }))
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = 'raport-finansowy-osk-' + report.value.period.from + '-' + report.value.period.to + '.csv'
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
  URL.revokeObjectURL(url)
  notice.value = 'Przygotowano eksport CSV raportu.'
}
</script>

<template>
  <div class="app-shell">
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
        <a href="/">Panel główny</a>
        <a href="/kursanci">Kursanci</a>
        <a href="/licencje/panel">Licencje</a>
        <a href="/egzamin-wewnetrzny/panel">Egzaminy</a>
        <a href="/kalendarz">Kalendarz</a>
        <a href="/wydatki">Wydatki OSK</a>
        <a
          class="active"
          href="/raporty-finansowe"
          aria-current="page"
        >
          Raporty finansowe
        </a>
        <a href="/historia-zakupow">Historia zakupów</a>
        <a href="/ustawienia">Ustawienia</a>
      </nav>
      <div class="sidebar-foot">
        Stage 5 · Core v1
      </div>
    </aside>
    <main class="workspace finance-report-workspace">
      <header class="workspace-header">
        <div>
          <div class="eyebrow">
            PrawkoNaRaz · OSK
          </div>
          <h1>
            Raporty finansowe
          </h1>
          <p class="report-intro">
            Zestawienie rzeczywistych wpłat kursantów i zarejestrowanych wydatków szkoły.
          </p>
        </div>
        <button
          class="button ghost"
          type="button"
          :disabled="loading || !report"
          @click="exportCsv"
        >
          Eksportuj CSV
        </button>
      </header>

      <section
        class="report-period"
        aria-label="Okres raportu"
      >
        <label>
          Od dnia
          <input
            v-model="period.from"
            type="date"
            data-testid="report-from"
          >
        </label>
        <label>
          Do dnia
          <input
            v-model="period.to"
            type="date"
            data-testid="report-to"
          >
        </label>
        <button
          class="button primary"
          type="button"
          :disabled="loading"
          @click="loadReport"
        >
          {{ loading ? 'Pobieranie…' : 'Pokaż raport' }}
        </button>
      </section>

      <p
        v-if="notice"
        class="report-notice"
        role="status"
      >
        {{ notice }}
      </p>
      <p
        v-if="error"
        class="report-error"
        role="alert"
      >
        {{ error }}
      </p>
      <section
        v-if="loading && !report"
        class="report-panel"
        role="status"
      >
        Ładowanie raportu finansowego…
      </section>
      <section
        v-else-if="!report && !error"
        class="report-panel"
      >
        Wybierz okres, aby wyświetlić raport.
      </section>
      <template v-if="report">
        <div class="report-meta">
          Okres {{ report.period.from }} – {{ report.period.to }} · strefa {{ report.period.timezone }}
        </div>
        <section
          class="report-kpis"
          aria-label="Podsumowanie finansowe"
        >
          <article>
            <span>
              Otrzymane wpłaty
            </span>
            <strong data-testid="report-received">
              {{ money(report.received.amount_minor) }}
            </strong>
            <small>
              Faktycznie zarejestrowane wpłaty
            </small>
          </article>
          <article>
            <span>
              Wydatki OSK
            </span>
            <strong data-testid="report-expenses">
              {{ money(report.expenses.amount_minor) }}
            </strong>
            <small>
              Aktywne wpisy ewidencji wydatków
            </small>
          </article>
          <article :class="netPositive ? 'positive' : 'negative'">
            <span>
              Przepływ pieniężny netto
            </span>
            <strong data-testid="report-net">
              {{ money(report.net_cash_flow.amount_minor) }}
            </strong>
            <small>
              Wpłaty pomniejszone o wydatki
            </small>
          </article>
        </section>

        <section class="report-panel">
          <header class="report-section-heading">
            <div>
              <span class="section-kicker">
                Trend w czasie
              </span>
              <h2>
                Wpłaty i wydatki miesięcznie
              </h2>
            </div>
            <span class="report-unit">
              PLN
            </span>
          </header>
          <p
            v-if="!report.monthly.length"
            class="report-empty"
          >
            Brak danych w wybranym okresie.
          </p>
          <div
            v-else
            class="monthly-chart"
            data-testid="monthly-chart"
          >
            <div
              v-for="row in report.monthly"
              :key="row.month"
              class="month-column"
            >
              <div class="bar-pair">
                <div
                  class="bar-track"
                  :title="'Wpłaty: ' + money(row.received_minor)"
                >
                  <span
                    class="bar received"
                    :style="{ height: (row.received_minor / maxMonthly * 100) + '%' }"
                  />
                </div>
                <div
                  class="bar-track"
                  :title="'Wydatki: ' + money(row.expenses_minor)"
                >
                  <span
                    class="bar spent"
                    :style="{ height: (row.expenses_minor / maxMonthly * 100) + '%' }"
                  />
                </div>
              </div>
              <strong>
                {{ monthLabel(row.month) }}
              </strong>
              <small>
                Netto {{ money(row.net_cash_flow_minor) }}
              </small>
            </div>
          </div>
          <div class="chart-legend">
            <span>
              <i class="legend-dot received-dot" />
              Wpłaty
            </span>
            <span>
              <i class="legend-dot spent-dot" />
              Wydatki
            </span>
          </div>
        </section>

        <section
          class="report-panel"
          data-testid="course-expense-report"
        >
          <header class="report-section-heading">
            <div>
              <span class="section-kicker">Finanse kursu</span>
              <h2>Wydatki przypisane bezpośrednio</h2>
            </div>
            <span class="report-unit">PLN</span>
          </header>
          <label>
            Wybierz kurs
            <select
              v-model="selectedCourseId"
              @change="loadCourseExpenseReport"
            >
              <option value="">Wybierz kurs…</option>
              <option
                v-for="course in courseOptions"
                :key="course.id"
                :value="course.id"
              >
                {{ course.label }}
              </option>
            </select>
          </label>
          <div
            v-if="courseExpenseReport"
            class="category-list"
          >
            <div class="category-row">
              <div class="category-label">
                <strong>Wydatki tego kursu</strong>
                <span>{{ courseExpenseReport.direct_expenses.entries }} wpisów</span>
                <b>{{ money(courseExpenseReport.direct_expenses.amount_minor) }}</b>
              </div>
            </div>
            <div class="category-row">
              <div class="category-label">
                <strong>Koszty wspólne OSK — osobno</strong>
                <span>{{ courseExpenseReport.shared_expenses.entries }} wpisów w całym OSK</span>
                <b>{{ money(courseExpenseReport.shared_expenses.amount_minor) }}</b>
              </div>
            </div>
            <p class="report-empty">
              Koszty wspólne nie są doliczane do sumy kursu ani rozdzielane między kursy.
            </p>
          </div>
          <p
            v-else
            class="report-empty"
          >
            Wybierz kurs, aby zobaczyć jego bezpośrednie wydatki oraz oddzielne koszty wspólne OSK.
          </p>
        </section>

        <section
          class="report-panel"
          data-testid="expense-attribution"
        >
          <header class="report-section-heading">
            <div>
              <span class="section-kicker">Przypisanie kosztów</span>
              <h2>Koszty kursowe i wspólne</h2>
            </div>
            <span class="report-unit">PLN</span>
          </header>
          <div class="category-list">
            <div class="category-row">
              <div class="category-label">
                <strong>Koszty wspólne — bez przypisania</strong>
                <span>{{ report.unassigned_expenses.entries }} wpisów</span>
                <b
                  data-testid="unassigned-expenses"
                >{{ money(report.unassigned_expenses.amount_minor) }}</b>
              </div>
            </div>
            <div
              v-for="row in report.expenses_by_course"
              :key="row.course_enrollment_id"
              class="category-row"
            >
              <div class="category-label">
                <strong>{{ row.course_label }}</strong>
                <span>{{ row.entries }} wpisów</span>
                <b>{{ money(row.amount_minor) }}</b>
              </div>
            </div>
            <p
              v-if="report.expenses_by_course.length === 0 && report.unassigned_expenses.entries === 0"
              class="report-empty"
            >
              Brak wydatków w wybranym okresie.
            </p>
          </div>
          <p class="report-empty">
            Wydatki kursowe są przypisywane bezpośrednio. Koszty wspólne nie są rozdzielane ani alokowane do kursów.
          </p>
        </section>

        <section class="report-panel">
          <header class="report-section-heading">
            <div>
              <span class="section-kicker">
                Struktura kosztów
              </span>
              <h2>
                Wydatki według kategorii
              </h2>
            </div>
            <span class="report-unit">
              PLN
            </span>
          </header>
          <p
            v-if="!report.expenses_by_category.length"
            class="report-empty"
          >
            Brak aktywnych wydatków w wybranym okresie.
          </p>
          <div
            v-else
            class="category-list"
            data-testid="category-breakdown"
          >
            <div
              v-for="row in report.expenses_by_category"
              :key="row.category"
              class="category-row"
            >
              <div class="category-label">
                <strong>
                  {{ categoryLabel(row.category) }}
                </strong>
                <span>
                  {{ row.entries }} {{ row.entries === 1 ? 'wpis' : 'wpisów' }}
                </span>
                <b>
                  {{ money(row.amount_minor) }}
                </b>
              </div>
              <div class="category-track">
                <span :style="{ width: (row.amount_minor / maxCategory * 100) + '%' }" />
              </div>
            </div>
          </div>
        </section>
        <p class="report-disclaimer">
          <strong>
            Ważne:
          </strong>
          {{ report.definitions.net_cash_flow }} Dane odzwierciedlają ewidencję w systemie i nie zastępują księgowości.
        </p>
      </template>
    </main>
  </div>
</template>

<style scoped>
.finance-report-workspace { width: min(1540px, 100%); }
.report-intro { max-width: 720px; margin: 8px 0 0; color: var(--muted); }
.report-period { display: flex; align-items: end; gap: 14px; flex-wrap: wrap; padding: 18px; border: 1px solid var(--line); border-radius: 12px; background: var(--surface); }
.report-period label { display: grid; gap: 6px; min-width: 190px; color: var(--muted); font-size: 12px; font-weight: 650; }
.report-period input { min-height: 42px; padding: 9px 11px; border: 1px solid var(--line); border-radius: 8px; background: #fff; color: var(--text); font: inherit; }
.report-meta { margin: 18px 0 10px; color: var(--muted); font-size: 12px; }
.report-kpis { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin-bottom: 16px; }
.report-kpis article { min-width: 0; display: grid; gap: 8px; padding: 20px; border: 1px solid var(--line); border-radius: 12px; background: var(--surface); }
.report-kpis article > span { color: var(--muted); font-size: 12px; font-weight: 650; }
.report-kpis strong { font-size: clamp(20px, 2.4vw, 29px); font-variant-numeric: tabular-nums; letter-spacing: -.03em; }
.report-kpis small { color: var(--muted); font-size: 11px; }
.report-kpis .positive strong { color: #287a4b; }
.report-kpis .negative strong { color: #b42318; }
.report-panel { margin-bottom: 16px; padding: 22px; border: 1px solid var(--line); border-radius: 12px; background: var(--surface); }
.report-section-heading { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 20px; }
.report-section-heading h2 { margin: 5px 0 0; font-size: 19px; letter-spacing: -.02em; }
.report-unit { color: var(--muted); font-size: 11px; }
.monthly-chart { display: grid; grid-template-columns: repeat(auto-fit, minmax(70px, 1fr)); gap: 12px; align-items: end; min-height: 210px; padding: 12px 0 0; overflow-x: auto; }
.month-column { min-width: 62px; display: grid; grid-template-rows: 150px auto auto; justify-items: center; gap: 8px; text-align: center; }
.bar-pair { width: 100%; height: 150px; display: flex; justify-content: center; align-items: end; gap: 5px; }
.bar-track { width: 18px; height: 100%; display: flex; align-items: end; overflow: hidden; border-radius: 5px 5px 0 0; background: #f2f1ee; }
.bar { display: block; width: 100%; min-height: 0; border-radius: 5px 5px 0 0; }
.bar.received { background: #00a86b; }
.bar.spent { background: #efc54f; }
.month-column > strong { font-size: 11px; text-transform: capitalize; }
.month-column > small { color: var(--muted); font-size: 10px; white-space: nowrap; }
.chart-legend { display: flex; gap: 18px; margin-top: 16px; color: var(--muted); font-size: 11px; }
.chart-legend span { display: inline-flex; align-items: center; gap: 7px; }
.legend-dot { width: 9px; height: 9px; border-radius: 50%; }
.received-dot { background: #00a86b; }
.spent-dot { background: #efc54f; }
.category-list { display: grid; gap: 17px; }
.category-label { display: grid; grid-template-columns: 1fr auto auto; gap: 16px; align-items: center; margin-bottom: 7px; font-size: 12px; }
.category-label span { color: var(--muted); font-size: 11px; }
.category-label b { font-variant-numeric: tabular-nums; }
.category-track { height: 8px; overflow: hidden; border-radius: 99px; background: #f0efec; }
.category-track span { display: block; height: 100%; border-radius: inherit; background: #d7a927; }
.report-disclaimer { margin: 14px 0; padding: 14px 16px; border-left: 3px solid var(--accent); background: #f4f2ec; color: var(--muted); font-size: 12px; line-height: 1.6; }
.report-empty { color: var(--muted); font-size: 13px; }
.report-notice, .report-error { margin: 14px 0; font-size: 13px; }
.report-notice { color: var(--success); }
.report-error { color: var(--danger); }
@media (max-width: 850px) { .report-kpis { grid-template-columns: 1fr; } }
@media (max-width: 620px) { .finance-report-workspace .workspace-header { align-items: stretch; flex-direction: column; } .report-period { align-items: stretch; flex-direction: column; } .report-period label { min-width: 0; } .report-panel { padding: 16px; } .monthly-chart { grid-template-columns: repeat(auto-fit, minmax(62px, 1fr)); } }
</style>
