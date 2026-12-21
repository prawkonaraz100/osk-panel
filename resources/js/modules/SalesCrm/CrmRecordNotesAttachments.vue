<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { api, officeHeaders } from '../ResourcesCore/api'

type Note = { id: string; body: string; created_at: string; created_by_membership_id: string; redacted: boolean; redacted_at: string | null; redacted_by_membership_id: string | null }
type Attachment = { id: string; filename: string; media_type: string; size_bytes: number; created_at: string; created_by_membership_id: string }
const props = defineProps<{ entityType: 'sales_lead' | 'student' | 'course_enrollment'; recordId: string }>()
const permissions = new Set([
  document.querySelector<HTMLMetaElement>('meta[name="sales-permissions"]')?.content ?? '',
].join(',').split(',').map(value => value.trim()).filter(Boolean))
const can = (code: string) => permissions.has(code)
const canReadNotes = computed(() => can('crm_notes.view'))
const canWriteNotes = computed(() => can('crm_notes.manage'))
const canReadFiles = computed(() => can('crm_attachments.view'))
const canWriteFiles = computed(() => can('crm_attachments.manage'))
const notes = ref<Note[]>([]), attachments = ref<Attachment[]>([])
const noteLoading = ref(false), fileLoading = ref(false), noteError = ref(''), fileError = ref('')
const noteBody = ref(''), noteBusy = ref(false), redacting = ref<string | null>(null)
const uploadBusy = ref(false), uploadMessage = ref('')
const base = computed(() => '/api/v1/crm/records/' + props.entityType + '/' + props.recordId)
const readableSize = (size: number) => size < 1024 * 1024 ? Math.ceil(size / 1024) + ' KB' : (size / 1024 / 1024).toFixed(1) + ' MB'

async function loadNotes(): Promise<void> {
  if (!canReadNotes.value) return
  noteLoading.value = true; noteError.value = ''
  try { notes.value = (await api<{data: Note[]}>(base.value + '/notes')).data.data }
  catch (error) { noteError.value = error instanceof Error ? error.message : 'Nie udało się pobrać notatek.' }
  finally { noteLoading.value = false }
}
async function loadAttachments(): Promise<void> {
  if (!canReadFiles.value) return
  fileLoading.value = true; fileError.value = ''
  try { attachments.value = (await api<{data: Attachment[]}>(base.value + '/attachments')).data.data }
  catch (error) { fileError.value = error instanceof Error ? error.message : 'Nie udało się pobrać załączników.' }
  finally { fileLoading.value = false }
}
async function addNote(): Promise<void> {
  if (!noteBody.value.trim()) return
  noteBusy.value = true; noteError.value = ''
  try {
    await api(base.value + '/notes', { method: 'POST', idempotent: true, body: JSON.stringify({ body: noteBody.value }) })
    noteBody.value = ''; await loadNotes()
  } catch (error) { noteError.value = error instanceof Error ? error.message : 'Nie udało się dodać notatki.' }
  finally { noteBusy.value = false }
}
async function redactNote(note: Note): Promise<void> {
  const reason = window.prompt('Powód anonimizacji notatki (min. 3 znaki):')
  if (!reason || reason.trim().length < 3) return
  redacting.value = note.id; noteError.value = ''
  try {
    await api(base.value + '/notes/' + note.id + '/redact', { method: 'POST', idempotent: true, body: JSON.stringify({ reason: reason.trim() }) })
    await loadNotes()
  } catch (error) { noteError.value = error instanceof Error ? error.message : 'Nie udało się zanonimizować notatki.' }
  finally { redacting.value = null }
}
function openFilePicker(): void {
  if (uploadBusy.value) return
  const input = document.createElement('input')
  input.type = 'file'
  input.accept = 'application/pdf,image/jpeg,image/png,image/webp'
  input.addEventListener('change', () => {
    const file = input.files?.[0]
    input.remove()
    if (file) void uploadFile(file)
  }, { once: true })
  input.addEventListener('cancel', () => input.remove(), { once: true })
  input.click()
}

async function uploadFile(file: File): Promise<void> {
  if (!file) return
  uploadBusy.value = true; uploadMessage.value = ''; fileError.value = ''
  try {
    const allowed = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp']
    if (!allowed.includes(file.type) || file.size < 1 || file.size > 15 * 1024 * 1024) throw new Error('Dozwolony jest PDF/JPEG/PNG/WebP do 15 MB.')
    const bytes = await file.arrayBuffer()
    const digest = await crypto.subtle.digest('SHA-256', bytes)
    const hash = [...new Uint8Array(digest)].map(value => value.toString(16).padStart(2, '0')).join('')
    const reservation = (await api<{upload_id:string;upload_url:string}>('/api/v1/uploads/presign', {
      method: 'POST', idempotent: true,
      body: JSON.stringify({ purpose: 'crm_attachment', filename: file.name, declared_mime: file.type,
        size_bytes: file.size, sha256: hash, parent_type: props.entityType, parent_id: props.recordId }),
    })).data
    const putResponse = await fetch(reservation.upload_url, { method: 'PUT', headers: { 'Content-Type': file.type }, body: bytes })
    if (!putResponse.ok) throw new Error('Nie udało się przesłać pliku do bezpiecznego magazynu.')
    await api('/api/v1/uploads/' + reservation.upload_id + '/complete', { method: 'POST', idempotent: true, body: JSON.stringify({ sha256: hash }) })
    uploadMessage.value = 'Załącznik został bezpiecznie dodany.'
    await loadAttachments()
  } catch (error) { fileError.value = error instanceof Error ? error.message : 'Nie udało się dodać załącznika.' }
  finally { uploadBusy.value = false }
}
async function downloadFile(file: Attachment): Promise<void> {
  fileError.value = ''
  try {
    const response = await fetch(base.value + '/attachments/' + file.id + '/download', { credentials: 'same-origin', headers: { Accept: '*/*', ...officeHeaders() } })
    if (!response.ok) throw new Error('Nie udało się pobrać załącznika.')
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement('a'); link.href = url; link.download = file.filename; link.click()
    URL.revokeObjectURL(url)
  } catch (error) { fileError.value = error instanceof Error ? error.message : 'Nie udało się pobrać załącznika.' }
}
async function deleteFile(file: Attachment): Promise<void> {
  if (!window.confirm('Usunąć załącznik „' + file.filename + '”?')) return
  fileError.value = ''
  try { await api(base.value + '/attachments/' + file.id, { method: 'DELETE', idempotent: true }); await loadAttachments() }
  catch (error) { fileError.value = error instanceof Error ? error.message : 'Nie udało się usunąć załącznika.' }
}
watch(() => [props.entityType, props.recordId], () => { void loadNotes(); void loadAttachments() })
onMounted(() => { void loadNotes(); void loadAttachments() })
</script>

<template>
  <section
    class="crm-record-files"
    aria-labelledby="crm-record-files-title"
  >
    <h3 id="crm-record-files-title">
      Notatki i załączniki
    </h3>
    <section
      v-if="canReadNotes"
      class="crm-record-files__section"
      aria-label="Notatki"
    >
      <h4>
        Notatki
      </h4>
      <p
        v-if="noteLoading"
        role="status"
      >
        Ładowanie notatek…
      </p>
      <p
        v-else-if="!notes.length && !noteError"
        class="muted"
      >
        Brak notatek.
      </p>
      <p
        v-if="noteError"
        role="alert"
      >
        {{ noteError }}
        <button
          type="button"
          @click="loadNotes"
        >
          Ponów
        </button>
      </p>
      <ul v-if="notes.length">
        <li
          v-for="note in notes"
          :key="note.id"
        >
          <p>
            {{ note.body }}
          </p>
          <small>
            Dodano: {{ new Date(note.created_at).toLocaleString('pl-PL') }} · użytkownik {{ note.created_by_membership_id }}
          </small>
          <small v-if="note.redacted_at">
            Zanonimizowano: {{ new Date(note.redacted_at).toLocaleString('pl-PL') }} · użytkownik {{ note.redacted_by_membership_id }}
          </small>
          <button
            v-if="canWriteNotes && !note.redacted"
            type="button"
            :disabled="redacting === note.id"
            @click="redactNote(note)"
          >
            Anonimizuj notatkę
          </button>
        </li>
      </ul>
      <form
        v-if="canWriteNotes"
        @submit.prevent="addNote"
      >
        <label for="crm-note-body">
          Dodaj notatkę
        </label>
        <textarea
          id="crm-note-body"
          v-model="noteBody"
          maxlength="5000"
          rows="3"
          required
        />
        <button
          type="submit"
          :disabled="noteBusy || !noteBody.trim()"
        >
          Dodaj notatkę
        </button>
      </form>
    </section>
    <section
      v-if="canReadFiles"
      class="crm-record-files__section"
      aria-label="Załączniki"
    >
      <h4>
        Załączniki
      </h4>
      <p
        v-if="fileLoading"
        role="status"
      >
        Ładowanie załączników…
      </p>
      <p
        v-else-if="!attachments.length && !fileError"
        class="muted"
      >
        Brak załączników.
      </p>
      <p
        v-if="fileError"
        role="alert"
      >
        {{ fileError }}
        <button
          type="button"
          @click="loadAttachments"
        >
          Ponów
        </button>
      </p>
      <ul v-if="attachments.length">
        <li
          v-for="file in attachments"
          :key="file.id"
        >
          <span>
            {{ file.filename }} · {{ readableSize(file.size_bytes) }}
          </span>
          <button
            type="button"
            @click="downloadFile(file)"
          >
            Pobierz
          </button>
          <button
            v-if="canWriteFiles"
            type="button"
            @click="deleteFile(file)"
          >
            Usuń
          </button>
        </li>
      </ul>
      <button
        v-if="canWriteFiles"
        type="button"
        :disabled="uploadBusy"
        @click="openFilePicker"
      >
        Dodaj plik (PDF, JPEG, PNG, WebP; do 15 MB)
      </button>
      <p
        v-if="uploadBusy"
        role="status"
      >
        Przesyłanie i weryfikacja pliku…
      </p>
      <p
        v-if="uploadMessage"
        role="status"
      >
        {{ uploadMessage }}
      </p>
    </section>
    <p
      v-if="!canReadNotes && !canReadFiles"
      class="muted"
    >
      Notatki i załączniki są niedostępne — wymagają jawnie nadanych uprawnień.
    </p>
  </section>
</template>

<style scoped>
.crm-record-files { display: grid; gap: .75rem; min-width: 0; }
.crm-record-files__section { display: grid; gap: .6rem; padding: .9rem; border: 1px solid var(--border-subtle, #d6dbe1); border-radius: .75rem; min-width: 0; }
.crm-record-files h3, .crm-record-files h4 { margin: 0; }
.crm-record-files ul { display: grid; gap: .65rem; padding-left: 1.2rem; margin: 0; }
.crm-record-files li { overflow-wrap: anywhere; }
.crm-record-files form, .crm-record-files label { display: grid; gap: .4rem; min-width: 0; }
.crm-record-files textarea, .crm-record-files input { max-width: 100%; }
.crm-record-files li button { margin: .25rem .4rem 0 0; }
.muted { color: var(--text-muted, #68717d); }
@media (max-width: 640px) { .crm-record-files__section { padding: .65rem; } .crm-record-files li { display: grid; gap: .3rem; } }
</style>
