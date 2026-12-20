<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api } from '../ResourcesCore/api'

type Entry = {
  id: string
  starts_at: string
  ends_at: string | null
  status: string
  version: number
  breaks: Array<{ starts_at: string; ends_at: string | null }>
}
type Week = { week_start: string; week_end_exclusive: string; total_minutes: number; entries: Entry[] }

const loading = ref(false)
const error = ref('')
const week = ref<Week | null>(null)
const weekStart = ref(monday(new Date()))
const active = computed(() => week.value?.entries.find((entry) => entry.status === 'open') ?? null)
const activeBreak = computed(() => active.value?.breaks.find((item) => item.ends_at === null) ?? null)
const hours = computed(() => Math.floor((week.value?.total_minutes ?? 0) / 60))
const minutes = computed(() => (week.value?.total_minutes ?? 0) % 60)

function monday(date: Date): string {
  const value = new Date(date)
  value.setDate(value.getDate() - ((value.getDay() + 6) % 7))
  return value.toISOString().slice(0, 10)
}
function format(value: string | null): string {
  return value ? new Date(value).toLocaleString('pl-PL', { dateStyle: 'short', timeStyle: 'short' }) : '—'
}
async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    week.value = (await api<Week>(`/api/v1/work-time/weekly?week_start=${weekStart.value}`)).data
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : 'Nie udało się pobrać ewidencji.'
  } finally {
    loading.value = false
  }
}
async function command(path: string): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    await api(path, { method: 'POST', body: JSON.stringify({}) })
    await load()
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : 'Nie udało się zapisać operacji.'
  } finally {
    loading.value = false
  }
}
onMounted(load)
</script>

<template>
  <main class="workspace work-time-workspace">
    <header class="workspace-header">
      <div>
        <p class="eyebrow">Pracownicy</p>
        <h1>Ewidencja czasu pracy</h1>
        <p>Operacyjne przedziały pracy, przerwy i tygodniowe zestawienie czasu netto.</p>
      </div>
      <label>
        Tydzień od
        <input v-model="weekStart" type="date" @change="load">
      </label>
    </header>

    <section class="table-card">
      <h2>Rejestracja pracy</h2>
      <p v-if="active">Rozpoczęto: {{ format(active.starts_at) }}</p>
      <p v-else>Nie masz obecnie otwartego przedziału pracy.</p>
      <p v-if="activeBreak">Przerwa od: {{ format(activeBreak.starts_at) }}</p>
      <div class="work-time-actions">
        <button v-if="!active" class="button primary" :disabled="loading" @click="command('/api/v1/work-time/entries')">Rozpocznij pracę</button>
        <template v-else>
          <button v-if="!activeBreak" class="button" :disabled="loading" @click="command(`/api/v1/work-time/entries/${active.id}/breaks`)">Rozpocznij przerwę</button>
          <button v-else class="button" :disabled="loading" @click="command(`/api/v1/work-time/entries/${active.id}/breaks/end`)">Zakończ przerwę</button>
          <button class="button primary" :disabled="loading || !!activeBreak" @click="command(`/api/v1/work-time/entries/${active.id}/stop`)">Zakończ pracę</button>
        </template>
      </div>
      <p v-if="error" role="alert">{{ error }}</p>
    </section>

    <section class="table-card">
      <div class="work-time-summary">
        <div><h2>Podsumowanie tygodnia</h2><p>{{ week?.week_start }} – {{ week?.week_end_exclusive }}</p></div>
        <strong>{{ hours }} godz. {{ minutes }} min</strong>
      </div>
      <p v-if="loading">Ładowanie…</p>
      <table v-else-if="week?.entries.length">
        <thead><tr><th>Rozpoczęcie</th><th>Zakończenie</th><th>Przerwy</th><th>Status</th></tr></thead>
        <tbody>
          <tr v-for="entry in week.entries" :key="entry.id">
            <td>{{ format(entry.starts_at) }}</td>
            <td>{{ format(entry.ends_at) }}</td>
            <td>{{ entry.breaks.length }}</td>
            <td>{{ entry.status }}</td>
          </tr>
        </tbody>
      </table>
      <p v-else>Brak przedziałów pracy w wybranym tygodniu.</p>
    </section>
    <p class="work-time-disclaimer">Ewidencja ma charakter operacyjny. Nie jest modułem płacowym ani deklaracją zgodności ustawowej.</p>
  </main>
</template>

<style scoped>
.work-time-actions { display: flex; flex-wrap: wrap; gap: .75rem; margin-top: 1rem; }
.work-time-summary { display: flex; justify-content: space-between; align-items: center; gap: 1rem; }
.work-time-summary strong { font-size: 1.4rem; }
.work-time-disclaimer { color: var(--muted, #666); font-size: .875rem; }
</style>
