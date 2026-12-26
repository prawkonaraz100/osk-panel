<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api } from '../ResourcesCore/api'

type SavedSegment = { id: string; subject_type: 'student'; name: string; filters: Record<string, unknown>; owner_membership_id: string; version: number; created_at: string; updated_at: string }
type StudentRow = { id: string; course_id: string; label: string; category: string; stage: string; started_at: string }
type StudentPageMeta = { page: number; per_page: number; total: number; last_page: number }

const props = defineProps<{ canView: boolean; canManage: boolean; canFinance: boolean; canProgress: boolean; canCalendar: boolean }>()
const saved = ref<SavedSegment[]>([])
const selectedId = ref('')
const rows = ref<StudentRow[]>([])
const pageMeta = ref<StudentPageMeta>({ page: 1, per_page: 50, total: 0, last_page: 1 })
const name = ref('')
const editName = ref('')
const editOverdue = ref<'' | 'true' | 'false'>('')
const editNoProgress = ref<'' | 'true' | 'false'>('')
const overdue = ref<'' | 'true' | 'false'>('')
const noProgress = ref<'' | 'true' | 'false'>('')
const status = ref<string[]>([])
const stage = ref('')
const courseId = ref('')
const category = ref('')
const nextDueBefore = ref('')
const editStatus = ref<string[]>([])
const editStage = ref('')
const editCourseId = ref('')
const editCategory = ref('')
const editNextDueBefore = ref('')
const busy = ref(false)
const error = ref('')
const notice = ref('')
const selected = computed(() => saved.value.find(item => item.id === selectedId.value) ?? null)
function buildFilters(
  overdueValue: '' | 'true' | 'false',
  noProgressValue: '' | 'true' | 'false',
  statuses: string[],
  stageValue: string,
  courseValue: string,
  categoryValue: string,
  dueValue: string,
) {
  return {
    ...(props.canFinance && overdueValue !== '' ? { overdue: overdueValue === 'true' } : {}),
    ...(props.canProgress && noProgressValue !== '' ? { no_progress: noProgressValue === 'true' } : {}),
    ...(statuses.length ? { status: statuses } : {}),
    ...(stageValue ? { stage: stageValue } : {}),
    ...(courseValue.trim() ? { course_id: courseValue.trim() } : {}),
    ...(categoryValue.trim() ? { category: categoryValue.trim().toUpperCase() } : {}),
    ...(props.canCalendar && dueValue ? { next_due_before: dueValue } : {}),
  }
}
const filters = computed(() => buildFilters(overdue.value, noProgress.value, status.value, stage.value, courseId.value, category.value, nextDueBefore.value))

async function loadSaved() {
  const result = (await api<{ data: SavedSegment[] }>('/api/v1/sales/office-segments/saved?subject_type=student')).data
  saved.value = result.data
  if (!saved.value.some(item => item.id === selectedId.value)) selectedId.value = saved.value[0]?.id ?? ''
  if (selectedId.value) {
    syncEditor()
    await loadRows()
  } else {
    rows.value = []
    pageMeta.value = { page: 1, per_page: 50, total: 0, last_page: 1 }
    editName.value = ''
  }
}

function syncEditor() {
  const item = selected.value
  editName.value = item?.name ?? ''
  editOverdue.value = typeof item?.filters.overdue === 'boolean' ? String(item.filters.overdue) as 'true' | 'false' : ''
  editNoProgress.value = typeof item?.filters.no_progress === 'boolean' ? String(item.filters.no_progress) as 'true' | 'false' : ''
  editStatus.value = Array.isArray(item?.filters.status) ? item.filters.status.filter((value): value is string => typeof value === 'string') : []
  editStage.value = typeof item?.filters.stage === 'string' ? item.filters.stage : ''
  editCourseId.value = typeof item?.filters.course_id === 'string' ? item.filters.course_id : ''
  editCategory.value = typeof item?.filters.category === 'string' ? item.filters.category : ''
  editNextDueBefore.value = typeof item?.filters.next_due_before === 'string' ? item.filters.next_due_before : ''
}

async function selectSegment() {
  syncEditor()
  await loadRows()
}

async function loadRows(page = 1) {
  if (!selectedId.value) return
  const result = (await api<{ data: StudentRow[]; meta: StudentPageMeta }>(
    '/api/v1/sales/office-segments?subject_type=student&saved_segment_id=' + encodeURIComponent(selectedId.value) + '&page=' + page + '&per_page=50',
  )).data
  rows.value = result.data
  pageMeta.value = result.meta
}

async function createSegment() {
  if (!props.canManage || !name.value.trim()) return
  busy.value = true
  error.value = ''
  try {
    const created = (await api<SavedSegment>('/api/v1/sales/office-segments', {
      method: 'POST',
      body: JSON.stringify({ subject_type: 'student', name: name.value.trim(), filters: filters.value }),
    })).data
    name.value = ''
    notice.value = 'Zapisano prywatny segment kursantów.'
    await loadSaved()
    selectedId.value = created.id
    await loadRows()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zapisać segmentu.'
  } finally {
    busy.value = false
  }
}

async function updateSegment() {
  const item = selected.value
  if (!item || !props.canManage || !editName.value.trim()) return
  busy.value = true
  error.value = ''
  try {
    await api('/api/v1/sales/office-segments/' + item.id, {
      method: 'PATCH',
      headers: { 'If-Match': '"v' + item.version + '"' },
      body: JSON.stringify({
        name: editName.value.trim(),
        filters: buildFilters(editOverdue.value, editNoProgress.value, editStatus.value, editStage.value, editCourseId.value, editCategory.value, editNextDueBefore.value),
      }),
    })
    notice.value = 'Zapisano zmiany segmentu.'
    await loadSaved()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zmienić segmentu.'
  } finally {
    busy.value = false
  }
}

async function archiveSegment() {
  const item = selected.value
  if (!item || !props.canManage || !window.confirm('Zarchiwizować segment „' + item.name + '”? Dane kursantów pozostaną bez zmian.')) return
  busy.value = true
  error.value = ''
  try {
    await api('/api/v1/sales/office-segments/' + item.id + '/archive', {
      method: 'POST',
      headers: { 'If-Match': '"v' + item.version + '"' },
    })
    notice.value = 'Zarchiwizowano segment.'
    selectedId.value = ''
    await loadSaved()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zarchiwizować segmentu.'
  } finally {
    busy.value = false
  }
}

onMounted(async () => {
  if (!props.canView) return
  try {
    await loadSaved()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się pobrać segmentów kursantów.'
  }
})
</script>

<template>
  <section
    class="sales-card"
    aria-labelledby="office-student-segments-title"
  >
    <h2 id="office-student-segments-title">
      Segmenty kursantów biura
    </h2>
    <p>
      Segmenty są prywatne dla autora. Filtry korzystają z uprawnień i zakresów danych kursantów, kursów, finansów i postępu.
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
    <div
      v-if="canManage"
      class="sales-form-grid"
    >
      <label>
        Nazwa segmentu
        <input
          v-model="name"
          maxlength="80"
          placeholder="np. Kursanci bez postępu"
          :disabled="busy"
        >
      </label>
      <label v-if="canFinance">
        Zaległość finansowa
        <select
          v-model="overdue"
          :disabled="busy"
        >
          <option value="">Dowolna</option>
          <option value="true">Zaległość</option>
          <option value="false">Bez zaległości</option>
        </select>
      </label>
      <label v-if="canProgress">
        Postęp szkolenia
        <select
          v-model="noProgress"
          :disabled="busy"
        >
          <option value="">Dowolny</option>
          <option value="true">Brak postępu</option>
          <option value="false">Ma postęp</option>
        </select>
      </label>
      <label>
        Statusy kursu
        <select
          v-model="status"
          multiple
          :disabled="busy"
          aria-label="Statusy kursu"
        >
          <option value="enrolled">Zapisany</option>
          <option value="theory">Teoria</option>
          <option value="practical">Praktyka</option>
          <option value="internal_exam">Egzamin wewnętrzny</option>
          <option value="state_exam">Egzamin państwowy</option>
          <option value="completed">Ukończony</option>
          <option value="interrupted">Przerwany</option>
        </select>
      </label>
      <label>
        Etap kursu
        <select
          v-model="stage"
          :disabled="busy"
        >
          <option value="">Dowolny etap</option>
          <option value="enrolled">Zapisany</option>
          <option value="theory">Teoria</option>
          <option value="practical">Praktyka</option>
          <option value="internal_exam">Egzamin wewnętrzny</option>
          <option value="state_exam">Egzamin państwowy</option>
          <option value="completed">Ukończony</option>
          <option value="interrupted">Przerwany</option>
        </select>
      </label>
      <label>
        Kategoria prawa jazdy
        <input
          v-model="category"
          maxlength="16"
          placeholder="np. B"
          :disabled="busy"
        >
      </label>
      <label>
        ID kursu
        <input
          v-model="courseId"
          placeholder="UUID kursu"
          :disabled="busy"
        >
      </label>
      <label v-if="canCalendar">
        Termin jazdy do (ISO 8601)
        <input
          v-model="nextDueBefore"
          placeholder="2027-01-31T23:59:59Z"
          :disabled="busy"
        >
      </label>
      <button
        type="button"
        class="button primary"
        :disabled="busy || !name.trim()"
        @click="createSegment"
      >
        Zapisz segment
      </button>
    </div>
    <div class="sales-form-grid">
      <label>
        Zapisane segmenty
        <select
          v-model="selectedId"
          :disabled="busy"
          @change="selectSegment"
        >
          <option value="">
            Wybierz segment
          </option>
          <option
            v-for="item in saved"
            :key="item.id"
            :value="item.id"
          >
            {{ item.name }}
          </option>
        </select>
      </label>
      <button
        v-if="selected && canManage"
        type="button"
        class="button secondary"
        :disabled="busy"
        @click="archiveSegment"
      >
        Archiwizuj segment
      </button>
    </div>
    <div
      v-if="selected && canManage"
      class="sales-form-grid"
    >
      <label>
        Edytuj nazwę segmentu
        <input
          v-model="editName"
          maxlength="80"
          :disabled="busy"
        >
      </label>
      <label v-if="canFinance">
        Zaległość finansowa
        <select
          v-model="editOverdue"
          :disabled="busy"
        >
          <option value="">Dowolna</option>
          <option value="true">Zaległość</option>
          <option value="false">Bez zaległości</option>
        </select>
      </label>
      <label v-if="canProgress">
        Postęp szkolenia
        <select
          v-model="editNoProgress"
          :disabled="busy"
        >
          <option value="">Dowolny</option>
          <option value="true">Brak postępu</option>
          <option value="false">Ma postęp</option>
        </select>
      </label>
      <label>
        Statusy kursu
        <select
          v-model="editStatus"
          multiple
          :disabled="busy"
          aria-label="Statusy kursu"
        >
          <option value="enrolled">Zapisany</option>
          <option value="theory">Teoria</option>
          <option value="practical">Praktyka</option>
          <option value="internal_exam">Egzamin wewnętrzny</option>
          <option value="state_exam">Egzamin państwowy</option>
          <option value="completed">Ukończony</option>
          <option value="interrupted">Przerwany</option>
        </select>
      </label>
      <label>
        Etap kursu
        <select
          v-model="editStage"
          :disabled="busy"
        >
          <option value="">Dowolny etap</option>
          <option value="enrolled">Zapisany</option>
          <option value="theory">Teoria</option>
          <option value="practical">Praktyka</option>
          <option value="internal_exam">Egzamin wewnętrzny</option>
          <option value="state_exam">Egzamin państwowy</option>
          <option value="completed">Ukończony</option>
          <option value="interrupted">Przerwany</option>
        </select>
      </label>
      <label>
        Kategoria prawa jazdy
        <input
          v-model="editCategory"
          maxlength="16"
          placeholder="np. B"
          :disabled="busy"
        >
      </label>
      <label>
        ID kursu
        <input
          v-model="editCourseId"
          placeholder="UUID kursu"
          :disabled="busy"
        >
      </label>
      <label v-if="canCalendar">
        Termin jazdy do (ISO 8601)
        <input
          v-model="editNextDueBefore"
          placeholder="2027-01-31T23:59:59Z"
          :disabled="busy"
        >
      </label>
      <button
        type="button"
        class="button secondary"
        :disabled="busy || !editName.trim()"
        @click="updateSegment"
      >
        Zapisz zmiany
      </button>
    </div>
    <p v-if="selected">
      Wybrano: {{ selected.name }} · wersja {{ selected.version }}
    </p>
    <p v-if="selected">
      Wyniki: {{ pageMeta.total }} · strona {{ pageMeta.page }} z {{ pageMeta.last_page }} · jawne partie po {{ pageMeta.per_page }} rekordów.
    </p>
    <p v-if="!rows.length && selected">
      Brak kursantów spełniających zapisane kryteria.
    </p>
    <ul v-else>
      <li
        v-for="row in rows"
        :key="row.id + ':' + row.course_id"
      >
        {{ row.label }} — {{ row.category }} — {{ row.stage }}
      </li>
    </ul>
    <div
      v-if="selected && pageMeta.last_page > 1"
      class="view-scope-actions"
      aria-label="Stronicowanie segmentu"
    >
      <button
        type="button"
        class="button ghost"
        :disabled="busy || pageMeta.page <= 1"
        @click="loadRows(pageMeta.page - 1)"
      >
        Poprzednia partia
      </button>
      <button
        type="button"
        class="button ghost"
        :disabled="busy || pageMeta.page >= pageMeta.last_page"
        @click="loadRows(pageMeta.page + 1)"
      >
        Następna partia
      </button>
    </div>
  </section>
</template>
