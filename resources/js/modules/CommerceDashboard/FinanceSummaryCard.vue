<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type FinanceSummary = {
  currency: string
  total_charged_minor: number
  total_paid_minor: number
  balance_minor: number
  overdue_minor: number
  students_with_balance: number
}

const summary = ref<FinanceSummary | null>(null)
type OverdueStudent = {
  student_id: string
  first_name: string
  last_name: string
  overdue_minor: number
  oldest_due_at: string
}

const overdueOpen = ref(false)
const overdueLoading = ref(false)
const overdueError = ref(false)
const overdueRows = ref<OverdueStudent[]>([])
const filter = ref('')
const visibleRows = computed(() => overdueRows.value.filter(row =>
  (row.first_name + ' ' + row.last_name + ' ' + row.last_name + ' ' + row.first_name)
    .toLocaleLowerCase('pl-PL').includes(filter.value.trim().toLocaleLowerCase('pl-PL')),
))
async function loadOverdue(): Promise<void> {
  overdueLoading.value = true
  overdueError.value = false
  overdueRows.value = []
  try {
    overdueRows.value = (await api<OverdueStudent[]>('/api/v1/finance/overdue-students')).data
  } catch {
    overdueError.value = true
  } finally {
    overdueLoading.value = false
  }
}

async function toggleOverdue(): Promise<void> {
  overdueOpen.value = !overdueOpen.value
  if (overdueOpen.value) await loadOverdue()
}

const loading = ref(true)
const denied = ref(false)
const error = ref(false)
const money = (minor: number, currency: string): string =>
  new Intl.NumberFormat('pl-PL', { style: 'currency', currency }).format(minor / 100)

async function load(): Promise<void> {
  loading.value = true
  summary.value = null
  error.value = false
  denied.value = false
  try {
    summary.value = (await api<FinanceSummary>('/api/v1/finance/summary')).data
    if (overdueOpen.value) await loadOverdue()
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [401, 403, 404].includes(caught.status)) {
      denied.value = true
    } else {
      error.value = true
    }
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<template>
  <section
    v-if="!denied"
    class="finance-summary"
    data-testid="finance-summary"
    aria-label="Finanse OSK"
  >
    <header>
      <h2>Finanse OSK</h2>
      <button
        type="button"
        :disabled="loading"
        @click="load"
      >
        Odśwież finanse
      </button>
    </header>
    <p>Aktualne rozliczenia kursantów, bez anulowanych należności i cofniętych wpłat. Nie jest to rachunek zysków i strat.</p>
    <p
      v-if="loading"
      role="status"
    >
      Ładowanie finansów…
    </p>
    <p
      v-else-if="error"
      role="alert"
    >
      Nie udało się pobrać finansów. Spróbuj ponownie.
    </p>
    <dl v-else-if="summary">
      <div>
        <dt>Należności ogółem</dt>
        <dd data-testid="finance-charged">
          {{ money(summary.total_charged_minor, summary.currency) }}
        </dd>
      </div>
      <div>
        <dt>Zarejestrowane wpłaty</dt>
        <dd data-testid="finance-paid">
          {{ money(summary.total_paid_minor, summary.currency) }}
        </dd>
      </div>
      <div>
        <dt>Pozostało do zapłaty</dt>
        <dd data-testid="finance-balance">
          {{ money(summary.balance_minor, summary.currency) }}
        </dd>
      </div>
      <div>
        <dt>
          <button
            type="button"
            :aria-expanded="overdueOpen"
            :disabled="overdueLoading"
            @click="toggleOverdue"
          >
            Po terminie płatności
          </button>
        </dt>
        <dd data-testid="finance-overdue">
          {{ money(summary.overdue_minor, summary.currency) }}
        </dd>
      </div>
      <div>
        <dt>Kursanci z saldem do zapłaty</dt>
        <dd data-testid="finance-students">
          {{ summary.students_with_balance }}
        </dd>
      </div>
    </dl>
    <section
      v-if="summary && overdueOpen"
      data-testid="finance-overdue-list"
    >
      <h3>Kursanci z zaległościami</h3>
      <label>
        Filtruj kursantów
        <input
          v-model="filter"
          type="search"
        >
      </label>
      <p v-if="overdueLoading">
        Ładowanie zaległości…
      </p>
      <p
        v-else-if="overdueError"
        role="alert"
      >
        Nie udało się pobrać zaległości.
      </p>
      <p v-else-if="!visibleRows.length">
        Brak pasujących kursantów.
      </p>
      <table v-else>
        <thead>
          <tr>
            <th>Kursant</th>
            <th>Zaległość</th>
            <th>Najstarszy termin</th>
            <th>Rozliczenia</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="row in visibleRows"
            :key="row.student_id"
          >
            <td>{{ row.first_name }} {{ row.last_name }}</td>
            <td>{{ money(row.overdue_minor, 'PLN') }}</td>
            <td>{{ row.oldest_due_at }}</td>
            <td>
              <a :href="'/kursanci/' + encodeURIComponent(row.student_id) + '#rozliczenia'">Rozliczenia</a>
            </td>
          </tr>
        </tbody>
      </table>
    </section>
    <a
      v-if="summary"
      href="/kursanci"
    >
      Przejdź do kursantów
    </a>
    <a
      v-if="summary"
      class="expense-navigation-link"
      href="/wydatki"
    >
      Zarządzaj wydatkami OSK
    </a>
    <a
      v-if="summary"
      class="expense-navigation-link"
      href="/raporty-finansowe"
    >
      Raporty finansowe
    </a>
  </section>
</template>

<style scoped>
.finance-summary { padding: 1.25rem; border: 1px solid #d1d5db; border-radius: 8px; background: white; margin-bottom: 1rem; }
.finance-summary header { display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap; }
.finance-summary dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 1rem; }
.finance-summary dt { font-size: .875rem; }
.finance-summary dd { margin: .35rem 0 0; font-size: 1.25rem; font-weight: 700; font-variant-numeric: tabular-nums; }
.expense-navigation-link { display: inline-block; margin-left: 1rem; }
</style>
