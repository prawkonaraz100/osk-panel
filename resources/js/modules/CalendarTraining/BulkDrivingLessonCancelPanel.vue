<script setup lang="ts">
import { computed, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { localMinute } from './warsawTime'

type Lesson = {
  source_id: string
  source_kind: string
  event_type: string
  name: string | null
  starts_at: string
  ends_at: string
  status: string
  version: number
  student_id: string | null
}
const props = defineProps<{ events: Lesson[]; organizationTimezone: string; initialSelectedIds?: string[]; selectionScopeIds?: string[] }>()
const emit = defineEmits<{ close: []; saved: [count: number] }>()
const selectedIds = ref<string[]>(props.initialSelectedIds?.slice(0, 20) ?? [])
const reason = ref('')
const busy = ref(false)
const error = ref('')
const notice = ref('')
const lessons = computed(() => props.events
  .filter(item => item.source_kind === 'training_session' && item.event_type === 'driving_lesson' && item.status === 'planned' && (!props.selectionScopeIds || props.selectionScopeIds.includes(item.source_id)))
  .sort((left, right) => left.starts_at.localeCompare(right.starts_at)))
const selected = computed(() => lessons.value.filter(item => selectedIds.value.includes(item.source_id)))
const validReason = computed(() => reason.value.trim().length > 0 && reason.value.trim().length <= 1000)

function toggle(id: string, checked: boolean): void {
  if (checked && !selectedIds.value.includes(id) && selectedIds.value.length < 20) {
    selectedIds.value = [...selectedIds.value, id]
  } else if (!checked) {
    selectedIds.value = selectedIds.value.filter(value => value !== id)
  }
}

async function cancelSelected(): Promise<void> {
  if (busy.value || selected.value.length < 2 || selected.value.length > 20 || !validReason.value) return
  const prompt = 'Anulować ' + selected.value.length + ' zaplanowane jazdy? Zasoby zostaną zwolnione, a każda anulacja będzie zapisana w historii. Operacja jest atomowa — konflikt lub nieaktualna wersja przerwie całość.'
  if (!window.confirm(prompt)) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const { data } = await api<{ count: number; cancelled: Array<{ id: string }> }>('/api/v1/calendar/driving-lessons/bulk-cancel', {
      method: 'POST',
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({
        reason: reason.value.trim(),
        updates: selected.value.map(item => ({ training_session_id: item.source_id, version: item.version })),
      }),
    })
    notice.value = 'Anulowano ' + data.count + ' jazdy. Zasoby zwolniono, a powód zapisano w historii każdej jazdy.'
    emit('saved', data.count)
  } catch (cause) {
    if (cause instanceof ApiError && [409, 412, 428].includes(cause.status)) {
      error.value = 'Co najmniej jedna jazda zmieniła się lub nie może być anulowana. Nie anulowano żadnej; odśwież kalendarz i ponów wybór.'
    } else if (cause instanceof ApiError) {
      error.value = Object.values(cause.fields).flat()[0] ?? cause.message
    } else {
      error.value = cause instanceof Error ? cause.message : 'Nie udało się anulować zaznaczonych jazd.'
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section
    class="bulk-cancel-backdrop"
    role="presentation"
    data-testid="bulk-cancel-backdrop"
  >
    <div
      class="bulk-cancel-dialog"
      role="dialog"
      aria-modal="true"
      aria-labelledby="bulk-cancel-title"
      data-testid="bulk-driving-lesson-cancel"
      @keydown.esc.stop.prevent="!busy && emit('close')"
    >
      <header>
        <div>
          <h2 id="bulk-cancel-title">
            Zbiorcze anulowanie jazd
          </h2>
          <p>
            Wybierz 2–20 zaplanowanych jazd z aktualnie załadowanego okresu. Strefa OSK: {{ organizationTimezone }}.
          </p>
        </div>
        <button
          type="button"
          :disabled="busy"
          @click="emit('close')"
        >
          Zamknij
        </button>
      </header>
      <label class="bulk-cancel-reason">
        Wspólny powód anulowania (zapisany w historii każdej jazdy)
        <textarea
          v-model="reason"
          rows="3"
          maxlength="1000"
          required
          :disabled="busy"
          data-testid="bulk-cancel-reason"
        />
      </label>
      <p class="bulk-cancel-help">
        Anulowanie wymaga uprawnienia training_sessions.cancel. Każda jazda musi być nadal zaplanowana i mieć aktualną wersję. Operacja zwalnia zajęte zasoby i zapisuje osobny wpis audytowy dla każdej jazdy. Nie wysyła SMS, e-maili ani powiadomień push.
      </p>
      <div class="bulk-cancel-list">
        <label
          v-for="lesson in lessons"
          :key="lesson.source_id"
          class="bulk-cancel-row"
        >
          <input
            type="checkbox"
            :checked="selectedIds.includes(lesson.source_id)"
            :disabled="busy || (selectedIds.length >= 20 && !selectedIds.includes(lesson.source_id))"
            @change="toggle(lesson.source_id, ($event.target as HTMLInputElement).checked)"
          >
          <span>
            <strong>{{ lesson.name || 'Jazda praktyczna' }}</strong>
            <small>
              {{ localMinute(lesson.starts_at, organizationTimezone) }}–{{ localMinute(lesson.ends_at, organizationTimezone) }} · {{ lesson.student_id ? 'Kursant przypisany' : 'Bez kursanta' }}
            </small>
          </span>
        </label>
        <p v-if="lessons.length === 0">
          W aktualnie załadowanym okresie nie ma zaplanowanych jazd do anulowania.
        </p>
      </div>
      <p
        v-if="error"
        role="alert"
        class="bulk-cancel-error"
      >
        {{ error }}
      </p>
      <p
        v-if="notice"
        role="status"
        class="bulk-cancel-notice"
      >
        {{ notice }}
      </p>
      <footer>
        <span>{{ selected.length }} / 20 zaznaczonych</span>
        <button
          type="button"
          :disabled="busy"
          @click="emit('close')"
        >
          Anuluj
        </button>
        <button
          class="button danger"
          type="button"
          data-testid="confirm-bulk-cancel"
          :disabled="busy || selected.length < 2 || selected.length > 20 || !validReason"
          @click="cancelSelected"
        >
          {{ busy ? 'Anulowanie…' : 'Anuluj zaznaczone jazdy' }}
        </button>
      </footer>
    </div>
  </section>
</template>

<style scoped>
.bulk-cancel-backdrop { position: fixed; inset: 0; z-index: 80; display: grid; place-items: center; overflow-y: auto; padding: 18px; background: rgb(17 24 39 / 48%); }
.bulk-cancel-dialog { width: min(760px, 100%); max-height: 92vh; overflow: auto; padding: 20px; border-radius: 12px; background: white; color: #17212b; box-shadow: 0 12px 48px rgb(0 0 0 / 24%); }
.bulk-cancel-dialog header, .bulk-cancel-dialog footer { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; }
.bulk-cancel-dialog header p, .bulk-cancel-help { color: #64748b; font-size: 13px; }
.bulk-cancel-reason { display: grid; gap: 6px; margin: 14px 0; }
.bulk-cancel-reason textarea { width: 100%; min-height: 76px; }
.bulk-cancel-list { display: grid; gap: 8px; max-height: 38vh; overflow-y: auto; margin: 12px 0; }
.bulk-cancel-row { display: flex; align-items: flex-start; gap: 10px; padding: 10px; border: 1px solid #e2e8f0; border-radius: 8px; }
.bulk-cancel-row small { display: block; color: #64748b; }
.bulk-cancel-error { color: #b91c1c; }
.bulk-cancel-notice { color: #166534; }
@media (max-width: 560px) { .bulk-cancel-dialog { padding: 14px; } .bulk-cancel-dialog footer { align-items: stretch; } }
</style>
