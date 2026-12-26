<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api } from '../ResourcesCore/api'

type SavedSegment = { id: string; subject_type: 'student'; name: string; filters: Record<string, unknown>; owner_membership_id: string; version: number; created_at: string; updated_at: string }
type StudentRow = { id: string; course_id: string; label: string; category: string; stage: string; started_at: string }

const props = defineProps<{ canView: boolean; canManage: boolean; canFinance: boolean; canProgress: boolean }>()
const saved = ref<SavedSegment[]>([])
const selectedId = ref('')
const rows = ref<StudentRow[]>([])
const name = ref('')
const editName = ref('')
const editOverdue = ref(false)
const editNoProgress = ref(false)
const overdue = ref(false)
const noProgress = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const selected = computed(() => saved.value.find(item => item.id === selectedId.value) ?? null)
const filters = computed(() => ({
  ...(props.canFinance && overdue.value ? { overdue: true } : {}),
  ...(props.canProgress && noProgress.value ? { no_progress: true } : {}),
}))

async function loadSaved() {
  const result = (await api<{ data: SavedSegment[] }>('/api/v1/sales/office-segments/saved?subject_type=student')).data
  saved.value = result.data
  if (!saved.value.some(item => item.id === selectedId.value)) selectedId.value = saved.value[0]?.id ?? ''
  if (selectedId.value) {
    syncEditor()
    await loadRows()
  } else {
    rows.value = []
    editName.value = ''
  }
}

function syncEditor() {
  const item = selected.value
  editName.value = item?.name ?? ''
  editOverdue.value = item?.filters.overdue === true
  editNoProgress.value = item?.filters.no_progress === true
}

async function selectSegment() {
  syncEditor()
  await loadRows()
}

async function loadRows() {
  if (!selectedId.value) return
  const result = (await api<{ data: StudentRow[] }>(
    '/api/v1/sales/office-segments?subject_type=student&saved_segment_id=' + encodeURIComponent(selectedId.value),
  )).data
  rows.value = result.data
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
        filters: {
          ...(props.canFinance && editOverdue.value ? { overdue: true } : {}),
          ...(props.canProgress && editNoProgress.value ? { no_progress: true } : {}),
        },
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
        <input
          v-model="overdue"
          type="checkbox"
          :disabled="busy"
        >
        Zaległość finansowa
      </label>
      <label v-if="canProgress">
        <input
          v-model="noProgress"
          type="checkbox"
          :disabled="busy"
        >
        Brak zarejestrowanego postępu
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
        <input
          v-model="editOverdue"
          type="checkbox"
          :disabled="busy"
        >
        Zaległość finansowa
      </label>
      <label v-if="canProgress">
        <input
          v-model="editNoProgress"
          type="checkbox"
          :disabled="busy"
        >
        Brak zarejestrowanego postępu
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
  </section>
</template>
