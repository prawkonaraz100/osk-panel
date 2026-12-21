<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type ExpenseCategory = 'fuel' | 'vehicle_service' | 'payroll' | 'leasing' | 'insurance' | 'rent' | 'marketing' | 'other'
type CourseOption = { id: string; label: string }
type Expense = { id: string; course_enrollment_id: string | null; category: ExpenseCategory; description: string; amount: { amount_minor: number; currency: 'PLN' }; incurred_on: string; created_at: string }
type ExpenseForm = { category: ExpenseCategory; description: string; amount: string; incurred_on: string; course_enrollment_id: string }
const categories: { value: ExpenseCategory; label: string }[] = [
  { value: 'fuel', label: 'Paliwo' }, { value: 'vehicle_service', label: 'Serwis pojazdów' },
  { value: 'payroll', label: 'Wynagrodzenia' }, { value: 'leasing', label: 'Leasing' },
  { value: 'insurance', label: 'Ubezpieczenia' }, { value: 'rent', label: 'Czynsz i media' },
  { value: 'marketing', label: 'Marketing' }, { value: 'other', label: 'Pozostałe' },
]
const loading = ref(true), saving = ref(false), cancellingId = ref<string | null>(null)
const error = ref(''), notice = ref(''), expenses = ref<Expense[]>([]), courseOptions = ref<CourseOption[]>([])
const filterCategory = ref(''), filterFrom = ref(''), filterTo = ref(''), search = ref('')
const formOpen = ref(false), formError = ref('')
const form = ref<ExpenseForm>(emptyForm())
const filteredExpenses = computed(() => {
  const query = search.value.trim().toLocaleLowerCase('pl-PL')
  return query ? expenses.value.filter(item => (item.description + ' ' + categoryLabel(item.category)).toLocaleLowerCase('pl-PL').includes(query)) : expenses.value
})
const totalMinor = computed(() => filteredExpenses.value.reduce((sum, item) => sum + item.amount.amount_minor, 0))
onMounted(() => { void load(); void loadCourseOptions() })
function emptyForm(): ExpenseForm {
  return { category: 'other', description: '', amount: '', incurred_on: new Date().toLocaleDateString('en-CA', { timeZone: 'Europe/Warsaw' }), course_enrollment_id: '' }
}
async function loadCourseOptions(): Promise<void> {
  try { courseOptions.value = (await api<CourseOption[]>('/api/v1/organization-expenses/course-options')).data }
  catch (caught: unknown) { error.value = messageFor(caught, 'Nie udało się pobrać listy kursów.') }
}
async function load(): Promise<void> {
  loading.value = true; error.value = ''
  try {
    const params = new URLSearchParams()
    if (filterFrom.value) params.set('from', filterFrom.value)
    if (filterTo.value) params.set('to', filterTo.value)
    if (filterCategory.value) params.set('category', filterCategory.value)
    const suffix = params.size ? '?' + params.toString() : ''
    expenses.value = (await api<Expense[]>('/api/v1/organization-expenses' + suffix)).data
  } catch (caught: unknown) { error.value = messageFor(caught, 'Nie udało się pobrać wydatków OSK.') }
  finally { loading.value = false }
}
function openCreate(): void { form.value = emptyForm(); formError.value = ''; formOpen.value = true }
function closeCreate(): void { if (!saving.value) { formOpen.value = false; formError.value = '' } }
function parseAmount(value: string): number {
  const normalized = value.trim().replace(/\s/g, '').replace(',', '.')
  if (!/^\d+(\.\d{1,2})?$/.test(normalized)) throw new Error('Podaj kwotę w PLN, maksymalnie z dwoma miejscami po przecinku.')
  const [whole, fraction = ''] = normalized.split('.')
  const minor = Number(whole) * 100 + Number((fraction + '00').slice(0, 2))
  if (!Number.isSafeInteger(minor) || minor < 1 || minor > 2147483647) throw new Error('Kwota musi być większa od 0 zł i mieścić się w dozwolonym zakresie.')
  return minor
}
async function createExpense(): Promise<void> {
  if (saving.value) return
  formError.value = ''
  const description = form.value.description.trim()
  if (!description) { formError.value = 'Podaj opis wydatku.'; return }
  let amountMinor: number
  try { amountMinor = parseAmount(form.value.amount) }
  catch (caught: unknown) { formError.value = caught instanceof Error ? caught.message : 'Nieprawidłowa kwota.'; return }
  if (!form.value.incurred_on) { formError.value = 'Podaj datę poniesienia wydatku.'; return }
  saving.value = true
  try {
    await api<Expense>('/api/v1/organization-expenses', { method: 'POST', idempotent: true, body: JSON.stringify({
      category: form.value.category, description, amount_minor: amountMinor, incurred_on: form.value.incurred_on,
      ...(form.value.course_enrollment_id.trim() ? { course_enrollment_id: form.value.course_enrollment_id.trim() } : {}),
    }) })
    formOpen.value = false; notice.value = 'Wydatek został zapisany.'; await load()
  } catch (caught: unknown) { formError.value = messageFor(caught, 'Nie udało się zapisać wydatku.') }
  finally { saving.value = false }
}
async function cancelExpense(expense: Expense): Promise<void> {
  if (cancellingId.value !== null) return
  const reason = window.prompt('Podaj powód anulowania wydatku. Operacji nie można cofnąć:')
  if (!reason?.trim()) return
  cancellingId.value = expense.id; error.value = ''; notice.value = ''
  try {
    await api<Expense>('/api/v1/organization-expenses/' + encodeURIComponent(expense.id) + '/cancel', {
      method: 'POST', idempotent: true, body: JSON.stringify({ reason: reason.trim() }),
    })
    notice.value = 'Wydatek został anulowany. Pozostaje zachowany w historii audytowej.'; await load()
  } catch (caught: unknown) { error.value = messageFor(caught, 'Nie udało się anulować wydatku.') }
  finally { cancellingId.value = null }
}
function categoryLabel(value: ExpenseCategory): string { return categories.find(item => item.value === value)?.label ?? 'Pozostałe' }
function money(minor: number): string {
  const whole = Math.floor(minor / 100).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0')
  const fraction = String(minor % 100).padStart(2, '0')
  return `${whole},${fraction}\u00a0zł`
}
function date(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', { day: '2-digit', month: 'long', year: 'numeric', timeZone: 'Europe/Warsaw' }).format(new Date(value + 'T12:00:00'))
}
function messageFor(caught: unknown, fallback: string): string {
  if (caught instanceof ApiError) {
    if (caught.status === 403) return 'Nie masz uprawnień do przeglądania lub zarządzania wydatkami tej szkoły.'
    if (caught.status === 404) return 'Moduł wydatków nie jest dostępny dla tej organizacji.'
    return caught.message
  }
  if (caught instanceof Error) return caught.message
  return fallback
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
        <a
          class="active"
          href="/wydatki"
        >
          Wydatki OSK
        </a>
        <a href="/raporty-finansowe">Raporty finansowe</a>
        <a href="/historia-zakupow">Historia zakupów</a>
        <a href="/ustawienia">Ustawienia</a>
      </nav>
      <div class="sidebar-foot">
        Stage 5 · Core v1
      </div>
    </aside>
    <main class="workspace expense-workspace">
      <header class="workspace-header">
        <div>
          <div class="eyebrow">
            PrawkoNaRaz · OSK
          </div>
          <h1>
            Wydatki OSK
          </h1>
          <p class="expense-intro">
            Ewidencja kosztów ponoszonych przez szkołę jazdy. Możesz przypisać wydatek bezpośrednio do jednego kursu; puste pole oznacza koszt wspólny bez alokacji. Wpisy są prowadzone w PLN.
          </p>
        </div>
        <button
          class="button primary"
          type="button"
          @click="openCreate"
        >
          Dodaj wydatek
        </button>
      </header>
      <div
        v-if="notice"
        class="notice success"
        role="status"
      >
        <span>
          {{ notice }}
        </span>
        <button
          type="button"
          aria-label="Zamknij komunikat"
          @click="notice = ''"
        >
          ×
        </button>
      </div>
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
      <section
        class="expense-summary"
        aria-label="Podsumowanie wydatków"
      >
        <div>
          <span class="section-kicker">
            Suma widocznych wydatków
          </span>
          <strong data-testid="expense-total">
            {{ money(totalMinor) }}
          </strong>
        </div>
        <div>
          <span class="section-kicker">
            Aktywne wpisy
          </span>
          <strong>
            {{ filteredExpenses.length }}
          </strong>
        </div>
        <p>
          Podsumowanie obejmuje wyłącznie aktywne wpisy z aktualnie wybranych filtrów. Anulowane rekordy pozostają w audycie.
        </p>
      </section>
      <section
        class="expense-filters"
        aria-label="Filtry wydatków"
      >
        <label>
          Kategoria
          <select
            v-model="filterCategory"
            data-testid="expense-category-filter"
          >
            <option value="">
              Wszystkie kategorie
            </option>
            <option
              v-for="item in categories"
              :key="item.value"
              :value="item.value"
            >
              {{ item.label }}
            </option>
          </select>
        </label>
        <label>
          Od dnia
          <input
            v-model="filterFrom"
            type="date"
          >
        </label>
        <label>
          Do dnia
          <input
            v-model="filterTo"
            type="date"
          >
        </label>
        <label>
          Szukaj opisu
          <input
            v-model="search"
            type="search"
            placeholder="Wpisz fragment opisu"
          >
        </label>
        <div class="filter-actions">
          <button
            class="button primary"
            type="button"
            :disabled="loading || (!!filterFrom && !!filterTo && filterFrom > filterTo)"
            @click="load"
          >
            Zastosuj filtry
          </button>
          <button
            class="button ghost"
            type="button"
            :disabled="loading"
            @click="filterCategory = ''; filterFrom = ''; filterTo = ''; search = ''; load()"
          >
            Wyczyść
          </button>
        </div>
      </section>
      <p
        v-if="filterFrom && filterTo && filterFrom > filterTo"
        class="field-error"
        role="alert"
      >
        Data początkowa nie może być późniejsza niż końcowa.
      </p>
      <div
        v-if="loading"
        class="loading-card"
        role="status"
      >
        Ładowanie wydatków…
      </div>
      <section
        v-else
        class="table-card expense-table-card"
      >
        <table class="expense-table">
          <thead>
            <tr>
              <th>
                Data wydatku
              </th>
              <th>
                Kategoria
              </th>
              <th>
                Opis
              </th>
              <th>
                Kwota
              </th>
              <th class="actions-column">
                Akcje
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="expense in filteredExpenses"
              :key="expense.id"
              :data-testid="'expense-row-' + expense.id"
            >
              <td>
                {{ date(expense.incurred_on) }}
              </td>
              <td>
                {{ categoryLabel(expense.category) }}
              </td>
              <td>
                {{ expense.description }}
                <small v-if="expense.course_enrollment_id">Kurs: {{ courseOptions.find(course => course.id === expense.course_enrollment_id)?.label ?? expense.course_enrollment_id }}</small>
                <small v-else>Koszt wspólny</small>
                <small v-if="expense.course_enrollment_id">Kurs: {{ courseOptions.find(course => course.id === expense.course_enrollment_id)?.label ?? expense.course_enrollment_id }}</small>
                <small v-else>Koszt wspólny</small>
              </td>
              <td>
                <strong>
                  {{ money(expense.amount.amount_minor) }}
                </strong>
              </td>
              <td class="actions-column">
                <button
                  class="button ghost compact-button danger-action"
                  type="button"
                  :disabled="cancellingId !== null"
                  @click="cancelExpense(expense)"
                >
                  {{ cancellingId === expense.id ? 'Anulowanie…' : 'Anuluj' }}
                </button>
              </td>
            </tr>
            <tr v-if="filteredExpenses.length === 0">
              <td
                colspan="5"
                class="empty-cell"
              >
                Brak wydatków spełniających wybrane kryteria.
              </td>
            </tr>
          </tbody>
        </table>
      </section>
      <div
        v-if="formOpen"
        class="drawer-backdrop"
        @click.self="closeCreate"
      >
        <section
          class="expense-drawer"
          role="dialog"
          aria-modal="true"
          aria-labelledby="expense-form-title"
        >
          <header>
            <div>
              <span class="section-kicker">
                Ewidencja kosztów
              </span>
              <h2 id="expense-form-title">
                Dodaj wydatek
              </h2>
            </div>
            <button
              type="button"
              class="drawer-close"
              aria-label="Zamknij"
              :disabled="saving"
              @click="closeCreate"
            >
              ×
            </button>
          </header>
          <form @submit.prevent="createExpense">
            <label>
              Kategoria *
              <select
                v-model="form.category"
                required
              >
                <option
                  v-for="item in categories"
                  :key="item.value"
                  :value="item.value"
                >
                  {{ item.label }}
                </option>
              </select>
            </label>
            <label>
              Opis *
              <input
                v-model="form.description"
                maxlength="255"
                required
                autocomplete="off"
                placeholder="Np. tankowanie samochodu szkoleniowego"
              >
            </label>
            <label>
              Kwota *
              <div class="amount-input">
                <input
                  v-model="form.amount"
                  inputmode="decimal"
                  required
                  placeholder="0,00"
                  aria-label="Kwota w złotych"
                >
                <span>
                  PLN
                </span>
              </div>
            </label>
            <label>
              ID kursu (opcjonalnie)
              <input
                v-model="form.course_enrollment_id"
                inputmode="text"
                autocomplete="off"
                placeholder="UUID konkretnego kursu; puste = koszt wspólny"
              >
            </label>
            <label>
              Przypisanie do kursu
              <select v-model="form.course_enrollment_id">
                <option value="">Koszt wspólny / ogólny — bez przypisania</option>
                <option v-for="course in courseOptions" :key="course.id" :value="course.id">
                  {{ course.label }}
                </option>
              </select>
            </label>
            <label>
              Data poniesienia wydatku *
              <input
                v-model="form.incurred_on"
                type="date"
                required
              >
            </label>
            <p class="form-hint">
              Po zapisaniu wpisu nie można edytować ani usuwać. Pomyłki koryguje się przez audytowane anulowanie z podaniem powodu.
            </p>
            <p
              v-if="formError"
              class="field-error"
              role="alert"
            >
              {{ formError }}
            </p>
            <footer>
              <button
                class="button ghost"
                type="button"
                :disabled="saving"
                @click="closeCreate"
              >
                Anuluj
              </button>
              <button
                class="button primary"
                type="submit"
                :disabled="saving"
              >
                {{ saving ? 'Zapisywanie…' : 'Zapisz wydatek' }}
              </button>
            </footer>
          </form>
        </section>
      </div>
    </main>
  </div>
</template>

<style scoped>
.expense-workspace { width: min(1540px, 100%); }
.expense-workspace .workspace-header { align-items: flex-end; gap: 20px; }
.expense-intro { max-width: 720px; margin: 8px 0 0; color: var(--muted); }
.expense-summary { display: grid; grid-template-columns: minmax(180px, 1fr) minmax(120px, .5fr) minmax(260px, 1.5fr); gap: 20px; align-items: center; padding: 22px 24px; margin: 20px 0; border: 1px solid var(--line); border-radius: 14px; background: var(--surface); }
.expense-summary > div { display: grid; gap: 6px; }
.expense-summary strong { font-size: 28px; font-variant-numeric: tabular-nums; }
.expense-summary p { margin: 0; color: var(--muted); font-size: 12px; line-height: 1.5; }
.expense-filters { display: grid; grid-template-columns: repeat(4, minmax(130px, 1fr)); gap: 14px; align-items: end; padding: 18px; margin-bottom: 16px; border: 1px solid var(--line); border-radius: 12px; background: var(--surface); }
.expense-filters label, .expense-drawer form > label { display: grid; gap: 6px; color: var(--muted); font-size: 12px; font-weight: 600; }
.expense-filters input, .expense-filters select, .expense-drawer input, .expense-drawer select { width: 100%; min-height: 42px; padding: 9px 11px; border: 1px solid var(--line); border-radius: 8px; background: #fff; color: var(--text); font: inherit; }
.filter-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.expense-table-card { overflow-x: auto; }
.expense-table { width: 100%; border-collapse: collapse; }
.expense-table th, .expense-table td { padding: 14px 16px; border-bottom: 1px solid var(--line); text-align: left; vertical-align: middle; font-size: 13px; }
.expense-table th { color: var(--muted); font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; }
.expense-table tbody tr:last-child td { border-bottom: 0; }
.expense-table .actions-column { text-align: right; white-space: nowrap; }
.expense-table td:nth-child(4) { white-space: nowrap; font-variant-numeric: tabular-nums; }
.empty-cell { padding: 42px 18px !important; color: var(--muted); text-align: center !important; }
.danger-action { color: #a33; }
.drawer-backdrop { position: fixed; inset: 0; z-index: 50; display: flex; justify-content: flex-end; background: rgb(20 20 20 / 38%); }
.expense-drawer { width: min(480px, 100%); height: 100%; padding: 26px; overflow-y: auto; background: var(--surface); box-shadow: -12px 0 40px rgb(0 0 0 / 12%); }
.expense-drawer > header, .expense-drawer footer { display: flex; justify-content: space-between; align-items: center; gap: 14px; }
.expense-drawer h2 { margin: 5px 0 0; font-size: 24px; }
.drawer-close { width: 36px; height: 36px; border: 1px solid var(--line); border-radius: 8px; background: white; font-size: 22px; cursor: pointer; }
.expense-drawer form { display: grid; gap: 18px; margin-top: 28px; }
.amount-input { position: relative; }
.amount-input input { padding-right: 55px; }
.amount-input span { position: absolute; top: 50%; right: 12px; transform: translateY(-50%); color: var(--muted); font-size: 12px; }
.form-hint { margin: 0; padding: 12px; border-radius: 8px; background: #f7f6f2; color: var(--muted); font-size: 12px; line-height: 1.5; }
.field-error { color: #a33; font-size: 12px; }
.expense-drawer footer { justify-content: flex-end; padding-top: 12px; border-top: 1px solid var(--line); }
@media (max-width: 900px) { .expense-filters { grid-template-columns: repeat(2, minmax(0, 1fr)); } .expense-summary { grid-template-columns: 1fr 1fr; } .expense-summary p { grid-column: 1 / -1; } }
@media (max-width: 620px) { .expense-workspace .workspace-header { align-items: stretch; flex-direction: column; } .expense-filters, .expense-summary { grid-template-columns: 1fr; } .expense-summary p { grid-column: auto; } .expense-drawer { padding: 20px; } }
</style>
