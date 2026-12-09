<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type Publication = { id: string; slot_id: string; slot_version: number; driving_category_id: string; published_at: string; withdrawn_at: string | null }
type Inspection = { slot_id: string; slot_version: number; publication: Publication | null; matches_slot_version: boolean }
type Category = { id: string; code: string; label: string; active: boolean }
type Preview = { slot_id: string; slot_version: number; driving_category_id: string; starts_at: string; ends_at: string }

const props = defineProps<{ slotId: string; version: number; available: boolean; disabled: boolean }>()
const emit = defineEmits<{ busy: [value: boolean]; changed: [] }>()
const root = computed(() => '/api/v1/availability-slots/' + encodeURIComponent(props.slotId) + '/learner-publication')
const inspection = ref<Inspection | null>(null)
const categories = ref<Category[]>([])
const categoryId = ref('')
const preview = ref<Preview | null>(null)
const busy = ref(false)
const blocked = ref(false)
const error = ref('')
const notice = ref('')
const current = computed(() => inspection.value?.slot_version === props.version)
const canPreview = computed(() => !props.disabled && !busy.value && !blocked.value && current.value && props.available && categories.value.some(item => item.id === categoryId.value))
const canPublish = computed(() => canPreview.value && preview.value?.slot_version === props.version && preview.value?.driving_category_id === categoryId.value)
const publication = computed(() => inspection.value?.publication ?? null)

function setBusy(value: boolean): void {
  busy.value = value
  emit('busy', value)
}
function failure(caught: unknown): void {
  blocked.value = true
  preview.value = null
  if (caught instanceof ApiError && caught.status === 404) {
    error.value = 'Udostępnianie kursantom jest wyłączone lub poza Twoimi uprawnieniami.'
  } else if (caught instanceof ApiError && caught.status === 409) {
    error.value = 'Termin lub zasoby uległy zmianie. Odśwież terminy i sprawdź ponownie.'
  } else if (caught instanceof ApiError && caught.status === 422) {
    error.value = Object.values(caught.fields).flat()[0] ?? caught.message
  } else {
    error.value = 'Nie potwierdzono stanu publikacji. Odśwież terminy przed kolejną operacją.'
  }
}
async function load(): Promise<void> {
  if (busy.value) return
  setBusy(true)
  error.value = ''
  blocked.value = false
  preview.value = null
  inspection.value = null
  try {
    const { data } = await api<Inspection>(root.value, { cache: 'no-store' })
    inspection.value = data
    const catalog = await api<Category[]>('/api/v1/driving-categories')
    categories.value = catalog.data.filter(item => item.active)
    categoryId.value = data.publication?.driving_category_id ?? ''
  } catch (caught: unknown) {
    failure(caught)
  } finally {
    setBusy(false)
  }
}
async function check(): Promise<void> {
  if (!canPreview.value) return
  setBusy(true)
  error.value = ''
  notice.value = ''
  preview.value = null
  try {
    const query = new URLSearchParams({ driving_category_id: categoryId.value, slot_version: String(props.version) })
    const { data } = await api<Preview>(root.value + '/preview?' + query, { cache: 'no-store' })
    preview.value = data
    notice.value = 'Weryfikacja poprawna. Dostępność zostanie sprawdzona ponownie przy publikacji i rezerwacji.'
  } catch (caught: unknown) {
    failure(caught)
  } finally {
    setBusy(false)
  }
}
async function publish(): Promise<void> {
  if (!canPublish.value) return
  await mutate(root.value, { driving_category_id: categoryId.value }, 'Termin udostępniony kursantom.', true)
}
async function withdraw(): Promise<void> {
  if (props.disabled || busy.value || blocked.value || !publication.value) return
  if (!window.confirm('Wycofać tę ofertę? Nie anuluje to istniejącej rezerwacji.')) return
  await mutate(root.value + '/' + encodeURIComponent(publication.value.id) + '/withdraw', {}, 'Oferta wycofana.', false)
}
async function mutate(path: string, payload: object, message: string, versioned: boolean): Promise<void> {
  setBusy(true)
  preview.value = null
  error.value = ''
  notice.value = ''
  try {
    await api<Publication>(path, {
      method: 'POST',
      idempotent: true,
      headers: versioned ? { 'If-Match': '"v' + props.version + '"' } : {},
      body: JSON.stringify(payload),
    })
    notice.value = message
    emit('changed')
  } catch (caught: unknown) {
    failure(caught)
  } finally {
    setBusy(false)
  }
  if (!blocked.value) await load()
}
onMounted(() => { void load() })
</script>

<template>
  <section
    class="publication-panel"
    data-testid="learner-publication-panel"
  >
    <h4>Samodzielne rezerwacje kursantów</h4>
    <p v-if="busy">
      Wczytywanie lub zapisywanie…
    </p>
    <p
      v-if="error"
      class="flash error"
      role="alert"
    >
      {{ error }}
    </p>
    <p
      v-if="notice"
      class="flash success"
      role="status"
    >
      {{ notice }}
    </p>
    <template v-if="inspection">
      <p data-testid="learner-publication-status">
        {{ !publication ? 'Termin nieudostępniony' : inspection.matches_slot_version ? 'Oferta opublikowana' : 'Oferta nieaktualna — zmieniono termin' }}
      </p>
      <p>Publikacja nie gwarantuje dostępności dla każdego kursanta i nie blokuje zasobów.</p>
      <p v-if="!current">
        Zmieniono wersję terminu. Odśwież listę terminów.
      </p>
      <fieldset :disabled="disabled || busy || blocked">
        <template v-if="available">
          <label>
            Kategoria prawa jazdy
            <select
              v-model="categoryId"
              @change="preview = null"
            >
              <option value="">
                Wybierz kategorię
              </option>
              <option
                v-for="category in categories"
                :key="category.id"
                :value="category.id"
              >
                {{ category.code }}
              </option>
            </select>
          </label>
          <button
            class="button ghost"
            type="button"
            :disabled="!canPreview"
            @click="check"
          >
            Sprawdź możliwość publikacji
          </button>
          <button
            class="button primary"
            type="button"
            :disabled="!canPublish"
            @click="publish"
          >
            Udostępnij kursantom
          </button>
        </template>
        <button
          v-if="publication"
          class="button ghost"
          type="button"
          @click="withdraw"
        >
          Wycofaj ofertę dla kursantów
        </button>
      </fieldset>
    </template>
    <button
      v-if="blocked"
      class="button ghost"
      type="button"
      :disabled="disabled || busy"
      @click="load"
    >
      Sprawdź ponownie stan publikacji
    </button>
  </section>
</template>

<style scoped>
.publication-panel { border-top: 1px solid #dfe3e8; padding: 12px 0; margin-top: 12px; }
.publication-panel h4 { margin: 0 0 8px; }
.publication-panel p { margin: 6px 0; }
.publication-panel fieldset { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; border: 0; padding: 8px 0; }
.publication-panel label { display: grid; gap: 4px; font-size: 13px; font-weight: 600; }
.publication-panel select { padding: 9px; border: 1px solid #b7c1cc; border-radius: 4px; background: white; }
.publication-panel button { cursor: pointer; padding: 8px 12px; border: 1px solid #aeb8c2; border-radius: 4px; background: white; color: #17212b; font-weight: 600; }
.publication-panel button.primary { background: #efc54f; border-color: #efc54f; }
.publication-panel button:disabled { opacity: .55; cursor: not-allowed; }
@media (max-width: 640px) { .publication-panel fieldset { display: grid; } }
</style>
