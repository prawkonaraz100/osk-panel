<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type Student = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Instructor = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Vehicle = { id: string; make: string; model: string; registration_number: string; archived_at: string | null }
type Course = { id: string; completed_at: string | null; interrupted_at: string | null; cancelled_at: string | null }
type Candidate = { id: string; starts_at: string; ends_at: string; available: boolean; conflicts: Array<{resource:string}> }
type Preview = { proposal_token: string; candidates: Candidate[] }
type PairResult = { instructor: Instructor; vehicle: Vehicle; preview: Preview | null; error: string }

const props = defineProps<{ studentId: string; initialCourseId?: string; students: Student[]; instructors: Instructor[]; vehicles: Vehicle[]; organizationTimezone: string }>()
const emit = defineEmits<{ close: []; choose: [value: { studentId:string; courseId:string; instructorId:string; vehicleId:string; startsAt:string; endsAt:string }] }>()
const courses = ref<Course[]>([])
const coursesLoading = ref(true)
const courseId = ref('')
const duration = ref(60)
const from = ref('')
const to = ref('')
const results = ref<PairResult[]>([])
const busy = ref(false)
const error = ref('')
const student = computed(() => props.students.find(item => item.id === props.studentId))
const activeInstructors = computed(() => props.instructors.filter(item => !item.archived_at))
const activeVehicles = computed(() => props.vehicles.filter(item => !item.archived_at))
function today(): string {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: props.organizationTimezone, year:'numeric', month:'2-digit', day:'2-digit' }).formatToParts(new Date())
  return [parts.find(x=>x.type==='year')?.value,parts.find(x=>x.type==='month')?.value,parts.find(x=>x.type==='day')?.value].join('-')
}
function addDays(value:string,count:number):string {
  const [y,m,d]=value.split('-').map(Number); const date=new Date(Date.UTC(y,m-1,d+count))
  return [date.getUTCFullYear(),String(date.getUTCMonth()+1).padStart(2,'0'),String(date.getUTCDate()).padStart(2,'0')].join('-')
}
function display(value:string):string {
  return new Intl.DateTimeFormat('pl-PL',{weekday:'short',day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit',timeZone:props.organizationTimezone}).format(new Date(value))
}
onMounted(async()=>{
  from.value=today(); to.value=addDays(from.value,13)
  try {
    const {data}=await api<Course[]>('/api/v1/students/'+encodeURIComponent(props.studentId)+'/course-enrollments')
    courses.value=data.filter(item=>!item.completed_at&&!item.interrupted_at&&!item.cancelled_at)
    if (props.initialCourseId) {
      const requestedCourse = courses.value.find(item => item.id === props.initialCourseId)
      if (requestedCourse) courseId.value = requestedCourse.id
      else error.value = 'Wybrany kurs nie jest już aktywny. Odśwież kolejkę spraw kursantów przed planowaniem.'
    } else if (courses.value.length === 1) courseId.value = courses.value[0].id
  } catch(cause) {
    error.value=cause instanceof ApiError?cause.message:'Nie udało się pobrać aktywnego kursu.'
  } finally {
    coursesLoading.value = false
  }
})
async function search():Promise<void> {
  if(busy.value)return
  error.value=''; results.value=[]
  if(!courseId.value){error.value='Wybierz aktywny kurs.';return}
  if(activeInstructors.value.length===0||activeVehicles.value.length===0){error.value='Brak aktywnego instruktora lub pojazdu.';return}
  busy.value=true
  try {
    const pairs=activeInstructors.value.flatMap(instructor=>activeVehicles.value.map(vehicle=>({instructor,vehicle}))).slice(0,16)
    results.value=await Promise.all(pairs.map(async({instructor,vehicle})=>{
      try {
        const {data}=await api<Preview>('/api/v1/calendar/driving-schedule-proposals/preview',{method:'POST',body:JSON.stringify({course_enrollment_id:courseId.value,instructor_id:instructor.id,vehicle_id:vehicle.id,from:from.value,to:to.value,duration_minutes:duration.value,step_minutes:30})})
        return {instructor,vehicle,preview:data,error:''}
      } catch(cause) { return {instructor,vehicle,preview:null,error:cause instanceof ApiError?cause.message:'Nie udało się sprawdzić pary zasobów.'} }
    }))
    if(!results.value.some(item=>item.preview?.candidates.some(candidate=>candidate.available))) error.value='Nie znaleziono wolnego terminu dla sprawdzonych par instruktor–pojazd.'
  } finally { busy.value=false }
}
</script>

<template>
  <div
    class="quick-next-backdrop"
    @click.self="emit('close')"
  >
    <section
      class="quick-next"
      role="dialog"
      aria-modal="true"
      aria-labelledby="quick-next-title"
    >
      <header>
        <div>
          <span>Szybkie planowanie</span>
          <h2 id="quick-next-title">
            Umów kolejną jazdę
          </h2>
        </div>
        <button
          type="button"
          aria-label="Zamknij"
          @click="emit('close')"
        >
          ×
        </button>
      </header>
      <p v-if="student">
        Kursant: <strong>{{ student.first_name }} {{ student.last_name }}</strong>
      </p>
      <p
        v-if="coursesLoading"
        role="status"
      >
        Ładowanie aktywnych kursów…
      </p>
      <p
        v-else-if="!error && courses.length === 0"
        role="status"
      >
        Brak aktywnego kursu do zaplanowania. Sprawdź kursanta i odśwież kolejkę spraw.
      </p>
      <p
        v-else-if="!coursesLoading && (activeInstructors.length === 0 || activeVehicles.length === 0)"
        role="status"
      >
        Brak aktywnego instruktora lub pojazdu. Uzupełnij zasoby OSK przed planowaniem.
      </p>
      <label>
        Aktywny kurs
        <select
          v-model="courseId"
          :disabled="coursesLoading || courses.length === 0"
        >
          <option value="">
            Wybierz kurs
          </option>
          <option
            v-for="course in courses"
            :key="course.id"
            :value="course.id"
          >
            {{ course.id }}
          </option>
        </select>
      </label>
      <div class="fields">
        <label>
          Od
          <input
            v-model="from"
            type="date"
          >
        </label>
        <label>
          Do
          <input
            v-model="to"
            type="date"
          >
        </label>
        <label>
          Czas jazdy
          <select v-model.number="duration">
            <option :value="45">45 min</option>
            <option :value="60">60 min</option>
            <option :value="90">90 min</option>
            <option :value="120">120 min</option>
          </select>
        </label>
      </div>
      <p class="hint">
        Podgląd uwzględnia konflikty kursanta, instruktora, pojazdu, lokalizacji i nieobecności oraz zapisane okna instruktora. Sam podgląd niczego nie rezerwuje.
      </p>
      <button
        type="button"
        :disabled="busy || coursesLoading || courses.length === 0"
        @click="search"
      >
        {{ busy ? 'Sprawdzanie…' : 'Pokaż najbliższe wolne terminy' }}
      </button>
      <p
        v-if="error"
        role="alert"
        class="error"
      >
        {{ error }}
      </p>
      <div
        v-for="item in results"
        :key="item.instructor.id + '-' + item.vehicle.id"
        class="pair"
      >
        <strong>{{ item.instructor.first_name }} {{ item.instructor.last_name }} · {{ item.vehicle.make }} {{ item.vehicle.model }} ({{ item.vehicle.registration_number }})</strong>
        <p
          v-if="item.error"
          role="alert"
        >
          {{ item.error }}
        </p>
        <template v-else-if="item.preview">
          <button
            v-for="candidate in item.preview.candidates.filter(value => value.available).slice(0, 3)"
            :key="candidate.id"
            type="button"
            class="candidate"
            @click="emit('choose', { studentId: props.studentId, courseId, instructorId: item.instructor.id, vehicleId: item.vehicle.id, startsAt: candidate.starts_at, endsAt: candidate.ends_at })"
          >
            {{ display(candidate.starts_at) }}–{{ display(candidate.ends_at) }} · Otwórz edytor
          </button>
          <p v-if="!item.preview.candidates.some(value => value.available)">
            Brak wolnych terminów.
          </p>
        </template>
      </div>
      <footer>
        <button
          type="button"
          @click="emit('close')"
        >
          Zamknij
        </button>
      </footer>
    </section>
  </div>
</template>

<style scoped>
.quick-next-backdrop{position:fixed;inset:0;z-index:65;background:#11182766;display:flex;justify-content:flex-end}.quick-next{box-sizing:border-box;width:min(100%,620px);height:100%;overflow:auto;background:#fff;color:#1f2937;padding:22px;display:grid;align-content:start;gap:12px}header,footer,.fields{display:flex;gap:10px;justify-content:space-between;flex-wrap:wrap}h2{margin:4px 0 12px}label{display:grid;gap:5px;font-weight:600}input,select{min-height:38px;padding:7px;border:1px solid #d1d5db;border-radius:6px;background:#fff;color:#111827}.fields label{flex:1;min-width:120px}.pair{border:1px solid #e5e7eb;border-radius:8px;padding:12px;display:grid;gap:8px}.candidate{display:block;width:100%;text-align:left}.hint{color:#4b5563;font-size:13px}.error{color:#991b1b}button{padding:9px 12px;border:1px solid #d1d5db;border-radius:7px;background:#fff;color:#374151;cursor:pointer}button:disabled{opacity:.5}
</style>
