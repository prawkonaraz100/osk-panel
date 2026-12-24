<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api } from '../ResourcesCore/api'
import { salesCrmReadFailure, type SalesCrmReadFailure } from './salesCrmErrors'

type Report = {
  as_of: string
  timezone: string
  total: number
  converted: number
  conversion_rate_percent: number
  overdue_tasks: number
  by_status: { status: string; total: number }[]
  by_source: { source_code: string | null; total: number }[]
  by_contact_channel: { preferred_contact_channel: string | null; total: number }[]
  by_category: { requested_category_id: string | null; code: string | null; label: string | null; total: number }[]
  by_assignee: { assigned_membership_id: string | null; label: string | null; total: number }[]
  funnel: {
    basis: string
    stages: { stage: string; total: number }[]
    transitions: { from_status: string; to_status: string; total: number }[]
    stage_ages: { stage: string; lead_count: number; average_days_in_stage: number }[]
    cohort_window_months: number
    cohorts: { month: string; leads: number; qualified: number; offers: number; converted: number; conversion_rate_percent: number }[]
  }
  next_actions: { unplanned_leads: number; overdue_leads: number; upcoming_leads: number; overdue_tasks: number }
}
const props = defineProps<{ labels: Record<string, string>; busy: boolean }>()
const emit = defineEmits<{
  drilldown: [filter: {
    key: 'status' | 'source_code' | 'preferred_contact_channel' | 'requested_category_id' | 'assigned_membership_id'
    value: string
  }]
}>()
const contactChannelLabels: Record<string, string> = { phone: 'Telefon', email: 'E-mail', sms: 'SMS' }
const report = ref<Report | null>(null)
const loading = ref(false)
const error = ref<SalesCrmReadFailure | null>(null)
async function refresh(): Promise<void> {
  if (loading.value) return
  loading.value = true
  error.value = null
  try {
    report.value = (await api<Report>('/api/v1/sales/report')).data
  } catch (caught: unknown) {
    error.value = salesCrmReadFailure(caught, 'raportu sprzedaży')
  } finally {
    loading.value = false
  }
}
onMounted(refresh)
</script>

<template>
  <section
    class="report-panel"
    aria-label="Raport sprzedaży"
    :aria-busy="loading"
  >
    <h2>
      Raport sprzedaży
    </h2>
    <p>
      Bieżący stan niearchiwalnych leadów. Konwersja to udział leadów powiązanych z kursantem; nie jest to raport przychodów.
    </p>
    <button
      type="button"
      class="button ghost"
      :disabled="loading"
      @click="refresh"
    >
      Odśwież raport
    </button>
    <div
      v-if="error"
      class="notice error"
    >
      <p role="alert">
        {{ error.message }}
      </p>
      <button
        v-if="error.retryable"
        type="button"
        class="button ghost"
        :disabled="loading"
        @click="refresh"
      >
        Ponów pobieranie raportu
      </button>
    </div>
    <p v-if="loading">
      Ładowanie raportu…
    </p>
    <template v-if="report">
      <p
        v-if="report.total === 0"
        role="status"
      >
        Brak leadów do zestawienia.
      </p>
      <dl class="metrics">
        <div>
          <dt>
            Leady
          </dt>
          <dd data-testid="sales-report-total">
            {{ report.total }}
          </dd>
        </div>
        <div>
          <dt>
            Konwersje
          </dt>
          <dd data-testid="sales-report-converted">
            {{ report.converted }}
          </dd>
        </div>
        <div>
          <dt>
            Współczynnik konwersji
          </dt>
          <dd>
            {{ report.conversion_rate_percent.toLocaleString('pl-PL') }}%
          </dd>
        </div>
        <div>
          <dt>
            Zaległe otwarte zadania
          </dt>
          <dd data-testid="sales-report-overdue">
            {{ report.overdue_tasks }}
          </dd>
        </div>
      </dl>
      <div class="breakdowns">
        <section>
          <h3>
            Według statusu
          </h3>
          <p v-if="!report.by_status.length">
            Brak danych dla statusów.
          </p>
          <ul v-else>
            <li
              v-for="row in report.by_status"
              :key="row.status"
            >
              <button
                type="button"
                class="report-drilldown"
                :disabled="props.busy || loading"
                :data-testid="'sales-report-drilldown-status-' + row.status"
                @click="emit('drilldown', { key: 'status', value: row.status })"
              >
                {{ props.labels[row.status] ?? row.status }}: {{ row.total }}
                <span class="sr-only"> — pokaż leady</span>
              </button>
            </li>
          </ul>
        </section>
        <section>
          <h3>
            Według źródła
          </h3>
          <p v-if="!report.by_source.length">
            Brak danych dla źródeł.
          </p>
          <ul v-else>
            <li
              v-for="row in report.by_source"
              :key="row.source_code ?? '__none'"
            >
              <button
                v-if="row.source_code"
                type="button"
                class="report-drilldown"
                :disabled="props.busy || loading"
                :data-testid="'sales-report-drilldown-source-' + row.source_code"
                @click="emit('drilldown', { key: 'source_code', value: row.source_code })"
              >
                {{ row.source_code }}: {{ row.total }}
                <span class="sr-only"> — pokaż leady</span>
              </button>
              <span v-else>Nie podano: {{ row.total }}</span>
            </li>
          </ul>
        </section>
        <section>
          <h3>
            Według preferowanego kanału kontaktu
          </h3>
          <p v-if="!report.by_contact_channel.length">
            Brak danych dla kanałów kontaktu.
          </p>
          <ul v-else>
            <li
              v-for="row in report.by_contact_channel"
              :key="row.preferred_contact_channel ?? '__none'"
            >
              <button
                v-if="row.preferred_contact_channel"
                type="button"
                class="report-drilldown"
                :disabled="props.busy || loading"
                :data-testid="'sales-report-drilldown-channel-' + row.preferred_contact_channel"
                @click="emit('drilldown', { key: 'preferred_contact_channel', value: row.preferred_contact_channel })"
              >
                {{ contactChannelLabels[row.preferred_contact_channel] ?? row.preferred_contact_channel }}: {{ row.total }}
                <span class="sr-only"> — pokaż leady</span>
              </button>
              <span v-else>Nie podano: {{ row.total }}</span>
            </li>
          </ul>
        </section>
        <section>
          <h3>
            Według kategorii prawa jazdy
          </h3>
          <p v-if="!report.by_category.length">
            Brak danych dla kategorii.
          </p>
          <ul v-else>
            <li
              v-for="row in report.by_category"
              :key="row.requested_category_id ?? '__none'"
            >
              <button
                v-if="row.requested_category_id"
                type="button"
                class="report-drilldown"
                :disabled="props.busy || loading"
                :data-testid="'sales-report-drilldown-category-' + row.requested_category_id"
                @click="emit('drilldown', { key: 'requested_category_id', value: row.requested_category_id })"
              >
                {{ row.label ?? row.code ?? 'Nieaktywna kategoria' }}: {{ row.total }}
                <span class="sr-only"> — pokaż leady</span>
              </button>
              <span v-else>Nie podano: {{ row.total }}</span>
            </li>
          </ul>
        </section>
        <section>
          <h3>
            Według opiekuna
          </h3>
          <p v-if="!report.by_assignee.length">
            Brak danych dla opiekunów.
          </p>
          <ul v-else>
            <li
              v-for="row in report.by_assignee"
              :key="row.assigned_membership_id ?? '__none'"
            >
              <button
                v-if="row.assigned_membership_id"
                type="button"
                class="report-drilldown"
                :disabled="props.busy || loading"
                :data-testid="'sales-report-drilldown-assignee-' + row.assigned_membership_id"
                @click="emit('drilldown', { key: 'assigned_membership_id', value: row.assigned_membership_id })"
              >
                {{ row.label ?? 'Przypisany pracownik' }}: {{ row.total }}
                <span class="sr-only"> — pokaż leady</span>
              </button>
              <span v-else>Nieprzypisany: {{ row.total }}</span>
            </li>
          </ul>
        </section>
      </div>
      <section
        class="funnel"
        aria-label="Lejek i czas etapów"
      >
        <h3>
          Lejek sprzedaży — historia etapów
        </h3>
        <p>
          Każdy lead jest liczony najwyżej raz na etap. Etapy pokazują, czy lead kiedykolwiek do nich dotarł; nie sumują się do liczby bieżących leadów.
        </p>
        <div class="breakdowns">
          <section>
            <h4>
              Dotarcie do etapu
            </h4>
            <p v-if="!report.funnel.stages.length">
              Brak historii etapów.
            </p>
            <ul v-else>
              <li
                v-for="row in report.funnel.stages"
                :key="row.stage"
              >
                {{ props.labels[row.stage] ?? row.stage }}: {{ row.total }}
              </li>
            </ul>
          </section>
          <section>
            <h4>
              Średni czas na bieżącym etapie
            </h4>
            <p v-if="!report.funnel.stage_ages.length">
              Brak danych o czasie etapów.
            </p>
            <ul v-else>
              <li
                v-for="row in report.funnel.stage_ages"
                :key="row.stage"
              >
                {{ props.labels[row.stage] ?? row.stage }}: {{ row.average_days_in_stage.toLocaleString('pl-PL') }} dni ({{ row.lead_count }} leadów)
              </li>
            </ul>
          </section>
          <section>
            <h4>
              Przejścia między etapami
            </h4>
            <p v-if="!report.funnel.transitions.length">
              Brak zarejestrowanych przejść.
            </p>
            <ul v-else>
              <li
                v-for="row in report.funnel.transitions"
                :key="row.from_status + ':' + row.to_status"
              >
                {{ props.labels[row.from_status] ?? row.from_status }} → {{ props.labels[row.to_status] ?? row.to_status }}: {{ row.total }}
              </li>
            </ul>
          </section>
        </div>
      </section>
      <section
        class="cohorts"
        aria-label="Kohorty pozyskania"
      >
        <h3>
          Kohorty pozyskania — ostatnie {{ report.funnel.cohort_window_months }} miesięcy
        </h3>
        <p>
          Leady grupowane według miesiąca utworzenia w strefie czasowej OSK ({{ report.timezone }}). Wskaźniki kwalifikacji, ofert i konwersji odnoszą się do całej kohorty.
        </p>
        <p v-if="!report.funnel.cohorts.length">
          Brak leadów w wybranym oknie kohort.
        </p>
        <div
          v-else
          class="table-scroll"
        >
          <table>
            <caption>
              Przepływ kohort od pozyskania do konwersji
            </caption>
            <thead>
              <tr>
                <th scope="col">
                  Miesiąc
                </th>
                <th scope="col">
                  Leady
                </th>
                <th scope="col">
                  Kwalifikacja
                </th>
                <th scope="col">
                  Oferta
                </th>
                <th scope="col">
                  Konwersje
                </th>
                <th scope="col">
                  Konwersja %
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in report.funnel.cohorts"
                :key="row.month"
              >
                <th scope="row">
                  {{ row.month }}
                </th>
                <td>
                  {{ row.leads }}
                </td>
                <td>
                  {{ row.qualified }}
                </td>
                <td>
                  {{ row.offers }}
                </td>
                <td>
                  {{ row.converted }}
                </td>
                <td>
                  {{ row.conversion_rate_percent.toLocaleString('pl-PL') }}%
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
      <section
        class="next-actions"
        aria-label="Kontrola następnych czynności"
      >
        <h3>
          Następne czynności
        </h3>
        <dl class="metrics">
          <div>
            <dt>
              Bez zaplanowanego kontaktu
            </dt>
            <dd>
              {{ report.next_actions.unplanned_leads }}
            </dd>
          </div>
          <div>
            <dt>
              Leady po terminie
            </dt>
            <dd>
              {{ report.next_actions.overdue_leads }}
            </dd>
          </div>
          <div>
            <dt>
              Zaplanowane kontakty
            </dt>
            <dd>
              {{ report.next_actions.upcoming_leads }}
            </dd>
          </div>
          <div>
            <dt>
              Otwarte zaległe zadania
            </dt>
            <dd>
              {{ report.next_actions.overdue_tasks }}
            </dd>
          </div>
        </dl>
      </section>
      <p>
        Stan na {{ new Date(report.as_of).toLocaleString('pl-PL', { timeZone: report.timezone }) }}
      </p>
    </template>
  </section>
</template>

<style scoped>
.report-panel { background: white; border: 1px solid #d5d9de; border-radius: 8px; padding: 18px; }
.metrics, .breakdowns { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 16px; }
.metrics dd { font-size: 1.5rem; font-weight: 600; margin: 0; }
.breakdowns ul { padding-inline-start: 20px; }
.funnel, .cohorts, .next-actions { margin-block-start: 22px; }
 .report-drilldown { border: 0; background: transparent; padding: 0; color: #155e75; font: inherit; text-align: start; text-decoration: underline; text-underline-offset: 2px; cursor: pointer; }
.report-drilldown:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; border-radius: 2px; }
.table-scroll { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; }
th, td { padding: 8px; border-bottom: 1px solid #d5d9de; text-align: start; white-space: nowrap; }
caption { text-align: start; padding-block: 8px; font-weight: 600; }
</style>
