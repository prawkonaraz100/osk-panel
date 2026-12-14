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
}
const props = defineProps<{ labels: Record<string, string> }>()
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
              {{ props.labels[row.status] ?? row.status }}: {{ row.total }}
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
              {{ row.source_code ?? 'Nie podano' }}: {{ row.total }}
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
              {{ row.preferred_contact_channel ? (contactChannelLabels[row.preferred_contact_channel] ?? row.preferred_contact_channel) : 'Nie podano' }}: {{ row.total }}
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
              {{ row.label ?? row.code ?? 'Nie podano' }}: {{ row.total }}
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
              {{ row.label ?? 'Nieprzypisany' }}: {{ row.total }}
            </li>
          </ul>
        </section>
      </div>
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
</style>
