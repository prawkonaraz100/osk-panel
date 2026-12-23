<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { localMinute } from './warsawTime'

type Lesson = {
  source_id: string; event_type: string; name: string | null; starts_at: string; ends_at: string
  student_id: string | null; instructor_id: string | null; vehicle_id: string | null
  location_id: string | null; status: string; version: number
}
type Staff = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Vehicle = { id: string; registration_number: string; make: string; model: string; archived_at: string | null }
type Location = { id: string; name: string; street_and_number: string; city_name: string; archived_at: string | null }
type Preview = { state: 'pending' | 'available' | 'conflict' | 'error'; conflicts: Array<{resource:string;source_kind:string;starts_at:string;ends_at:string}>; blockers: Array<{message:string}>; warnings: Array<{message:string}>; error:string }
const props = defineProps<{events:Lesson[]; instructors:Staff[]; vehicles:Vehicle[]; locations:Location[]; organizationTimezone:string; initialSelectedIds?:string[]; selectionScopeIds?:string[]}>()
const emit = defineEmits<{close:[]; saved:[count:number]}>()
const firstInstructorSelect = ref<HTMLSelectElement | null>(null)

onMounted(async () => {
  await nextTick()
  firstInstructorSelect.value?.focus()
})
const selected = ref<string[]>(props.initialSelectedIds?.slice(0, 20) ?? [])
const instructorId = ref('')
const vehicleId = ref('')
const locationId = ref('')
const previews = ref<Record<string,Preview>>({})
const skipped = ref<string[]>([])
const busy = ref(false)
const loading = ref(false)
const error = ref('')
const sequence = ref(0)
const search = ref('')
const lessons = computed(() => props.events.filter(x => x.event_type === 'driving_lesson' && x.status === 'planned' && x.source_id && (!props.selectionScopeIds || props.selectionScopeIds.includes(x.source_id))).sort((a,b)=>a.starts_at.localeCompare(b.starts_at)))
function normalizeSearch(value: string): string {
  return value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('pl-PL').trim()
}
function instructorLabel(id: string | null): string {
  if (!id) return 'Brak instruktora'
  const person = props.instructors.find(item => item.id === id)
  return person ? `${person.first_name} ${person.last_name}` : 'Instruktor niedostępny'
}
function vehicleLabel(id: string | null): string {
  if (!id) return 'Brak pojazdu'
  const vehicle = props.vehicles.find(item => item.id === id)
  return vehicle ? `${vehicle.registration_number} · ${vehicle.make} ${vehicle.model}` : 'Pojazd niedostępny'
}
function locationLabel(id: string | null): string {
  if (!id) return 'Brak lokalizacji'
  const location = props.locations.find(item => item.id === id)
  return location ? `${location.name} · ${location.city_name}` : 'Lokalizacja niedostępna'
}
function localDate(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', {
    timeZone: props.organizationTimezone,
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
  }).format(new Date(value))
}
const visibleLessons = computed(() => {
  const term = normalizeSearch(search.value)
  if (!term) return lessons.value
  return lessons.value.filter(lesson => normalizeSearch([
    lesson.name ?? '',
    lesson.starts_at,
    localDate(lesson.starts_at),
    localMinute(lesson.starts_at, props.organizationTimezone),
    lesson.student_id ?? '',
    instructorLabel(lesson.instructor_id),
    vehicleLabel(lesson.vehicle_id),
    locationLabel(lesson.location_id),
  ].join(' ')).includes(term))
})
const chosen = computed(() => lessons.value.filter(x => selected.value.includes(x.source_id)))
const eligible = computed(() => chosen.value.filter(x => previews.value[x.source_id]?.state === 'available'))
const conflicted = computed(() => chosen.value.filter(x => previews.value[x.source_id]?.state === 'conflict'))
const allReviewed = computed(() => chosen.value.length >= 2 && chosen.value.every(x => ['available','conflict'].includes(previews.value[x.source_id]?.state ?? '')))
const canSave = computed(() => !busy.value && !loading.value && allReviewed.value && conflicted.value.every(x => skipped.value.includes(x.source_id)) && eligible.value.length >= 2)

watch([selected, instructorId, vehicleId, locationId], () => { void refreshPreviews() }, { deep:true })
async function refreshPreviews(): Promise<void> {
  const current = ++sequence.value
  previews.value = {}
  skipped.value = []
  if (chosen.value.length === 0 || (!instructorId.value && !vehicleId.value && !locationId.value)) { loading.value = false; return }
  loading.value = true
  const snapshot = [...chosen.value]
  previews.value = Object.fromEntries(snapshot.map(lesson => [lesson.source_id, {state:'pending',conflicts:[],blockers:[],warnings:[],error:''}]))
  await Promise.all(snapshot.map(async lesson => {
    try {
      const result = await api<{available:boolean;conflicts:Preview['conflicts'];document_checks:{blockers:Preview['blockers'];warnings:Preview['warnings']}}>(
        '/api/v1/calendar/driving-lessons/' + encodeURIComponent(lesson.source_id) + '/reschedule-preflight',
        {method:'POST',body:JSON.stringify({
          starts_at:lesson.starts_at, ends_at:lesson.ends_at,
          instructor_id:instructorId.value || lesson.instructor_id,
          vehicle_id:vehicleId.value || lesson.vehicle_id, location_id:locationId.value || lesson.location_id,
        })},
      )
      if (current !== sequence.value) return
      const blocked = result.data.conflicts.length > 0 || result.data.document_checks.blockers.length > 0 || !result.data.available
      previews.value = {...previews.value,[lesson.source_id]:{
        state:blocked?'conflict':'available',conflicts:result.data.conflicts,
        blockers:result.data.document_checks.blockers,warnings:result.data.document_checks.warnings,error:'',
      }}
    } catch (caught) {
      if (current !== sequence.value) return
      previews.value = {...previews.value,[lesson.source_id]:{
        state:'error',conflicts:[],blockers:[],warnings:[],
        error:caught instanceof ApiError ? caught.message : 'Nie udało się sprawdzić dostępności.',
      }}
    }
  }))
  if (current === sequence.value) loading.value = false
}
function toggle(id:string, checked:boolean):void {
  if (checked && selected.value.length < 20) selected.value=[...selected.value,id]
  else if (!checked) selected.value=selected.value.filter(x=>x!==id)
}
function toggleSkip(id:string, checked:boolean):void {
  skipped.value=checked?[...skipped.value,id]:skipped.value.filter(x=>x!==id)
}
async function save():Promise<void> {
  if (!canSave.value) return
  busy.value=true; error.value=''
  try {
    const updates=eligible.value.map(lesson=>({
      training_session_id:lesson.source_id,version:lesson.version,
      starts_at:lesson.starts_at,ends_at:lesson.ends_at,
      instructor_id:instructorId.value || lesson.instructor_id,
      vehicle_id:vehicleId.value || lesson.vehicle_id,location_id:locationId.value || lesson.location_id,
    }))
    const result=await api<{count:number}>('/api/v1/calendar/driving-lessons/bulk-reschedule',{
      method:'POST',headers:{'Idempotency-Key':crypto.randomUUID()},body:JSON.stringify({updates}),
    })
    emit('saved',result.data.count)
  } catch(caught) {
    error.value=caught instanceof ApiError?[...Object.values(caught.fields).flat(),caught.message].find(Boolean) ?? 'Nie udało się zapisać zmian.':caught instanceof Error?caught.message:'Nie udało się zapisać zmian.'
  } finally { busy.value=false }
}
function resourceLabel(key:string):string {
  return ({student:'Kursant',instructor:'Instruktor',vehicle:'Pojazd',location:'Lokalizacja',instructor_absence:'Nieobecność instruktora'} as Record<string,string>)[key]??'Zasób'
}
</script>

<template>
  <section
    class="bulk-reassign-backdrop"
    role="presentation"
  >
    <div
      class="bulk-reassign-dialog"
      role="dialog"
      aria-modal="true"
      aria-labelledby="bulk-reassign-title"
      data-testid="bulk-resource-reassign"
      @keydown.esc.stop.prevent="!busy && emit('close')"
    >
      <header>
        <div>
          <h2 id="bulk-reassign-title">
            Zbiorcza zmiana instruktora, pojazdu lub lokalizacji
          </h2>
          <p>
            Podgląd dostępności dla każdej jazdy. Strefa OSK: {{ organizationTimezone }}.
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
      <div class="bulk-reassign-controls">
        <label>
          Nowy instruktor
          <select
            ref="firstInstructorSelect"
            v-model="instructorId"
            :disabled="busy"
          >
            <option value="">Bez zmiany</option>
            <option
              v-for="x in instructors.filter(v => !v.archived_at)"
              :key="x.id"
              :value="x.id"
            >
              {{ x.first_name }} {{ x.last_name }}
            </option>
          </select>
        </label>
        <label>
          Nowy pojazd
          <select
            v-model="vehicleId"
            :disabled="busy"
          >
            <option value="">Bez zmiany</option>
            <option
              v-for="x in vehicles.filter(v => !v.archived_at)"
              :key="x.id"
              :value="x.id"
            >
              {{ x.registration_number }} · {{ x.make }} {{ x.model }}
            </option>
          </select>
        </label>
        <label>
          Nowa lokalizacja
          <select
            v-model="locationId"
            :disabled="busy"
          >
            <option value="">Bez zmiany</option>
            <option
              v-for="x in locations.filter(v => !v.archived_at)"
              :key="x.id"
              :value="x.id"
            >
              {{ x.name }} · {{ x.street_and_number }}, {{ x.city_name }}
            </option>
          </select>
        </label>
      </div>
      <p>
        Zaznacz 2–20 zaplanowanych jazd. Wybierz co najmniej jeden zasób do zmiany.
      </p>
      <label class="bulk-reassign-search">
        Szukaj jazdy
        <input
          v-model="search"
          type="search"
          aria-label="Szukaj jazdy po nazwie, dacie lub zasobie"
          placeholder="Nazwa, data, instruktor, pojazd lub lokalizacja"
          :disabled="busy"
        >
      </label>
      <p
        class="bulk-reassign-search-summary"
        role="status"
      >
        {{ visibleLessons.length }} z {{ lessons.length }} jazd · {{ selected.length }} zaznaczonych
      </p>
      <div class="bulk-reassign-list">
        <article
          v-for="lesson in visibleLessons"
          :key="lesson.source_id"
        >
          <label>
            <input
              type="checkbox"
              :checked="selected.includes(lesson.source_id)"
              :disabled="busy || (selected.length >= 20 && !selected.includes(lesson.source_id))"
              @change="toggle(lesson.source_id, ($event.target as HTMLInputElement).checked)"
            >
            <span>
              <strong>{{ lesson.name || 'Jazda praktyczna' }}</strong>
              <small>
                {{ localDate(lesson.starts_at) }} · {{ localMinute(lesson.starts_at, organizationTimezone) }} · {{ lesson.student_id ? 'Kursant przypisany' : 'Brak kursanta' }}
              </small>
              <small>
                {{ instructorLabel(lesson.instructor_id) }} · {{ vehicleLabel(lesson.vehicle_id) }}
              </small>
              <small>
                {{ locationLabel(lesson.location_id) }}
              </small>
            </span>
          </label>
          <div
            v-if="selected.includes(lesson.source_id)"
            class="preview"
            :aria-live="'polite'"
          >
            <p v-if="previews[lesson.source_id]?.state === 'pending'">
              Sprawdzanie konfliktów…
            </p>
            <div v-else-if="previews[lesson.source_id]?.state === 'available'">
              <p>
                Bez konfliktów — można zmienić zasób.
              </p>
              <p
                v-for="(w, i) in previews[lesson.source_id].warnings"
                :key="i"
              >
                Ostrzeżenie: {{ w.message }}
              </p>
            </div>
            <div v-else-if="previews[lesson.source_id]?.state === 'conflict'">
              <strong>Konflikt — wymagana jawna decyzja pominięcia</strong>
              <p
                v-for="(c, i) in previews[lesson.source_id].conflicts"
                :key="i"
              >
                {{ resourceLabel(c.resource) }}: {{ c.source_kind }} ({{ localMinute(c.starts_at, organizationTimezone) }}–{{ localMinute(c.ends_at, organizationTimezone) }})
              </p>
              <p
                v-for="(b, i) in previews[lesson.source_id].blockers"
                :key="'b' + i"
              >
                {{ b.message }}
              </p>
              <p
                v-for="(w, i) in previews[lesson.source_id].warnings"
                :key="'w' + i"
              >
                Ostrzeżenie: {{ w.message }}
              </p>
              <label>
                <input
                  type="checkbox"
                  :checked="skipped.includes(lesson.source_id)"
                  @change="toggleSkip(lesson.source_id, ($event.target as HTMLInputElement).checked)"
                >
                Jawnie pomiń tę jazdę
              </label>
            </div>
            <p
              v-else-if="previews[lesson.source_id]?.state === 'error'"
              role="alert"
            >
              {{ previews[lesson.source_id].error }} Nie można zatwierdzić bez podglądu.
            </p>
          </div>
        </article>
        <p v-if="lessons.length === 0">
          Brak zaplanowanych jazd w aktualnie załadowanym okresie.
        </p>
        <p v-else-if="visibleLessons.length === 0">
          Brak jazd pasujących do wyszukiwania.
        </p>
      </div>
      <p
        v-if="error"
        role="alert"
      >
        {{ error }}
      </p>
      <p role="status">
        {{ eligible.length }} do zmiany · {{ conflicted.length }} konfliktowych · {{ skipped.length }} jawnie pominiętych
      </p>
      <p v-if="allReviewed && eligible.length < 2">
        Istniejący zapis zbiorczy wymaga co najmniej dwóch bezkonfliktowych jazd. Zmień wybór lub zasoby.
      </p>
      <footer>
        <button
          type="button"
          :disabled="busy"
          @click="emit('close')"
        >
          Anuluj
        </button>
        <button
          type="button"
          :disabled="!canSave"
          @click="save"
        >
          {{ busy ? 'Zapisywanie…' : 'Zmień zasoby dla bezkonfliktowych jazd' }}
        </button>
      </footer>
    </div>
  </section>
</template>
<style scoped>
.bulk-reassign-backdrop{position:fixed;inset:0;z-index:85;display:grid;place-items:center;overflow:auto;padding:16px;background:rgb(17 24 39 / 48%)}
.bulk-reassign-dialog{width:min(1040px,100%);max-height:90vh;overflow:auto;padding:20px;border-radius:14px;background:#fff}
header,footer{display:flex;align-items:center;justify-content:space-between;gap:12px}.bulk-reassign-controls{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.bulk-reassign-controls label{display:grid;gap:6px}.bulk-reassign-controls select{min-height:42px;padding:8px}.bulk-reassign-search{display:grid;gap:6px;max-width:560px;margin-top:12px}.bulk-reassign-search input{min-height:42px;padding:8px;border:1px solid #cbd5e1;border-radius:7px}.bulk-reassign-search input:focus-visible{outline:3px solid #2563eb;outline-offset:2px}.bulk-reassign-search-summary{color:#475569;font-size:13px;margin:6px 0}.bulk-reassign-list{display:grid;gap:10px;max-height:45vh;overflow:auto}.bulk-reassign-list article{padding:10px;border:1px solid #dfe2e6;border-radius:8px}.bulk-reassign-list article>label{display:flex;gap:10px}.bulk-reassign-list span{display:grid}.bulk-reassign-list small{color:#64748b}.preview{padding-left:28px}.preview p{margin:6px 0}.preview [role=alert]{color:#b91c1c}footer{justify-content:flex-end;padding-top:16px}@media(max-width:650px){.bulk-reassign-controls{grid-template-columns:1fr}header{align-items:flex-start}}
</style>
