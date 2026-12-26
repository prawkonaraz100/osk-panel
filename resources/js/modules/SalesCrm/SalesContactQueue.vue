<script setup lang="ts">
import PrivateViews from '../ResourcesCore/PrivateViews.vue'
import { computed, onMounted, ref, watch } from 'vue'
import { api } from '../ResourcesCore/api'
import { salesCrmReadFailure, type SalesCrmReadFailure } from './salesCrmErrors'

type Item = {
  lead_id: string
  first_name: string
  last_name: string
  task_id: string | null
  task_version: number | null
  title: string | null
  due_at: string | null
  overdue: boolean
  mine: boolean
  assigned_membership_id: string | null
  student_id?: string
  course_enrollment_id?: string
  driving_category_code?: string
  started_at?: string
  training_stage?: string
}
type Result = {
  data: Item[]
  meta: { page: number; last_page: number; total: number; timezone: string; as_of: string }
}
const props = defineProps<{ members: { id: string; label: string }[]; busy: boolean; revision: number; canManageTasks: boolean }>()
const emit = defineEmits<{ open: [lead: { id: string; first_name: string; last_name: string }] }>()
const period = ref('all')
const owner = ref('team')
const date = ref('')
const result = ref<Result | null>(null)
const loading = ref(false)
const selectedTaskIds = ref<string[]>([])
const confirmBulkComplete = ref(false)
const bulkBusy = ref(false)
const bulkError = ref('')
const bulkNotice = ref('')
const selectedTasks = computed(() => (result.value?.data ?? []).filter((item): item is Item & { task_id: string; task_version: number } => item.task_id !== null && item.task_version !== null && selectedTaskIds.value.includes(item.task_id)))
const error = ref<SalesCrmReadFailure | null>(null)
let sequence = 0
let failedPage = 1

function assignee(item: Item): string {
  if (!item.assigned_membership_id) return 'Bez przypisania'
  const name = props.members.find(member => member.id === item.assigned_membership_id)?.label
  return name || (item.mine ? 'Ja' : 'Przypisany pracownik')
}
function format(value: string, timeZone: string): string {
  return new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone }).format(new Date(value))
}
async function load(page = 1): Promise<void> {
  const request = ++sequence
  error.value = null
  selectedTaskIds.value = []
  confirmBulkComplete.value = false
  bulkError.value = ''
  failedPage = page
  result.value = null
  loading.value = false
  if (period.value === 'day' && !date.value) return
  const params = new URLSearchParams({ contact_queue: period.value, page: String(page), per_page: '20' })
  if (['team', 'mine', 'unassigned'].includes(owner.value)) params.set('queue_scope', owner.value)
  else params.set('assigned_membership_id', owner.value)
  if (date.value && ['day', 'upcoming'].includes(period.value)) params.set('queue_date', date.value)
  loading.value = true
  try {
    const response = await api<Result>('/api/v1/sales/leads?' + params.toString())
    if (request === sequence) result.value = response.data
  } catch (caught: unknown) {
    if (request !== sequence) return
    error.value = salesCrmReadFailure(caught, 'kolejki kontaktów')
  } finally {
    if (request === sequence) loading.value = false
  }
}
watch([period, owner, date], () => { void load() })
watch(() => props.revision, () => { void load(result.value?.meta.page ?? 1) })
onMounted(() => { void load() })

function toggleTask(taskId: string, checked: boolean): void {
  if (checked) {
    if (selectedTaskIds.value.length < 20 && !selectedTaskIds.value.includes(taskId)) selectedTaskIds.value = [...selectedTaskIds.value, taskId]
  } else {
    selectedTaskIds.value = selectedTaskIds.value.filter(id => id !== taskId)
  }
  confirmBulkComplete.value = false
  bulkError.value = ''
  bulkNotice.value = ''
}

async function completeSelectedTasks(): Promise<void> {
  if (bulkBusy.value || selectedTasks.value.length < 2 || selectedTasks.value.length > 20) return
  bulkBusy.value = true
  bulkError.value = ''
  bulkNotice.value = ''
  try {
    const response = await api<{ completed_count: number }>('/api/v1/sales/lead-tasks/bulk-complete', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({ tasks: selectedTasks.value.map(item => ({ id: item.task_id, expected_version: item.task_version })) }),
    })
    bulkNotice.value = 'Zakończono ' + response.data.completed_count + ' zadań. Kolejka została odświeżona.'
    selectedTaskIds.value = []
    confirmBulkComplete.value = false
    await load(result.value?.meta.page ?? 1)
  } catch (caught: unknown) {
    bulkError.value = caught instanceof Error ? caught.message : 'Nie udało się zakończyć wybranych zadań. Odśwież kolejkę przed ponowieniem.'
  } finally {
    bulkBusy.value = false
  }
}

function restoreView(value: { period: typeof period.value; owner: typeof owner.value; date: typeof date.value }) {
  const unchanged = period.value === value.period && owner.value === value.owner && date.value === value.date
  period.value = value.period
  owner.value = value.owner
  date.value = value.date
  if (unchanged) void load()
}
</script>

<template>
  <section
    class="sales-card contact-queue"
    aria-label="Kolejka kontaktów"
    :aria-busy="loading"
  >
    <h2>Kalendarz kontaktów</h2>
    <p v-if="period === 'needs_schedule'">
      Kursanci po konwersji z aktywnym kursem, którzy nie mają jeszcze zaplanowanej ani odbytej jazdy praktycznej. Kolejka niczego nie rezerwuje.
    </p>
    <p v-else>
      Otwarte zapytania ze wszystkich stron listy. Gdy termin zadania pokrywa się z datą kontaktu, widzisz tylko zadanie.
    </p>
    <PrivateViews
      area="queue"
      label="kontakty"
      :filters="{ period, owner, date }"
      :busy="loading"
      :can-view-team="false"
      :can-manage-team="false"
      @apply="restoreView"
    />
    <div class="queue-controls">
      <label>Termin kontaktu
        <select v-model="period">
          <option value="all">
            Wszystkie
          </option>
          <option value="today">
            Dzisiaj
          </option>
          <option value="overdue">
            Po terminie
          </option>
          <option value="upcoming">
            Nadchodzące
          </option>
          <option value="day">
            Wybrany dzień
          </option>
          <option value="unplanned">
            Bez planu kontaktu
          </option>
          <option value="needs_schedule">
            Kursanci bez pierwszej jazdy
          </option>
        </select>
      </label>
      <label v-if="period === 'day' || period === 'upcoming'">
        {{ period === 'day' ? 'Dzień kontaktu' : 'Do dnia włącznie' }}
        <input
          v-model="date"
          type="date"
        >
      </label>
      <label>Zakres kolejki
        <select v-model="owner">
          <option value="team">
            Cały zespół
          </option>
          <option value="mine">
            Moje
          </option>
          <option value="unassigned">
            Bez przypisania
          </option>
          <option
            v-for="member in members"
            :key="member.id"
            :value="member.id"
          >
            {{ member.label }}
          </option>
        </select>
      </label>
      <button
        type="button"
        class="button ghost"
        :disabled="loading || busy"
        @click="load(result?.meta.page ?? 1)"
      >
        Odśwież kolejkę
      </button>
    </div>
    <p v-if="period === 'day' && !date">
      Wybierz dzień kontaktu.
    </p>
    <p v-if="loading">
      Pobieranie kolejki…
    </p>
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
        :disabled="loading || busy"
        @click="load(failedPage)"
      >
        Ponów pobieranie kolejki
      </button>
    </div>
    <template v-if="result">
      <p aria-live="polite">
        Pozycje: {{ result.meta.total }} · stan na {{ format(result.meta.as_of, result.meta.timezone) }} · {{ result.meta.timezone }}
      </p>
      <div
        v-if="canManageTasks && selectedTasks.length"
        class="bulk-task-review"
        aria-live="polite"
      >
        <strong>Wybrane zadania: {{ selectedTasks.length }} / 20</strong>
        <ul>
          <li
            v-for="task in selectedTasks"
            :key="task.task_id"
          >
            {{ task.first_name }} {{ task.last_name }} — {{ task.title }} — {{ task.due_at ? format(task.due_at, result.meta.timezone) : 'bez terminu' }}
          </li>
        </ul>
        <p v-if="selectedTasks.length < 2">
          Wybierz co najmniej dwa zadania.
        </p>
        <button
          type="button"
          class="button"
          :disabled="selectedTasks.length < 2 || bulkBusy"
          @click="confirmBulkComplete = true"
        >
          Przygotuj zakończenie
        </button>
        <div
          v-if="confirmBulkComplete"
          class="bulk-task-confirm"
        >
          <p>
            Potwierdź zakończenie dokładnie {{ selectedTasks.length }} wybranych zadań. Operacja jest atomowa — konflikt dowolnej pozycji odrzuci całość.
          </p>
          <button
            type="button"
            class="button"
            :disabled="bulkBusy"
            @click="completeSelectedTasks"
          >
            {{ bulkBusy ? 'Zapisywanie…' : 'Potwierdź zakończenie' }}
          </button>
          <button
            type="button"
            class="button ghost"
            :disabled="bulkBusy"
            @click="confirmBulkComplete = false"
          >
            Wróć
          </button>
        </div>
      </div>
      <p
        v-if="bulkError"
        role="alert"
        class="notice error"
      >
        {{ bulkError }}
      </p>
      <p
        v-if="bulkNotice"
        role="status"
        aria-live="polite"
      >
        {{ bulkNotice }}
      </p>
      <p v-if="!result.data.length">
        Brak kontaktów w tym zakresie.
      </p>
      <ol v-else>
        <li
          v-for="item in result.data"
          :key="item.task_id ?? item.lead_id"
        >
          <label
            v-if="canManageTasks && item.task_id && item.task_version !== null"
            class="task-select"
          >
            <input
              type="checkbox"
              :aria-label="'Zaznacz zadanie: ' + item.first_name + ' ' + item.last_name + ' — ' + item.title"
              :checked="selectedTaskIds.includes(item.task_id)"
              :disabled="bulkBusy || (!selectedTaskIds.includes(item.task_id) && selectedTaskIds.length >= 20)"
              @change="toggleTask(item.task_id, ($event.target as HTMLInputElement).checked)"
            >
            Wybierz zadanie
          </label>
          <div>
            <strong>{{ period === 'needs_schedule' ? 'Do zaplanowania' : (item.due_at ? format(item.due_at, result.meta.timezone) : 'Bez planu') }}</strong>
            <span v-if="item.overdue"> · Po terminie</span>
            <div v-if="period === 'needs_schedule'">
              Kurs {{ item.driving_category_code }} · etap: {{ item.training_stage }} · rozpoczęcie {{ item.started_at ? format(item.started_at, result.meta.timezone) : '—' }}
            </div>
            <div v-else>
              {{ item.title ?? (item.due_at ? 'Następny kontakt' : 'Ustal termin kontaktu') }}
            </div>
          </div>
          <span>{{ item.task_id ? 'Wykonawca' : 'Opiekun' }}: {{ assignee(item) }}</span>
          <a
            v-if="period === 'needs_schedule' && item.student_id"
            class="button ghost"
            :href="'/kalendarz?student=' + encodeURIComponent(item.student_id) + '#driving-schedule-proposals'"
          >
            Zaplanuj jazdy
          </a>
          <button
            type="button"
            class="button ghost"
            :disabled="busy"
            @click="emit('open', { id: item.lead_id, first_name: item.first_name, last_name: item.last_name })"
          >
            Otwórz · {{ item.first_name }} {{ item.last_name }}
          </button>
        </li>
      </ol>
      <div
        v-if="result.meta.last_page > 1"
        class="queue-controls"
      >
        <button
          type="button"
          :disabled="result.meta.page === 1"
          @click="load(result.meta.page - 1)"
        >
          Poprzednia
        </button>
        Strona {{ result.meta.page }} z {{ result.meta.last_page }}
        <button
          type="button"
          :disabled="result.meta.page === result.meta.last_page"
          @click="load(result.meta.page + 1)"
        >
          Następna
        </button>
      </div>
    </template>
  </section>
</template>

<style scoped>
.contact-queue { margin: 1rem 0; }
.queue-controls, li { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
label { display: grid; gap: .25rem; }
select, input { padding: .5rem; border: 1px solid #aebac8; border-radius: .4rem; }
ol { padding: 0; }
li { padding: .75rem 0; border-top: 1px solid #dae2eb; justify-content: space-between; overflow-wrap: anywhere; }
li > div { flex: 1 1 16rem; }
.task-select { display: flex; align-items: center; gap: .4rem; }
.bulk-task-review { margin: 1rem 0; padding: .75rem; border: 1px solid #aebac8; border-radius: .5rem; }
.bulk-task-review ul { margin: .5rem 0; }
.bulk-task-confirm { margin-top: .75rem; }
</style>
