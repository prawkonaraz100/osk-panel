<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type DocumentIssue = {
  document_type: 'training_record_card' | 'theory_delivery_journal'
  state: 'missing' | 'regeneration_required'
}
type AttentionItem = {
  course_id: string
  student_id: string
  student_name: string
  category_code: string
  training_stage: string
  started_at: string
  no_credited_training_minutes: boolean
  upcoming_practical_count: number
  no_upcoming_practical_lesson: boolean
  unfinished_past_practical_count: number
  document_issues: DocumentIssue[]
  documents_check_unavailable: boolean
}
type Meta = {
  page: number
  per_page: number
  total: number
  last_page: number
  documents_check_unavailable: number
  timezone: string
  as_of: string
}
const props = defineProps<{ revision: number }>()
const emit = defineEmits<{ open: [item: { studentId: string; courseId: string }] }>()
type Result = { data: AttentionItem[]; meta: Meta }
const items = ref<AttentionItem[]>([])
const meta = ref<Meta | null>(null)
const page = ref(1)
const filter = ref<'all' | 'no_progress' | 'documents' | 'needs_schedule' | 'unfinished_sessions'>('all')
const loading = ref(false)
const denied = ref(false)
const error = ref('')
const visibleItems = computed(() => items.value)
const documentLabels: Record<DocumentIssue['document_type'], string> = {
  training_record_card: 'Karta przeprowadzonych zajęć',
  theory_delivery_journal: 'Dziennik zajęć teoretycznych',
}
function errorMessage(caught: unknown): string {
  if (caught instanceof ApiError) {
    return Object.values(caught.fields).flat()[0] ?? caught.message
  }
  return caught instanceof Error ? caught.message : 'Nie udało się pobrać kolejki spraw kursantów.'
}
async function refresh(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const result = await api<Result>('/api/v1/sales/student-attention-queue?page=' + page.value + '&per_page=50&kind=' + filter.value)
    items.value = result.data.data
    meta.value = result.data.meta
  } catch (caught) {
    if (caught instanceof ApiError && caught.status === 403) {
      denied.value = true
      return
    }
    error.value = errorMessage(caught)
  } finally {
    loading.value = false
  }
}
function changeFilter(next: typeof filter.value): void {
  if (filter.value === next) return
  page.value = 1
  filter.value = next
}
function open(item: AttentionItem): void {
  emit('open', { studentId: item.student_id, courseId: item.course_id })
}
function onPageShow(event: PageTransitionEvent): void {
  if (event.persisted) {
    void refresh()
  }
}

onMounted(() => {
  void refresh()
  window.addEventListener('pageshow', onPageShow)
})
onUnmounted(() => {
  window.removeEventListener('pageshow', onPageShow)
})
watch(() => props.revision, () => {
  if (page.value === 1) {
    void refresh()
  } else {
    page.value = 1
  }
})
watch([page, filter], refresh)
</script>

<template>
  <section
    v-if="!denied"
    class="sales-card student-attention-queue"
    aria-labelledby="student-attention-title"
    data-testid="student-attention-queue"
  >
    <header class="attention-header">
      <div>
        <h2 id="student-attention-title">
          Sprawy kursantów wymagające działania
        </h2>
        <p>
          Braki w szkoleniu praktycznym, zaliczonych godzinach i dokumentach — dla aktywnych kursów.
        </p>
      </div>
      <button
        class="button ghost"
        type="button"
        :disabled="loading"
        @click="refresh"
      >
        Odśwież
      </button>
    </header>
    <div
      class="attention-filters"
      role="group"
      aria-label="Filtr spraw kursantów"
    >
      <button
        type="button"
        :aria-pressed="filter === 'all'"
        @click="changeFilter('all')"
      >
        Wszystkie ({{ meta?.total ?? 0 }})
      </button>
      <button
        type="button"
        :aria-pressed="filter === 'no_progress'"
        @click="changeFilter('no_progress')"
      >
        Brak zaliczonych godzin
      </button>
      <button
        type="button"
        :aria-pressed="filter === 'documents'"
        @click="changeFilter('documents')"
      >
        Dokumenty do przygotowania
      </button>
      <button
        type="button"
        :aria-pressed="filter === 'needs_schedule'"
        @click="changeFilter('needs_schedule')"
      >
        Brak następnej jazdy
      </button>
      <button
        type="button"
        :aria-pressed="filter === 'unfinished_sessions'"
        @click="changeFilter('unfinished_sessions')"
      >
        Niezakończone jazdy
      </button>
    </div>
    <p
      v-if="loading"
      role="status"
    >
      Pobieranie spraw kursantów…
    </p>
    <p
      v-else-if="error"
      class="notice error"
      role="alert"
    >
      {{ error }}
    </p>
    <p
      v-else-if="visibleItems.length === 0"
      role="status"
    >
      Brak spraw w wybranym widoku.
    </p>
    <ul
      v-else
      class="attention-list"
    >
      <li
        v-for="item in visibleItems"
        :key="item.course_id"
      >
        <div class="attention-main">
          <strong>{{ item.student_name }}</strong>
          <span>
            Kategoria {{ item.category_code }} · etap: {{ item.training_stage }}
          </span>
          <span
            v-if="item.no_credited_training_minutes"
            class="attention-reason"
          >
            Brak zaliczonych godzin szkolenia
          </span>
          <span
            v-if="item.no_upcoming_practical_lesson"
            class="attention-reason"
          >
            Brak zaplanowanej kolejnej jazdy praktycznej
          </span>
          <span
            v-if="item.unfinished_past_practical_count > 0"
            class="attention-reason"
          >
            Niezakończone jazdy z przeszłości: {{ item.unfinished_past_practical_count }}
          </span>
          <span
            v-for="issue in item.document_issues"
            :key="issue.document_type"
            class="attention-reason"
          >
            {{ documentLabels[issue.document_type] }}:
            {{ issue.state === 'missing' ? 'brak dokumentu' : 'wymaga odświeżenia' }}
          </span>
          <span
            v-if="item.documents_check_unavailable"
            class="attention-warning"
          >
            Nie udało się ocenić świeżości dokumentów — sprawdź ręcznie.
          </span>
        </div>
        <button
          class="button ghost"
          type="button"
          @click="open(item)"
        >
          Zaplanuj kolejną jazdę
        </button>
      </li>
    </ul>
    <footer
      v-if="meta && meta.last_page > 1"
      class="attention-pagination"
    >
      <span>
        Strona {{ meta.page }} z {{ meta.last_page }}
      </span>
      <button
        class="button ghost"
        type="button"
        :disabled="loading || page <= 1"
        @click="page--"
      >
        Poprzednia
      </button>
      <button
        class="button ghost"
        type="button"
        :disabled="loading || page >= meta.last_page"
        @click="page++"
      >
        Następna
      </button>
    </footer>
    <p
      v-if="meta?.documents_check_unavailable"
      class="attention-warning"
    >
      Nie można było ocenić świeżości dokumentów dla {{ meta.documents_check_unavailable }} kursów. Nie są one automatycznie oznaczane jako zaległe.
    </p>
  </section>
</template>

<style scoped>
.student-attention-queue{margin:1rem 0}
.attention-header,.attention-pagination{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap}
.attention-header h2{margin:0}
.attention-header p{margin:.35rem 0;color:#596273;font-size:.875rem}
.attention-filters{display:flex;gap:.5rem;flex-wrap:wrap;margin:1rem 0}
.attention-filters button{border:1px solid #d1d5db;border-radius:8px;padding:.5rem .75rem;background:#fff}
.attention-filters button[aria-pressed=true]{border-color:#475569;background:#f1f5f9;font-weight:700}
.attention-list{list-style:none;padding:0;margin:0;display:grid;gap:.5rem}
.attention-list li{display:flex;justify-content:space-between;align-items:center;gap:1rem;border-top:1px solid #e5e7eb;padding:.85rem 0}
.attention-main{display:grid;gap:.25rem}
.attention-main span{font-size:.875rem;color:#596273}
.attention-reason{font-weight:600;color:#92400e!important}
.attention-warning{font-size:.8rem;color:#92400e}
.attention-pagination{justify-content:flex-end;margin-top:1rem}
@media(max-width:640px){.attention-list li{align-items:flex-start;flex-direction:column}}
</style>
