<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { api } from '../ResourcesCore/api'

type Task = {
  id: string
  sales_lead_id: string | null
  student_id: string | null
  subject_name: string
  subject_type: 'lead' | 'student'
  title: string
  due_at: string
  priority: number
  status: string
  assigned_membership_id: string | null
  version: number
  overdue: boolean
}
type Event = {
  event_type: string
  from_status: string | null
  to_status: string
  previous_due_at: string | null
  due_at: string | null
  priority: number
  actor_membership_id: string
  reason: string | null
  task_version: number
  occurred_at: string
}
const props = defineProps<{ members: { id: string; label: string }[]; canManage: boolean; revision: number }>()
const period = ref<'overdue' | 'today' | 'upcoming' | 'all'>('today')
const scope = ref<'team' | 'mine' | 'unassigned'>('team')
const rows = ref<Task[]>([])
const loading = ref(false)
const error = ref('')
const notice = ref('')
const historyTask = ref<string | null>(null)
const history = ref<Event[]>([])
const snoozeDue = ref<Record<string, string>>({})
const reason = ref('')
const labels: Record<string, string> = { created: 'Utworzono', completed: 'Wykonano', snoozed: 'Odłożono', cancelled: 'Anulowano' }
const assignee = (id: string | null) => id ? (props.members.find(m => m.id === id)?.label ?? 'Przypisany pracownik') : 'Nieprzypisane'
async function load() {
  loading.value = true
  error.value = ''
  try {
    const result = await api<{ data: Task[] }>('/api/v1/sales/office-tasks?period=' + period.value + '&scope=' + scope.value)
    rows.value = result.data.data
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Nie udało się pobrać zadań biura.'
  } finally { loading.value = false }
}
async function action(task: Task, kind: 'complete' | 'cancel' | 'snooze') {
  const due = snoozeDue.value[task.id]
  if (kind === 'snooze' && !due) { error.value = 'Wybierz nowy termin odłożenia.'; return }
  error.value = ''
  notice.value = ''
  try {
    await api('/api/v1/sales/office-tasks/' + task.id + '/actions', {
      method: 'POST',
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({
        action: kind,
        expected_version: task.version,
        ...(kind === 'snooze' ? { due_at: due } : {}),
        ...(reason.value.trim() ? { reason: reason.value.trim() } : {}),
      }),
    })
    notice.value = kind === 'complete' ? 'Zadanie wykonano.' : kind === 'cancel' ? 'Zadanie anulowano.' : 'Termin zadania odłożono.'
    reason.value = ''
    await load()
  } catch (e) { error.value = e instanceof Error ? e.message : 'Nie udało się zmienić zadania.' }
}
async function showHistory(task: Task) {
  historyTask.value = task.id
  try {
    const result = await api<{ data: Event[] }>('/api/v1/sales/office-tasks/' + task.id + '/history')
    history.value = result.data.data
  } catch (e) { error.value = e instanceof Error ? e.message : 'Nie udało się pobrać historii.' }
}
watch(() => [period.value, scope.value, props.revision], () => { void load() })
onMounted(() => { void load() })
</script>

<template>
  <section
    class="office-tasks sales-card"
    aria-labelledby="office-tasks-heading"
    data-testid="office-tasks-today"
  >
    <h2 id="office-tasks-heading">
      Zadania biura — Na dziś
    </h2>
    <div class="sales-fields">
      <label>
        Termin
        <select v-model="period">
          <option value="overdue">Zaległe</option>
          <option value="today">Na dziś</option>
          <option value="upcoming">Nadchodzące</option>
          <option value="all">Wszystkie aktywne</option>
        </select>
      </label>
      <label>
        Zakres
        <select v-model="scope">
          <option value="team">Zespół</option>
          <option value="mine">Moje</option>
          <option value="unassigned">Nieprzypisane</option>
        </select>
      </label>
      <label>
        Powód / notatka do historii
        <input
          v-model="reason"
          maxlength="240"
          placeholder="Opcjonalnie"
        >
      </label>
    </div>
    <p
      v-if="loading"
      role="status"
    >
      Ładowanie zadań…
    </p>
    <p
      v-if="error"
      role="alert"
    >
      {{ error }}
    </p>
    <p
      v-if="notice"
      role="status"
    >
      {{ notice }}
    </p>
    <p v-if="!loading && !rows.length && !error">
      Brak zadań w tym widoku.
    </p>
    <ul>
      <li
        v-for="task in rows"
        :key="task.id"
        :data-testid="'office-task-' + task.id"
      >
        <strong>{{ task.title }}</strong> — {{ task.subject_type === 'student' ? 'Kursant' : 'Lead' }}: {{ task.subject_name }}
        <time :datetime="task.due_at">
          {{ new Date(task.due_at).toLocaleString('pl-PL') }}
        </time>
        <span>Priorytet: {{ task.priority }} · {{ assignee(task.assigned_membership_id) }}</span>
        <strong v-if="task.overdue">Po terminie</strong>
        <template v-if="canManage">
          <button
            type="button"
            @click="action(task, 'complete')"
          >
            Zakończ
          </button>
          <label>
            Nowy termin snooze
            <input
              v-model="snoozeDue[task.id]"
              type="datetime-local"
            >
          </label>
          <button
            type="button"
            @click="action(task, 'snooze')"
          >
            Odłóż
          </button>
          <button
            type="button"
            @click="action(task, 'cancel')"
          >
            Anuluj
          </button>
        </template>
        <button
          type="button"
          @click="showHistory(task)"
        >
          Historia
        </button>
        <ol v-if="historyTask === task.id">
          <li
            v-for="(event, index) in history"
            :key="task.id + '-' + index"
          >
            {{ labels[event.event_type] ?? event.event_type }} · {{ event.from_status ?? '—' }} → {{ event.to_status }}
            · {{ event.due_at ? new Date(event.due_at).toLocaleString('pl-PL') : 'bez terminu' }}
            · wersja {{ event.task_version }}
            <span v-if="event.reason">· {{ event.reason }}</span>
          </li>
        </ol>
      </li>
    </ul>
  </section>
</template>
        <button type="button" @click="showHistory(task)">Historia</button>
        <ol v-if="historyTask === task.id">
          <li v-for="(event, index) in history" :key="task.id + '-' + index">
            {{ labels[event.event_type] ?? event.event_type }} · {{ event.from_status ?? '—' }} → {{ event.to_status }}
            · {{ event.due_at ? new Date(event.due_at).toLocaleString('pl-PL') : 'bez terminu' }}
            · wersja {{ event.task_version }}
            <span v-if="event.reason">· {{ event.reason }}</span>
          </li>
        </ol>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.office-tasks { display: grid; gap: 10px; }
.office-tasks ul { display: grid; gap: 12px; padding-left: 20px; }
.office-tasks li { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.office-tasks label { display: inline-flex; flex-direction: column; gap: 4px; }
</style>
