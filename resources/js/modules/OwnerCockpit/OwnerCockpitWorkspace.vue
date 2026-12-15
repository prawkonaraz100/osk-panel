<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
type Period = { from: string; to: string; timezone: string; comparison_from: string; comparison_to: string; as_of: string }
type SalesMetrics = { available: boolean; acquired?: number; stages?: { qualified: number; offer_sent: number; enrolled: number }; converted?: number; conversion_rate_percent?: number | null; conversion_denominator?: number; by_source?: Array<{ source: string | null; total: number }>; by_category?: Array<{ code: string | null; label: string | null; total: number }> }
type FinanceMetrics = { available: boolean; currency?: string; received_minor?: number; recorded_expenses_minor?: number; net_cash_flow_minor?: number; expenses_by_category?: Array<{ category: string; amount_minor: number; entries: number }>; definitions?: Record<string, string> }
type Snapshot<T> = { available: boolean; current?: T; comparison?: T }
type Cockpit = { period: Period; sales: Snapshot<SalesMetrics> | null; finance: Snapshot<FinanceMetrics> | null }
const report = ref<Cockpit | null>(null), from = ref(''), to = ref('')
const loading = ref(false), error = ref('')
const salesLoading = ref(false), financeLoading = ref(false)
const salesError = ref(''), financeError = ref('')
const money = (minor: number | undefined) => new Intl.NumberFormat('pl-PL', { style: 'currency', currency: 'PLN' }).format((minor ?? 0) / 100)
const pct = (current: number | null | undefined, previous: number | null | undefined) => previous === null || previous === undefined || previous === 0 ? 'Brak podstawy do porównania' : ((((current ?? 0) - previous) / Math.abs(previous)) * 100).toFixed(1).replace('.', ',') + '%'
const delta = (current: number | undefined, previous: number | undefined) => (current ?? 0) - (previous ?? 0)
const rateDelta = (current: number | null | undefined, previous: number | null | undefined) => current === null || current === undefined || previous === null || previous === undefined ? 'Brak podstawy do porównania' : ((current - previous) > 0 ? '+' : '') + (current - previous).toFixed(2).replace('.', ',') + ' pp'
const salesAvailable = computed(() => report.value?.sales?.available === true && report.value.sales.current?.available === true)
const financeAvailable = computed(() => report.value?.finance?.available === true && report.value.finance.current?.available === true)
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
  salesError.value = ''; financeError.value = ''
  try {
    const params = new URLSearchParams()
    if (from.value && to.value) { params.set('from', from.value); params.set('to', to.value) }
    const query = params.size ? '?' + params.toString() : ''
    const result = await api<Cockpit>('/api/v1/owner-cockpit' + query)
    report.value = result.data
    from.value = result.data.period.from; to.value = result.data.period.to
    salesLoading.value = false; financeLoading.value = false
    if (result.data.sales && result.data.sales.current?.available === false) salesError.value = 'Dane CRM są chwilowo niedostępne.'
    if (result.data.finance && result.data.finance.current?.available === false) financeError.value = 'Dane finansowe są chwilowo niedostępne lub używają nieobsługiwanej waluty.'
  } catch (caught: unknown) {
    error.value = caught instanceof ApiError && caught.status === 422 ? 'Nieprawidłowy zakres dat.' : caught instanceof Error ? caught.message : 'Nie udało się pobrać pulpitu właściciela.'
  } finally { loading.value = false; salesLoading.value = false; financeLoading.value = false }
}
async function retryDomain(domain: 'sales' | 'finance'): Promise<void> {
  if (!report.value) return
  if (domain === 'sales') { salesLoading.value = true; salesError.value = '' }
  else { financeLoading.value = true; financeError.value = '' }
  try {
    const params = new URLSearchParams({ from: from.value, to: to.value })
    const result = await api<Cockpit>('/api/v1/owner-cockpit?' + params.toString())
    if (domain === 'sales') {
      report.value = { ...report.value, sales: result.data.sales }
      if (result.data.sales && result.data.sales.current?.available === false) salesError.value = 'Dane CRM są chwilowo niedostępne.'
    } else {
      report.value = { ...report.value, finance: result.data.finance }
      if (result.data.finance && result.data.finance.current?.available === false) financeError.value = 'Dane finansowe są chwilowo niedostępne lub używają nieobsługiwanej waluty.'
    }
  } catch (caught: unknown) {
    if (domain === 'sales') salesError.value = caught instanceof Error ? caught.message : 'Nie udało się odświeżyć danych CRM.'
    else financeError.value = caught instanceof Error ? caught.message : 'Nie udało się odświeżyć danych finansowych.'
  } finally {
    if (domain === 'sales') salesLoading.value = false
    else financeLoading.value = false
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
        CRM · A22.1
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
