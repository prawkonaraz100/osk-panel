<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import TrainingSessionDrawer from './TrainingSessionDrawer.vue'
import CalendarGeneralEventDrawer from './CalendarGeneralEventDrawer.vue'
import CalendarLessonEditor from './CalendarLessonEditor.vue'
import BulkDrivingLessonReschedulePanel from './BulkDrivingLessonReschedulePanel.vue'
import BulkDrivingLessonReassignPanel from './BulkDrivingLessonReassignPanel.vue'
import BulkDrivingLessonCancelPanel from './BulkDrivingLessonCancelPanel.vue'
import AvailabilityPanel from './AvailabilityPanel.vue'
import CalendarSubscriptionPanel from './CalendarSubscriptionPanel.vue'
import RecurringDrivingLessonSeriesEditor from './RecurringDrivingLessonSeriesEditor.vue'
import RecurringDrivingLessonSeriesManager from './RecurringDrivingLessonSeriesManager.vue'
import CalendarWaitlistPanel from './CalendarWaitlistPanel.vue'
import CalendarDayCopyPanel from './CalendarDayCopyPanel.vue'
import CalendarInstructorWeekCopyPanel from './CalendarInstructorWeekCopyPanel.vue'
import CalendarWeeklyDispatchCopyPanel from './CalendarWeeklyDispatchCopyPanel.vue'
import CalendarInstructorMonthCopyPanel from './CalendarInstructorMonthCopyPanel.vue'
import CalendarVehicleMonthCopyPanel from './CalendarVehicleMonthCopyPanel.vue'
import CalendarVehicleWeekCopyPanel from './CalendarVehicleWeekCopyPanel.vue'
import CalendarVehicleDayCopyPanel from './CalendarVehicleDayCopyPanel.vue'
import LearnerBookingRequestPanel from './LearnerBookingRequestPanel.vue'
import DrivingScheduleProposalPanel from './DrivingScheduleProposalPanel.vue'
import QuickNextLessonPanel from './QuickNextLessonPanel.vue'
import CalendarWorktimePanel from './CalendarWorktimePanel.vue'
import CalendarResourceUtilizationPanel from './CalendarResourceUtilizationPanel.vue'
import FreeDrivingWindowSearchPanel from './FreeDrivingWindowSearchPanel.vue'
import InstructorAvailabilityOverlay from './InstructorAvailabilityOverlay.vue'
import UnassignedLessonsQueue from './UnassignedLessonsQueue.vue'
import { buildCalendarIndexes, calendarInstructorDateKey } from './calendar-index.js'
import { parseCalendarDateKey } from './calendar-date-navigation.js'
import { buildCalendarDayTimeline } from './calendar-day-timeline.js'
import { buildWeeklyDispatchDays } from './calendar-weekly-dispatch.js'
import { formatResourceWorkloadMinutes, summarizeResourceWeek } from './calendar-resource-workload.js'
import { formatResourceDocumentWarning, formatStaffDocumentWarning, formatVehicleDocumentWarning, summarizeStaffDocumentReadiness, summarizeVehicleDocumentReadiness } from './calendar-resource-readiness.js'
import type { ResourceDocumentWarning } from './calendar-resource-readiness.js'

type CalendarView = 'month' | 'week' | 'week-timeline' | 'day' | 'dispatch' | 'weekly-dispatch' | 'instructors' | 'vehicles' | 'student' | 'unassigned' | 'worktime' | 'utilization'
type LessonDropTarget = { date: string; time: string; startsAt?: string; instructorId?: string; vehicleId?: string }
type CalendarEventType = 'general_event' | 'driving_lesson' | 'individual_theory_session' | 'group_theory_session' | 'important_date'

type CalendarItem = {
  id: string
  source_kind: string
  source_id: string
  course_enrollment_id: string | null
  event_type: CalendarEventType
  name: string | null
  starts_at: string
  ends_at: string
  student_id: string | null
  instructor_id: string | null
  vehicle_id: string | null
  location_id: string | null
  custom_meeting_place: string | null
  status: string
  version: number
  all_day?: boolean
  source_date?: string
  important_date_kind?: string
}

type Student = {
  id: string
  first_name: string
  last_name: string
  archived_at: string | null
}

type CourseOption = {
  id: string
  driving_category_code: string
  training_type: 'basic' | 'supplementary'
  started_at: string
  completed_at: string | null
  interrupted_at: string | null
  cancelled_at: string | null
}

type StaffResource = {
  id: string
  first_name: string
  last_name: string
  email: string
  staff_type_codes?: string[]
  card_valid_until: string | null
  medical_exam_valid_until: string | null
  psychological_exam_valid_until: string | null
  archived_at: string | null
}

type VehicleResource = {
  id: string
  registration_number: string
  make: string
  model: string
  archived_at: string | null
  next_inspection_at: string | null
  oc_valid_until: string | null
  ac_valid_until: string | null
}

type LocationResource = {
  id: string
  type_code: string
  name: string
  street_and_number: string
  city_name: string
  archived_at: string | null
}

type FormalLessonCalendarItem = CalendarItem & { event_type: 'driving_lesson'; source_kind: 'training_session' }
type VehicleAvailabilitySlot = { id: string; vehicle_id: string; location_id: string | null; starts_at: string; ends_at: string }
type InstructorAvailabilitySlot = { id: string; instructor_id: string; location_id: string | null; starts_at: string; ends_at: string }
type AvailabilitySlotResponse = { id: string; instructor_id: string | null; vehicle_id: string | null; location_id: string | null; starts_at: string; ends_at: string; status: string }

type Paginated<T> = {
  data: T[]
  meta: { page: number; per_page: number; total: number; last_page: number }
}

type EventForm = {
  event_type: 'general_event' | 'driving_lesson'
  name: string
  start_date: string
  start_time: string
  duration: string
  student_id: string
  course_enrollment_id: string
  instructor_id: string
  vehicle_id: string
  location_id: string
  custom_meeting_place: string
}

const organizationTimezone = ref('UTC')
const mobileInstructorViewport = ref(typeof window !== 'undefined' && window.matchMedia('(max-width: 760px)').matches)
const mobileInstructorViewportQuery = typeof window !== 'undefined' ? window.matchMedia('(max-width: 760px)') : null
const updateMobileInstructorViewport = (event: MediaQueryListEvent) => { mobileInstructorViewport.value = event.matches }
const WEEKDAY_LABELS = ['Pon', 'Wt', 'Śr', 'Czw', 'Pt', 'Sob', 'Niedz']

const loading = ref(true)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const view = ref<CalendarView>('month')
const worktimeVisible = ref(false)
const resourceUtilizationVisible = ref(false)
const mobileInstructorId = ref('')
const mobileVehicleId = ref('')
const mobileDispatchResourceFocus = ref<'instructors' | 'vehicles'>('instructors')
const cursor = ref(new Date())
const dateJump = ref('')
const drawerOpen = ref(false)
const availabilityOpen = ref(false)
const freeWindowSearchOpen = ref(false)
const availabilityInstructorId = ref<string | null>(null)
const availabilitySection = ref<'weekly' | 'absence' | null>(null)
const exportOpen = ref(false)
const subscriptionOpen = ref(false)
const dailyPlanOpen = ref(false)
const bulkRescheduleOpen = ref(false)
const bulkReassignOpen = ref(false)
const bulkCancelOpen = ref(false)
const dayCopyOpen = ref(false)
const instructorWeekCopyOpen = ref(false)
const weeklyDispatchCopyOpen = ref(false)
const instructorMonthCopyOpen = ref(false)
const vehicleMonthCopyOpen = ref(false)
const vehicleDayCopyOpen = ref(false)
const vehicleWeekCopyOpen = ref(false)
const bulkCompletionSelection = ref<string[]>([])
const weeklyDispatchBulkSelection = ref<string[]>([])
const dispatchBulkSelectionScope = ref<string[] | null>(null)
const bulkCompletionAttendance = ref<Record<string, 'present' | 'absent' | ''>>({})
const bulkCompletionConfirmOpen = ref(false)
const bulkCompletionBusy = ref(false)
const dailyPlanDate = ref('')
const lastModalTrigger = ref<HTMLElement | null>(null)
const lastWorkspacePanelTrigger = ref<HTMLElement | null>(null)

function rememberCalendarModalTrigger(event: MouseEvent): void {
  if (event.currentTarget instanceof HTMLElement) {
    lastWorkspacePanelTrigger.value = event.currentTarget
  }
}

type WorkspacePanel = 'bulk-reschedule' | 'bulk-reassign' | 'bulk-cancel' | 'day-copy' | 'instructor-week-copy' | 'instructor-month-copy' | 'vehicle-day-copy' | 'vehicle-week-copy' | 'vehicle-month-copy' | 'weekly-dispatch-copy'

function openDispatchBulkPanel(panel: 'bulk-reschedule' | 'bulk-reassign' | 'bulk-cancel', event: MouseEvent): void {
  rememberCalendarModalTrigger(event)
  dispatchBulkSelectionScope.value = [...bulkCompletionSelection.value]
  if (panel === 'bulk-reschedule') bulkRescheduleOpen.value = true
  else if (panel === 'bulk-reassign') bulkReassignOpen.value = true
  else bulkCancelOpen.value = true
}

function openWeeklyDispatchBulkPanel(panel: 'bulk-reschedule' | 'bulk-reassign' | 'bulk-cancel', event: MouseEvent): void {
  const selectedIds = weeklyDispatchSelectedLessons.value.map(item => item.source_id)
  if (selectedIds.length < 2 || selectedIds.length > 20) return
  rememberCalendarModalTrigger(event)
  dispatchBulkSelectionScope.value = selectedIds
  if (panel === 'bulk-reschedule') bulkRescheduleOpen.value = true
  else if (panel === 'bulk-reassign') bulkReassignOpen.value = true
  else bulkCancelOpen.value = true
}

function closeWorkspacePanel(panel: WorkspacePanel): void {
  switch (panel) {
    case 'bulk-reschedule': bulkRescheduleOpen.value = false; break
    case 'bulk-reassign': bulkReassignOpen.value = false; break
    case 'bulk-cancel': bulkCancelOpen.value = false; break
    case 'day-copy': dayCopyOpen.value = false; break
    case 'instructor-week-copy': instructorWeekCopyOpen.value = false; break
    case 'instructor-month-copy': instructorMonthCopyOpen.value = false; break
    case 'vehicle-day-copy': vehicleDayCopyOpen.value = false; break
    case 'vehicle-week-copy': vehicleWeekCopyOpen.value = false; break
    case 'vehicle-month-copy': vehicleMonthCopyOpen.value = false; break
    case 'weekly-dispatch-copy': weeklyDispatchCopyOpen.value = false; break
  }

  if (panel === 'bulk-reschedule' || panel === 'bulk-reassign' || panel === 'bulk-cancel') dispatchBulkSelectionScope.value = null

  const trigger = lastWorkspacePanelTrigger.value
  lastWorkspacePanelTrigger.value = null
  void nextTick(() => {
    if (trigger?.isConnected && !trigger.hasAttribute('disabled')) trigger.focus()
  })
}

function closeActiveWorkspacePanel(): boolean {
  if (bulkRescheduleOpen.value) closeWorkspacePanel('bulk-reschedule')
  else if (bulkReassignOpen.value) closeWorkspacePanel('bulk-reassign')
  else if (bulkCancelOpen.value) closeWorkspacePanel('bulk-cancel')
  else if (dayCopyOpen.value) closeWorkspacePanel('day-copy')
  else if (instructorWeekCopyOpen.value) closeWorkspacePanel('instructor-week-copy')
  else if (instructorMonthCopyOpen.value) closeWorkspacePanel('instructor-month-copy')
  else if (vehicleDayCopyOpen.value) closeWorkspacePanel('vehicle-day-copy')
  else if (vehicleWeekCopyOpen.value) closeWorkspacePanel('vehicle-week-copy')
  else if (vehicleMonthCopyOpen.value) closeWorkspacePanel('vehicle-month-copy')
  else if (weeklyDispatchCopyOpen.value) closeWorkspacePanel('weekly-dispatch-copy')
  else return false
  return true
}

function handleWorkspacePanelEscape(event: KeyboardEvent): void {
  if (event.key !== 'Escape' || !closeActiveWorkspacePanel()) return
  event.preventDefault()
  event.stopPropagation()
}

onMounted(() => {
  document.addEventListener('keydown', handleWorkspacePanelEscape, true)
  document.addEventListener('keydown', handleCalendarDialogTab, true)
})
const exportBusy = ref(false)
const exportError = ref('')
const exportFrom = ref('')
const exportTo = ref('')
const exportStaff = ref('')
const selectedLesson = ref<CalendarItem | null>(null)
const selectedGeneralEvent = ref<CalendarItem | null>(null)
const editingGeneralEvent = ref<CalendarItem | null>(null)
const quickNextStudentId = ref<string | null>(null)
const quickNextCourseId = ref<string | null>(null)
const editingLesson = ref<CalendarItem | null>(null)
const lessonDropTarget = ref<LessonDropTarget | null>(null)
const draggedLessonSourceId = ref<string | null>(null)
const weeklyDispatchDropTarget = ref<{ date: string; resourceId: string; resourceKind: 'instructor' | 'vehicle' } | null>(null)
const weekTimelineRangeAnchor = ref<{
  dayKey: string
  dayElement: HTMLElement
  elapsedMinutes: number
  time: string
  pointerId: number
  lastElapsedMinutes: number | null
  lastTime: string | null
} | null>(null)
let suppressWeekTimelineSlotClick = false
const eventSearch = ref('')

function onBulkRescheduleSaved(count: number): void {
  closeWorkspacePanel('bulk-reschedule')
  notice.value = `Zbiorczo przeplanowano ${count} jazdy. Grafik został odświeżony.`
  loadEvents()
}

function onBulkReassignSaved(count: number): void {
  closeWorkspacePanel('bulk-reassign')
  notice.value = `Zmieniono zasoby dla ${count} jazd. Grafik został odświeżony.`
  loadEvents()
}

function onBulkCancelSaved(count: number): void {
  closeWorkspacePanel('bulk-cancel')
  notice.value = `Anulowano ${count} jazdy. Zasoby zostały zwolnione, a historia zaktualizowana.`
  loadEvents()
}

function onBulkAssignmentSaved(count: number): void {
  notice.value = `Zbiorczo przydzielono zasoby do ${count} jazd. Grafik został odświeżony.`
  loadEvents()
}

function clearBulkCompletionSelection(): void {
  bulkCompletionSelection.value = []
  weeklyDispatchBulkSelection.value = []
  bulkCompletionAttendance.value = {}
  bulkCompletionConfirmOpen.value = false
}

async function completeBulkLessons(): Promise<void> {
  if (!canConfirmBulkCompletion.value || bulkCompletionBusy.value) return
  bulkCompletionBusy.value = true
  error.value = ''
  notice.value = ''
  try {
    const updates = selectedBulkCompletionLessons.value.map(item => ({
      training_session_id: item.source_id,
      version: item.version,
      attendance_status: bulkCompletionAttendance.value[item.source_id],
    }))
    const { data } = await api<{ count: number; completed: CalendarItem[] }>('/api/v1/calendar/driving-lessons/bulk-complete', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({ updates }),
    })
    clearBulkCompletionSelection()
    notice.value = `Zakończono ${data.count} jazdy. Obecność, naliczenie godzin i zwolnienie zasobów zapisano atomowo.`
    await loadEvents()
  } catch (caught: unknown) {
    handleError(caught)
  } finally {
    bulkCompletionBusy.value = false
  }
}

function openInstructorAvailability(instructorId: string, section: 'weekly' | 'absence'): void {
  availabilityInstructorId.value = instructorId
  availabilitySection.value = section
  availabilityOpen.value = true
}

function activeCalendarDialog(): HTMLElement | null {
  const visible = (dialog: HTMLElement): boolean => dialog.getAttribute('aria-hidden') !== 'true'
    && dialog.getClientRects().length > 0
    && getComputedStyle(dialog).visibility !== 'hidden'

  if (editingLesson.value) {
    const lessonEditor = document.querySelector<HTMLElement>('.calendar-workspace .lesson-editor[role="dialog"][aria-modal="true"]')
    if (lessonEditor && visible(lessonEditor)) return lessonEditor
  }

  return Array.from(document.querySelectorAll<HTMLElement>('.calendar-workspace [role="dialog"][aria-modal="true"]'))
    .find(visible) ?? null
}

watch(
  () => bulkRescheduleOpen.value || bulkReassignOpen.value || bulkCancelOpen.value || dayCopyOpen.value || instructorWeekCopyOpen.value || instructorMonthCopyOpen.value || vehicleDayCopyOpen.value || vehicleWeekCopyOpen.value || vehicleMonthCopyOpen.value || weeklyDispatchCopyOpen.value,
  async (isOpen) => {
    if (!isOpen) return
    await nextTick()
    const panelTestId = bulkRescheduleOpen.value ? 'bulk-driving-lesson-reschedule'
      : bulkReassignOpen.value ? 'bulk-resource-reassign'
        : bulkCancelOpen.value ? 'bulk-driving-lesson-cancel'
          : dayCopyOpen.value ? 'calendar-day-copy'
            : instructorWeekCopyOpen.value ? 'calendar-instructor-week-copy'
              : instructorMonthCopyOpen.value ? 'calendar-instructor-month-copy'
                : vehicleDayCopyOpen.value ? 'calendar-vehicle-day-copy'
                  : vehicleWeekCopyOpen.value ? 'calendar-vehicle-week-copy'
                    : vehicleMonthCopyOpen.value ? 'calendar-vehicle-month-copy'
                      : weeklyDispatchCopyOpen.value ? 'calendar-weekly-dispatch-copy'
                        : null
    if (!panelTestId) return
    const panel = document.querySelector<HTMLElement>(`[data-testid="${panelTestId}"]`)
    const firstField = panel?.querySelector<HTMLElement>('input:not([disabled]), select:not([disabled]), textarea:not([disabled])')
    ;(firstField ?? panel)?.focus()
  },
  { flush: 'sync' },
)

watch(
  () => drawerOpen.value || dailyPlanOpen.value || Boolean(editingLesson.value) || Boolean(selectedGeneralEvent.value),
  async (isOpen, wasOpen) => {
    if (isOpen && !wasOpen && !lastModalTrigger.value && document.activeElement instanceof HTMLElement) {
      lastModalTrigger.value = document.activeElement
    }

    await nextTick()

    if (isOpen) {
      const dialog = activeCalendarDialog()
      const firstField = dialog?.querySelector<HTMLElement>(
        'input:not([disabled]), select:not([disabled]), textarea:not([disabled])',
      )
      const firstAction = dialog?.querySelector<HTMLElement>(
        'button:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])',
      )
      ;(firstField ?? firstAction ?? dialog)?.focus()
      return
    }

    if (wasOpen) {
      const trigger = lastModalTrigger.value
      lastModalTrigger.value = null
      if (trigger?.isConnected) trigger.focus()
    }
  },
  { flush: 'sync' },
)

onBeforeUnmount(() => {
  document.removeEventListener('keydown', handleWorkspacePanelEscape, true)
  document.removeEventListener('keydown', handleCalendarDialogTab, true)
  document.removeEventListener('pointerdown', handleWeekTimelineDocumentPointerDown, true)
  document.removeEventListener('mousedown', handleWeekTimelineDocumentMouseDown, true)
  document.removeEventListener('pointermove', handleWeekTimelineDocumentPointerMove, true)
  document.removeEventListener('pointerup', handleWeekTimelineDocumentPointerUp, true)
  document.removeEventListener('mouseup', handleWeekTimelineDocumentMouseUp, true)
  document.removeEventListener('pointercancel', handleWeekTimelineDocumentPointerCancel, true)
  mobileInstructorViewportQuery?.removeEventListener('change', updateMobileInstructorViewport)
  if (resourcePreflightTimer !== null) clearTimeout(resourcePreflightTimer)
  resourcePreflightTimer = null
  resourcePreflightSequence += 1
  vehicleAvailabilitySequence += 1
  instructorAvailabilitySequence += 1
  lastModalTrigger.value = null
  lastWorkspacePanelTrigger.value = null
})

const statusFilter = ref<'all' | 'planned' | 'completed' | 'cancelled'>('all')
const studentFilter = ref('')
const customMeetingPlaceMode = ref(false)

const events = ref<CalendarItem[]>([])
const vehicleAvailabilitySlots = ref<VehicleAvailabilitySlot[]>([])
const vehicleAvailabilityLoading = ref(false)
const vehicleAvailabilityError = ref('')
let vehicleAvailabilitySequence = 0
const instructorAvailabilitySlots = ref<InstructorAvailabilitySlot[]>([])
const instructorAvailabilityLoading = ref(false)
const instructorAvailabilityError = ref('')
let instructorAvailabilitySequence = 0
const bulkRescheduleEligibleCount = computed(() => events.value.filter((event) => event.event_type === 'driving_lesson' && event.status === 'planned').length)
const unassignedLessonCount = computed(() => events.value.filter((event) => event.source_kind === 'training_session' && event.event_type === 'driving_lesson' && event.status === 'planned' && (!event.instructor_id || !event.vehicle_id)).length)

const students = ref<Student[]>([])
const staff = ref<StaffResource[]>([])
const vehicles = ref<VehicleResource[]>([])
const locations = ref<LocationResource[]>([])

const selectedTypes = ref<CalendarEventType[]>(['general_event', 'driving_lesson', 'individual_theory_session', 'group_theory_session', 'important_date'])
const selectedStaff = ref<string[]>([])
const weeklyDispatchUnassignedFilter = ref<'all' | 'instructor' | 'vehicle'>('all')
const weeklyDispatchBulkAssignmentOpen = ref(false)
const dispatchBulkAssignmentOpen = ref(false)
const dispatchUnassignedFilter = ref<'all' | 'instructor' | 'vehicle'>('all')
const weeklyDispatchInstructorSort = ref<'default' | 'least-loaded' | 'most-loaded'>('default')
const weeklyDispatchVehicleSort = ref<'default' | 'least-loaded' | 'most-loaded'>('default')
const dispatchInstructorSort = ref<'default' | 'least-loaded' | 'most-loaded'>('default')
const dispatchVehicleSort = ref<'default' | 'least-loaded' | 'most-loaded'>('default')
const selectedVehicles = ref<string[]>([])
const selectedLocations = ref<string[]>([])
const referencesLoaded = ref(false)
const referencesLoading = ref(false)
const referencesError = ref('')
let eventLoadSequence = 0
const eventsLoaded = ref(false)

const form = ref<EventForm>(emptyForm())
const studentCourses = ref<CourseOption[]>([])
const courseLoading = ref(false)
const courseLoadError = ref('')
let courseLoadSequence = 0

watch(
  () => [form.value.event_type, form.value.student_id] as const,
  async ([eventType, studentId]) => {
    const sequence = ++courseLoadSequence
    studentCourses.value = []
    form.value.course_enrollment_id = ''
    courseLoadError.value = ''

    if (eventType !== 'driving_lesson' || !studentId) {
      courseLoading.value = false
      return
    }

    courseLoading.value = true
    try {
      const result = await api<CourseOption[]>(`/api/v1/students/${encodeURIComponent(studentId)}/course-enrollments`)
      if (sequence !== courseLoadSequence) return

      studentCourses.value = result.data.filter(course =>
        !course.cancelled_at && !course.completed_at && !course.interrupted_at,
      )
      if (studentCourses.value.length === 1) {
        form.value.course_enrollment_id = studentCourses.value[0].id
      }
    } catch {
      if (sequence === courseLoadSequence) {
        courseLoadError.value = 'Nie udało się pobrać aktywnych kursów. Zmień kursanta lub ponów wybór.'
      }
    } finally {
      if (sequence === courseLoadSequence) courseLoading.value = false
    }
  },
)

type ResourceConflict = {
  resource: string
  source_kind: string
  starts_at: string
  ends_at: string
}
type ResourceAvailabilityPreview = {
  state: 'incomplete' | 'loading' | 'available' | 'conflict' | 'unavailable'
  conflicts: ResourceConflict[]
  blocked: boolean
  blockers: Array<{ resource: string; document_type: string; valid_until: string; message: string }>
  warnings: Array<{ resource: string; document_type: string; valid_until: string; message: string }>
  error?: string
}
const resourceAvailabilityPreview = ref<ResourceAvailabilityPreview>({
  state: 'incomplete',
  conflicts: [],
  blocked: false,
  blockers: [],
  warnings: [],
})
let resourcePreflightSequence = 0
let resourcePreflightTimer: ReturnType<typeof setTimeout> | null = null

function resourceLabel(resource: string): string {
  return ({
    student: 'Kursant',
    instructor: 'Instruktor',
    vehicle: 'Pojazd',
    location: 'Lokalizacja',
    instructor_absence: 'Nieobecność instruktora',
  } as Record<string, string>)[resource] ?? 'Zasób'
}

function conflictSourceLabel(source: string): string {
  return ({
    training_session: 'zaplanowana jazda lub zajęcia',
    calendar_event: 'wydarzenie kalendarza',
    group_training_session: 'zajęcia teorii',
    availability_slot_booking: 'rezerwacja terminu',
    instructor_absence: 'nieobecność instruktora',
  } as Record<string, string>)[source] ?? 'zajętość'
}

async function requestResourcePreflight(sequence: number): Promise<void> {
  const start = buildDateTime(form.value.start_date, form.value.start_time)
  const duration = parseDuration(form.value.duration)
  if (!start || duration < 15 || duration > 240 || !form.value.course_enrollment_id || !form.value.instructor_id) return

  const endsAt = new Date(start.getTime() + duration * 60_000)
  try {
    const { data } = await api<{
      available: boolean
      conflicts: ResourceConflict[]
      checked_at: string
      duration_minutes: number
      blocked: boolean
      document_checks: {
        blocked: boolean
        blockers: Array<{ resource: string; document_type: string; valid_until: string; message: string }>
        warnings: Array<{ resource: string; document_type: string; valid_until: string; message: string }>
      }
    }>('/api/v1/calendar/driving-lessons/preflight', {
      method: 'POST',
      body: JSON.stringify({
        course_enrollment_id: form.value.course_enrollment_id,
        starts_at: start.toISOString(),
        ends_at: endsAt.toISOString(),
        instructor_id: form.value.instructor_id,
        vehicle_id: form.value.vehicle_id || null,
        location_id: customMeetingPlaceMode.value ? null : (form.value.location_id || null),
      }),
    })
    if (sequence !== resourcePreflightSequence) return
    resourceAvailabilityPreview.value = {
      state: data.conflicts.length > 0 ? 'conflict' : 'available',
      conflicts: data.conflicts,
      blocked: data.blocked || data.document_checks.blocked,
      blockers: data.document_checks.blockers,
      warnings: data.document_checks.warnings,
    }
  } catch (caught: unknown) {
    if (sequence !== resourcePreflightSequence) return
    resourceAvailabilityPreview.value = {
      state: 'unavailable',
      conflicts: [],
      blocked: false,
      blockers: [],
      warnings: [],
      error: caught instanceof ApiError ? caught.message : 'Nie udało się sprawdzić dostępności na serwerze.',
    }
  }
}

watch(
  () => [
    drawerOpen.value,
    form.value.event_type,
    form.value.course_enrollment_id,
    form.value.start_date,
    form.value.start_time,
    form.value.duration,
    form.value.instructor_id,
    form.value.vehicle_id,
    form.value.location_id,
    customMeetingPlaceMode.value,
  ] as const,
  () => {
    const sequence = ++resourcePreflightSequence
    if (resourcePreflightTimer !== null) clearTimeout(resourcePreflightTimer)
    resourcePreflightTimer = null

    if (!drawerOpen.value || form.value.event_type !== 'driving_lesson') {
      resourceAvailabilityPreview.value = { state: 'incomplete', conflicts: [], blocked: false, blockers: [], warnings: [] }
      return
    }

    const start = buildDateTime(form.value.start_date, form.value.start_time)
    const duration = parseDuration(form.value.duration)
    if (!start || duration < 15 || duration > 240
      || !form.value.course_enrollment_id || !form.value.instructor_id) {
      resourceAvailabilityPreview.value = { state: 'incomplete', conflicts: [], blocked: false, blockers: [], warnings: [] }
      return
    }

    resourceAvailabilityPreview.value = { state: 'loading', conflicts: [], blocked: false, blockers: [], warnings: [] }
    resourcePreflightTimer = setTimeout(() => {
      void requestResourcePreflight(sequence)
    }, 250)
  },
  { flush: 'post' },
)


const query = new URLSearchParams(window.location.search)
const initialStaffId = query.get('w')
const initialVehicleId = query.get('v')
const initialLocationId = query.get('b')
const initialStudentId = query.get('student')

const activeStaff = computed(() => staff.value.filter((item) => !item.archived_at))
const activeInstructors = computed(() => activeStaff.value.filter((item) => item.staff_type_codes?.includes('Instructor')))
const activeVehicles = computed(() => vehicles.value.filter((item) => !item.archived_at))
const activeLocations = computed(() => locations.value.filter((item) => !item.archived_at))
const activeStudents = computed(() => students.value.filter((item) => !item.archived_at))

function staffDocumentWarnings(item: StaffResource): ResourceDocumentWarning[] {
  return summarizeStaffDocumentReadiness(item, organizationLocalDate.value)
}

function vehicleDocumentWarnings(item: VehicleResource): ResourceDocumentWarning[] {
  return summarizeVehicleDocumentReadiness(item, organizationLocalDate.value)
}

function resourceWarningTitle(warnings: ResourceDocumentWarning[]): string {
  return warnings.map(formatResourceDocumentWarning).join(' · ')
}

function resourceWarningClass(warnings: ResourceDocumentWarning[]): string {
  if (warnings.some((warning) => warning.status === 'expired')) return 'expired'
  if (warnings.some((warning) => warning.status === 'unknown')) return 'unknown'
  return 'expiring'
}

const staffMap = computed(() => new Map(staff.value.map((item) => [item.id, `${item.first_name} ${item.last_name}`])))
const vehicleMap = computed(() => new Map(vehicles.value.map((item) => [item.id, `${item.make} ${item.model} · ${formatRegistrationNumber(item.registration_number)}`])))
const locationMap = computed(() => new Map(locations.value.map((item) => [item.id, item.name])))
const studentMap = computed(() => new Map(students.value.map((item) => [item.id, `${item.first_name} ${item.last_name}`])))

const period = computed(() => periodRange(cursor.value, view.value))
function instructorAvailabilityForInstructor(instructorId: string): InstructorAvailabilitySlot[] {
  const totalLocations = activeLocations.value.length
  return instructorAvailabilitySlots.value.filter(slot => slot.instructor_id === instructorId
    && (!referencesLoaded.value || totalLocations === 0 || selectedLocations.value.length === totalLocations
      || (selectedLocations.value.length === 0 ? slot.location_id === null
        : slot.location_id !== null && selectedLocations.value.includes(slot.location_id))))
}
function instructorAvailabilityForDay(instructorId: string, dayKey: string): InstructorAvailabilitySlot[] {
  return instructorAvailabilityForInstructor(instructorId)
    .filter(slot => dateKeyInTimeZone(new Date(slot.starts_at), organizationTimezone.value) === dayKey)
}
function instructorAvailabilityTimeRange(slot: InstructorAvailabilitySlot): string {
  const formatter = new Intl.DateTimeFormat('pl-PL', {
    hour: '2-digit', minute: '2-digit', timeZone: organizationTimezone.value,
  })
  return `${formatter.format(new Date(slot.starts_at))}–${formatter.format(new Date(slot.ends_at))}`
}
function vehicleAvailabilityForVehicle(vehicleId: string): VehicleAvailabilitySlot[] {
  const totalLocations = activeLocations.value.length
  return vehicleAvailabilitySlots.value.filter(slot => slot.vehicle_id === vehicleId
    && (!referencesLoaded.value || totalLocations === 0 || selectedLocations.value.length === totalLocations
      || (selectedLocations.value.length === 0 ? slot.location_id === null
        : slot.location_id !== null && selectedLocations.value.includes(slot.location_id))))
}
function vehicleAvailabilityForDay(vehicleId: string, dayKey: string): VehicleAvailabilitySlot[] {
  return vehicleAvailabilityForVehicle(vehicleId)
    .filter(slot => dateKeyInTimeZone(new Date(slot.starts_at), organizationTimezone.value) === dayKey)
}
function vehicleAvailabilityTimeRange(slot: VehicleAvailabilitySlot): string {
  const formatter = new Intl.DateTimeFormat('pl-PL', {
    hour: '2-digit', minute: '2-digit', timeZone: organizationTimezone.value,
  })
  return `${formatter.format(new Date(slot.starts_at))}–${formatter.format(new Date(slot.ends_at))}`
}
const periodLabel = computed(() => {
  const cursorLabelDate = new Date(`${dateKey(cursor.value)}T12:00:00Z`)
  if (view.value === 'month') {
    return new Intl.DateTimeFormat('pl-PL', { month: 'long', year: 'numeric', timeZone: 'UTC' })
      .format(cursorLabelDate)
  }

  if (view.value === 'day') {
    return new Intl.DateTimeFormat('pl-PL', {
      weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC',
    }).format(cursorLabelDate)
  }

  const endDate = addCalendarDays(dateKeyInTimeZone(period.value.end, organizationTimezone.value), -1)
  return `${formatShortDate(period.value.start)} – ${formatCalendarDateKey(endDate)}`
})

const filteredEvents = computed(() => {
  const searchTerm = eventSearch.value.trim().toLocaleLowerCase('pl-PL')

  return events.value.filter((item) =>
    selectedTypes.value.includes(item.event_type)
      && matchesSelection(item.instructor_id, selectedStaff.value, activeStaff.value.length)
      && matchesSelection(item.vehicle_id, selectedVehicles.value, activeVehicles.value.length)
      && matchesLocation(item)
      && (statusFilter.value === 'all' || item.status === statusFilter.value)
      && (!studentFilter.value || item.student_id === studentFilter.value)
      && (searchTerm === '' || [item.name, item.custom_meeting_place, item.student_id ? studentMap.value.get(item.student_id) : '', item.instructor_id ? staffMap.value.get(item.instructor_id) : '', item.vehicle_id ? vehicleMap.value.get(item.vehicle_id) : '', item.location_id ? locationMap.value.get(item.location_id) : ''].some((value) => value?.toLocaleLowerCase('pl-PL').includes(searchTerm))),
  )
})

const allEventIndexes = computed(() => buildCalendarIndexes(events.value, eventDateKey))
const filteredEventIndexes = computed(() => buildCalendarIndexes(filteredEvents.value, eventDateKey))
const eventsByDate = computed(() => filteredEventIndexes.value.byDate)


const monthDays = computed(() => {
  const start = monthGridStart(cursor.value)
  return Array.from({ length: 42 }, (_, index) => {
    const date = addDays(start, index)
    return {
      key: dateKey(date),
      date,
      currentMonth: date.getUTCMonth() === cursor.value.getUTCMonth(),
      today: dateKey(date) === dateKeyInTimeZone(new Date(), organizationTimezone.value),
      items: eventsByDate.value.get(dateKey(date)) ?? [],
    }
  })
})

const mobileMonthDays = computed(() => monthDays.value.filter((day) => day.items.length > 0))

const weekDays = computed(() => {
  const start = startOfWeek(cursor.value)
  return Array.from({ length: 7 }, (_, index) => {
    const date = addDays(start, index)
    return {
      key: dateKey(date),
      date,
      today: dateKey(date) === dateKeyInTimeZone(new Date(), organizationTimezone.value),
      items: eventsByDate.value.get(dateKey(date)) ?? [],
    }
  })
})

const dayEvents = computed(() => eventsByDate.value.get(dateKey(cursor.value)) ?? [])

const weeklyDispatchDays = computed(() => buildWeeklyDispatchDays(
  filteredEvents.value,
  dateKey(startOfWeek(cursor.value)),
  organizationTimezone.value,
))

const weeklyDispatchLessons = computed(() => weeklyDispatchDays.value.flatMap(day => day.items))
const weeklyDispatchPlannedLessons = computed(() => weeklyDispatchLessons.value.filter(item => isFormalLesson(item) && item.status === 'planned'))
const weeklyDispatchAssignmentEvents = computed(() => weeklyDispatchLessons.value.filter(item => item.event_type === 'driving_lesson'))
const weeklyDispatchSelectedLessons = computed(() => weeklyDispatchPlannedLessons.value.filter(item => weeklyDispatchBulkSelection.value.includes(item.source_id)))
watch(() => weeklyDispatchLessons.value.map(item => item.source_id).sort().join('|'), () => {
  weeklyDispatchBulkSelection.value = []
})
const weeklyDispatchUnassigned = computed(() => weeklyDispatchDays.value
  .flatMap(day => day.items.filter(item => item.status === 'planned' && (!item.instructor_id || !item.vehicle_id))
    .map(item => ({ ...item, dispatchDate: day.key, dispatchDayLabel: day.label }))))
const weeklyDispatchUnassignedFiltered = computed(() => weeklyDispatchUnassigned.value.filter(item => {
  if (weeklyDispatchUnassignedFilter.value === 'instructor') return !item.instructor_id
  if (weeklyDispatchUnassignedFilter.value === 'vehicle') return !item.vehicle_id
  return true
}))
const weeklyDispatchUnassignedGroups = computed(() => {
  const groups = new Map<string, { key: string, label: string, items: typeof weeklyDispatchUnassignedFiltered.value }>()
  for (const item of weeklyDispatchUnassignedFiltered.value) {
    const group = groups.get(item.dispatchDate) ?? {
      key: item.dispatchDate,
      label: item.dispatchDayLabel,
      items: [],
    }
    group.items.push(item)
    groups.set(item.dispatchDate, group)
  }
  return [...groups.values()]
})
const weeklyDispatchInstructorRows = computed(() => {
  const rows = activeStaff.value
    .filter(person => matchesSelection(person.id, selectedStaff.value, activeStaff.value.length))
    .map(person => {
      const items = weeklyDispatchLessons.value.filter(item => item.instructor_id === person.id)
      const sortWorkload = summarizeResourceWeek(items.filter(item => ['planned', 'scheduled', 'booked', 'booked_unformalized'].includes(item.status)))
      return { ...person, items, workload: summarizeResourceWeek(items), sortWorkload }
    })
  if (weeklyDispatchInstructorSort.value === 'default') return rows
  const direction = weeklyDispatchInstructorSort.value === 'least-loaded' ? 1 : -1
  return [...rows].sort((left, right) => {
    const loadDifference = (left.sortWorkload.minutes - right.sortWorkload.minutes)
      || (left.sortWorkload.total - right.sortWorkload.total)
    return (loadDifference * direction)
      || `${left.first_name} ${left.last_name}`.localeCompare(`${right.first_name} ${right.last_name}`, 'pl')
  })
})
const weeklyDispatchVehicleRows = computed(() => {
  const rows = activeVehicles.value
    .filter(vehicle => matchesSelection(vehicle.id, selectedVehicles.value, activeVehicles.value.length))
    .map(vehicle => {
      const items = weeklyDispatchLessons.value.filter(item => item.vehicle_id === vehicle.id)
      const sortWorkload = summarizeResourceWeek(items.filter(item => ['planned', 'scheduled', 'booked', 'booked_unformalized'].includes(item.status)))
      return { ...vehicle, items, workload: summarizeResourceWeek(items), sortWorkload }
    })
  if (weeklyDispatchVehicleSort.value === 'default') return rows
  const direction = weeklyDispatchVehicleSort.value === 'least-loaded' ? 1 : -1
  return [...rows].sort((left, right) => {
    const loadDifference = (left.sortWorkload.minutes - right.sortWorkload.minutes)
      || (left.sortWorkload.total - right.sortWorkload.total)
    const leftName = `${left.make} ${left.model} ${left.registration_number}`
    const rightName = `${right.make} ${right.model} ${right.registration_number}`
    return (loadDifference * direction) || leftName.localeCompare(rightName, 'pl')
  })
})
const weeklyDispatchSummary = computed(() => ({
  total: weeklyDispatchLessons.value.length,
  assigned: weeklyDispatchDays.value.reduce((sum, day) => sum + day.assigned, 0),
  missingInstructor: weeklyDispatchDays.value.reduce((sum, day) => sum + day.missingInstructor, 0),
  missingVehicle: weeklyDispatchDays.value.reduce((sum, day) => sum + day.missingVehicle, 0),
}))

function weeklyDispatchResourceDaySummary(items: CalendarItem[], dayKey: string, resource: 'instructor' | 'vehicle'): string {
  const lessons = items.filter(item => isFormalLesson(item)
    && dateKeyInTimeZone(new Date(item.starts_at), organizationTimezone.value) === dayKey)
  const missingCounterpart = lessons.filter(item => resource === 'instructor' ? !item.vehicle_id : !item.instructor_id).length
  const counterpartLabel = resource === 'instructor' ? 'bez pojazdu' : 'bez instruktora'
  return `${lessons.length} ${lessons.length === 1 ? 'jazda' : 'jazd'} · ${missingCounterpart} ${counterpartLabel}`
}


const dispatchLessons = computed(() => dayEvents.value
  .filter((item) => isFormalLesson(item))
  .sort((left, right) => left.starts_at.localeCompare(right.starts_at)))
const dispatchPlannedLessons = computed(() => dispatchLessons.value
  .filter((item) => item.status === 'planned'))

const selectedBulkCompletionLessons = computed(() => {
  const selectedIds = view.value === 'weekly-dispatch'
    ? weeklyDispatchBulkSelection.value
    : bulkCompletionSelection.value
  const candidates = view.value === 'weekly-dispatch'
    ? weeklyDispatchSelectedLessons.value
    : dispatchPlannedLessons.value
  return candidates.filter(item => selectedIds.includes(item.source_id))
})
const canConfirmBulkCompletion = computed(() => selectedBulkCompletionLessons.value.length >= 2
  && selectedBulkCompletionLessons.value.length <= 20
  && selectedBulkCompletionLessons.value.every(item => bulkCompletionAttendance.value[item.source_id] === 'present'
    || bulkCompletionAttendance.value[item.source_id] === 'absent'))

const dispatchUnassigned = computed(() => dispatchPlannedLessons.value
  .filter((item) => !item.instructor_id || !item.vehicle_id))
watch(() => [dateKey(cursor.value), view.value], () => {
  dispatchBulkAssignmentOpen.value = false
})
const dispatchUnassignedFiltered = computed(() => dispatchUnassigned.value.filter(item => {
  if (dispatchUnassignedFilter.value === 'instructor') return !item.instructor_id
  if (dispatchUnassignedFilter.value === 'vehicle') return !item.vehicle_id
  return true
}))
const dispatchSummary = computed(() => ({
  total: dispatchLessons.value.length,
  missingInstructor: dispatchPlannedLessons.value.filter((item) => !item.instructor_id).length,
  missingVehicle: dispatchPlannedLessons.value.filter((item) => !item.vehicle_id).length,
  fullyAssigned: dispatchPlannedLessons.value.filter((item) => item.instructor_id && item.vehicle_id).length,
}))
const dispatchInstructorRows = computed(() => {
  const rows = activeStaff.value
    .filter(person => matchesSelection(person.id, selectedStaff.value, activeStaff.value.length))
    .map(person => {
      const items = dispatchLessons.value.filter(item => item.instructor_id === person.id)
      const sortWorkload = summarizeResourceWeek(items.filter(item => ['planned', 'scheduled', 'booked', 'booked_unformalized'].includes(item.status)))
      return { ...person, items, sortWorkload }
    })
  if (dispatchInstructorSort.value === 'default') return rows
  const direction = dispatchInstructorSort.value === 'least-loaded' ? 1 : -1
  return [...rows].sort((left, right) => {
    const loadDifference = (left.sortWorkload.minutes - right.sortWorkload.minutes)
      || (left.sortWorkload.total - right.sortWorkload.total)
    return (loadDifference * direction)
      || `${left.first_name} ${left.last_name}`.localeCompare(`${right.first_name} ${right.last_name}`, 'pl')
  })
})
const dispatchVehicleRows = computed(() => {
  const rows = activeVehicles.value
    .filter(vehicle => matchesSelection(vehicle.id, selectedVehicles.value, activeVehicles.value.length))
    .map(vehicle => {
      const items = dispatchLessons.value.filter(item => item.vehicle_id === vehicle.id)
      const sortWorkload = summarizeResourceWeek(items.filter(item => ['planned', 'scheduled', 'booked', 'booked_unformalized'].includes(item.status)))
      return { ...vehicle, items, sortWorkload }
    })
  if (dispatchVehicleSort.value === 'default') return rows
  const direction = dispatchVehicleSort.value === 'least-loaded' ? 1 : -1
  return [...rows].sort((left, right) => {
    const loadDifference = (left.sortWorkload.minutes - right.sortWorkload.minutes)
      || (left.sortWorkload.total - right.sortWorkload.total)
    const leftName = `${left.make} ${left.model} ${left.registration_number}`
    const rightName = `${right.make} ${right.model} ${right.registration_number}`
    return (loadDifference * direction) || leftName.localeCompare(rightName, 'pl')
  })
})

const dayTimelineRange = computed(() => ({
  start: calendarDayBoundary(dateKey(cursor.value), organizationTimezone.value),
  end: calendarDayBoundary(addCalendarDays(dateKey(cursor.value), 1), organizationTimezone.value),
}))
const dayTimeline = computed(() => buildCalendarDayTimeline(
  dayEvents.value,
  dayTimelineRange.value.start,
  dayTimelineRange.value.end,
  organizationTimezone.value,
))
const dayTimelineCanvasHeight = computed(() => Math.max(720, dayTimeline.value.durationMinutes))

const weekTimelineDays = computed(() => weekDays.value.map((day) => {
  const start = calendarDayBoundary(day.key, organizationTimezone.value)
  const end = calendarDayBoundary(addCalendarDays(day.key, 1), organizationTimezone.value)
  const timeline = buildCalendarDayTimeline(day.items, start, end, organizationTimezone.value)
  return { ...day, timeline, canvasHeight: Math.max(720, timeline.durationMinutes) }
}))

const dailyPlanEvents = computed(() =>
  events.value
    .filter((item) => eventDateKey(item) === dailyPlanDate.value)
    .sort((left, right) => left.starts_at.localeCompare(right.starts_at) || eventLabel(left).localeCompare(eventLabel(right), 'pl-PL')),
)

const dailyPlanDateLabel = computed(() => {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(dailyPlanDate.value)) return ''
  return new Intl.DateTimeFormat('pl-PL', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' })
    .format(new Date(`${dailyPlanDate.value}T12:00:00Z`))
})

const instructorWeekColumns = computed(() =>
  activeStaff.value
    .filter((person) => matchesSelection(person.id, selectedStaff.value, activeStaff.value.length))
    .map((person) => {
      const days = weekDays.value.map((day) => ({
        ...day,
        items: filteredEventIndexes.value.byInstructorDate.get(calendarInstructorDateKey(person.id, day.key)) ?? [],
      }))
      const workloadItems = weekDays.value.flatMap((day) => allEventIndexes.value.byDate.get(day.key) ?? []).filter((item) => item.instructor_id === person.id)
      return {
        ...person,
        days,
        workload: summarizeResourceWeek(workloadItems),
        documentWarnings: staffDocumentWarnings(person),
      }
    }),
)

const unassignedWeekDays = computed(() =>
  weekDays.value.map((day) => ({
    ...day,
    items: filteredEventIndexes.value.byInstructorDate.get(calendarInstructorDateKey('', day.key)) ?? [],
  })),
)

const organizationLocalDate = computed(() => {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: organizationTimezone.value, year: 'numeric', month: '2-digit', day: '2-digit',
  }).formatToParts(new Date())
  return [parts.find(part => part.type === 'year')?.value, parts.find(part => part.type === 'month')?.value, parts.find(part => part.type === 'day')?.value].join('-')
})

const vehicleWeekColumns = computed(() =>
  activeVehicles.value
    .filter((vehicle) => matchesSelection(vehicle.id, selectedVehicles.value, activeVehicles.value.length))
    .map((vehicle) => {
      const days = weekDays.value.map((day) => ({ ...day, items: day.items.filter((item) => item.vehicle_id === vehicle.id) }))
      const workloadItems = weekDays.value.flatMap((day) => allEventIndexes.value.byDate.get(day.key) ?? []).filter((item) => item.vehicle_id === vehicle.id)
      return { ...vehicle, days, workload: summarizeResourceWeek(workloadItems), documentWarnings: summarizeVehicleDocumentReadiness(vehicle, organizationLocalDate.value) }
    }),
)
const unassignedVehicleWeekDays = computed(() => weekDays.value.map((day) => ({ ...day, items: day.items.filter((item) => !item.vehicle_id) })))

const studentWeekDays = computed(() =>
  weekDays.value.map((day) => ({
    ...day,
    items: day.items.filter((item) => item.student_id === studentFilter.value)
      .sort((left, right) => left.starts_at.localeCompare(right.starts_at)),
  })),
)

const studentWeekSummary = computed(() => {
  const items = studentWeekDays.value.flatMap((day) => day.items)
  const lessons = items.filter((item) => isFormalLesson(item) && item.status !== 'cancelled')
  const completed = lessons.filter((item) => item.status === 'completed').length
  const planned = lessons.filter((item) => ['planned', 'scheduled', 'booked', 'booked_unformalized'].includes(item.status))
  const minutes = lessons.reduce((total, item) => total + Math.max(0, (new Date(item.ends_at).getTime() - new Date(item.starts_at).getTime()) / 60_000), 0)

  return { total: lessons.length, completed, planned: planned.length, minutes }
})

const selectedStudentLabel = computed(() => {
  const student = activeStudents.value.find((item) => item.id === studentFilter.value)
  return student ? `${student.first_name} ${student.last_name}` : ''
})

const mobileInstructorOptions = computed(() => instructorWeekColumns.value)
const mobileInstructorDayItems = computed(() => dayEvents.value
  .filter((item) => item.instructor_id === mobileInstructorId.value)
  .sort((left, right) => left.starts_at.localeCompare(right.starts_at)))
const mobileInstructorAvailabilityDays = computed(() => {
  const key = dateKey(cursor.value)
  return [{ key, date: dateFromCalendarKey(key) }]
})
const mobileInstructorAvailabilitySlots = computed(() => instructorAvailabilityForDay(mobileInstructorId.value, dateKey(cursor.value)))
const mobileInstructorAvailabilityLoading = computed(() => instructorAvailabilityLoading.value && mobileInstructorViewport.value)
const mobileInstructorDayWorkload = computed(() => summarizeResourceWeek(mobileInstructorDayItems.value))
const mobileVehicleOptions = computed(() => vehicleWeekColumns.value)
const mobileVehicleDayItems = computed(() => dayEvents.value
  .filter((item) => item.vehicle_id === mobileVehicleId.value)
  .sort((left, right) => left.starts_at.localeCompare(right.starts_at)))
const mobileVehicleAvailabilitySlots = computed(() => vehicleAvailabilityForDay(mobileVehicleId.value, dateKey(cursor.value)))
const mobileVehicleDayWorkload = computed(() => summarizeResourceWeek(mobileVehicleDayItems.value))
const mobileInstructorDayLabel = computed(() => new Intl.DateTimeFormat('pl-PL', {
  weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC',
}).format(new Date(`${dateKey(cursor.value)}T12:00:00Z`)))

watch(selectedStaff, (ids) => {
  if (!ids.includes(mobileInstructorId.value)) mobileInstructorId.value = ids[0] ?? ''
}, { deep: true })
watch(selectedVehicles, (ids) => {
  if (!ids.includes(mobileVehicleId.value)) mobileVehicleId.value = ids[0] ?? ''
}, { deep: true })

function navigateInstructorMobileDay(direction: -1 | 1): void {
  cursor.value = addDays(cursor.value, direction)
  void loadEvents()
}

function navigateVehicleMobileDay(direction: -1 | 1): void {
  cursor.value = addDays(cursor.value, direction)
  void loadEvents()
}

function vehicleStartTime(date: Date, vehicleId: string): string | null {
  const dayKey = dateKey(date)
  const occupied = (allEventIndexes.value.byDate.get(dayKey) ?? []).filter((item) => item.vehicle_id === vehicleId && ['scheduled', 'planned', 'booked', 'booked_unformalized'].includes(item.status)).map((item) => ({ start: new Date(item.starts_at).getTime(), end: new Date(item.ends_at).getTime() }))
  for (let minute = 8 * 60; minute <= 19 * 60; minute += 30) {
    const start = buildDateTime(dayKey, String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0'))
    if (!start) continue
    const end = new Date(start.getTime() + 60 * 60_000)
    if (!occupied.some((slot) => start.getTime() < slot.end && end.getTime() > slot.start)) return String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0')
  }
  return null
}
function openVehicleLesson(date: Date, vehicleId: string): void {
  const startTime = vehicleStartTime(date, vehicleId)
  if (!startTime) return
  form.value = { ...emptyForm(), event_type: 'driving_lesson', start_date: dateKey(date), start_time: startTime, vehicle_id: vehicleId }
  customMeetingPlaceMode.value = false
  error.value = ''
  drawerOpen.value = true
}

function instructorStartTime(date: Date, instructorId: string): string | null {
  const dayKey = dateKey(date)
  const occupied = (allEventIndexes.value.byInstructorDate.get(calendarInstructorDateKey(instructorId, dayKey)) ?? [])
    .filter((item) => ['scheduled', 'planned', 'booked'].includes(item.status))
    .map((item) => ({ start: new Date(item.starts_at).getTime(), end: new Date(item.ends_at).getTime() }))

  for (let minute = 8 * 60; minute <= 19 * 60; minute += 30) {
    const start = buildDateTime(dateKey(date), `${String(Math.floor(minute / 60)).padStart(2, '0')}:${String(minute % 60).padStart(2, '0')}`)
    if (!start) continue
    const end = new Date(start.getTime() + 60 * 60_000)
    if (!occupied.some((slot) => start.getTime() < slot.end && end.getTime() > slot.start)) {
      return `${String(Math.floor(minute / 60)).padStart(2, '0')}:${String(minute % 60).padStart(2, '0')}`
    }
  }

  return null
}

function openInstructorLesson(date: Date, instructorId: string): void {
  const startTime = instructorStartTime(date, instructorId)
  if (!startTime) return

  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKey(date),
    start_time: startTime,
    instructor_id: instructorId,
  }
  customMeetingPlaceMode.value = false
  error.value = ''
  drawerOpen.value = true
}

function weeklyDispatchPairIsFreeAt(date: Date, instructorId: string, vehicleId: string, startTime: string): boolean {
  const dayKey = dateKey(date)
  const start = buildDateTime(dayKey, startTime)
  if (!start) return false
  const end = new Date(start.getTime() + 60 * 60_000)
  const occupiedStatuses = ['scheduled', 'planned', 'booked', 'booked_unformalized']
  const overlaps = (items: CalendarItem[]): boolean => items.some(item => occupiedStatuses.includes(item.status)
    && start.getTime() < new Date(item.ends_at).getTime()
    && end.getTime() > new Date(item.starts_at).getTime())
  const instructorItems = allEventIndexes.value.byInstructorDate.get(calendarInstructorDateKey(instructorId, dayKey)) ?? []
  const vehicleItems = (allEventIndexes.value.byDate.get(dayKey) ?? []).filter(item => item.vehicle_id === vehicleId)
  return !overlaps(instructorItems) && !overlaps(vehicleItems)
}

function mobileInstructorSuggestion(date: Date, instructorId: string): { startTime: string; vehicleId: string } | null {
  for (let minute = 8 * 60; minute <= 19 * 60; minute += 30) {
    const startTime = String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0')
    for (const vehicle of mobileVehicleOptions.value) {
      if (weeklyDispatchPairIsFreeAt(date, instructorId, vehicle.id, startTime)) return { startTime, vehicleId: vehicle.id }
    }
  }
  return null
}

function mobileVehicleSuggestion(date: Date, vehicleId: string): { startTime: string; instructorId: string } | null {
  for (let minute = 8 * 60; minute <= 19 * 60; minute += 30) {
    const startTime = String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0')
    for (const instructor of mobileInstructorOptions.value) {
      if (weeklyDispatchPairIsFreeAt(date, instructor.id, vehicleId, startTime)) return { startTime, instructorId: instructor.id }
    }
  }
  return null
}

function openMobileInstructorLesson(date: Date, instructorId: string): void {
  const suggestion = mobileInstructorSuggestion(date, instructorId)
  if (!suggestion) return
  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKey(date),
    start_time: suggestion.startTime,
    instructor_id: instructorId,
    vehicle_id: suggestion.vehicleId,
  }
  customMeetingPlaceMode.value = false
  error.value = ''
  drawerOpen.value = true
}

function openMobileVehicleLesson(date: Date, vehicleId: string): void {
  const suggestion = mobileVehicleSuggestion(date, vehicleId)
  if (!suggestion) return
  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKey(date),
    start_time: suggestion.startTime,
    instructor_id: suggestion.instructorId,
    vehicle_id: vehicleId,
  }
  customMeetingPlaceMode.value = false
  error.value = ''
  drawerOpen.value = true
}

function weeklyDispatchInstructorSuggestion(date: Date, instructorId: string): { startTime: string; vehicleId: string } | null {
  for (let minute = 8 * 60; minute <= 19 * 60; minute += 30) {
    const startTime = String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0')
    for (const vehicle of weeklyDispatchVehicleRows.value) {
      if (weeklyDispatchPairIsFreeAt(date, instructorId, vehicle.id, startTime)) return { startTime, vehicleId: vehicle.id }
    }
  }
  return null
}

function weeklyDispatchVehicleSuggestion(date: Date, vehicleId: string): { startTime: string; instructorId: string } | null {
  for (let minute = 8 * 60; minute <= 19 * 60; minute += 30) {
    const startTime = String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0')
    for (const instructor of weeklyDispatchInstructorRows.value) {
      if (weeklyDispatchPairIsFreeAt(date, instructor.id, vehicleId, startTime)) return { startTime, instructorId: instructor.id }
    }
  }
  return null
}

function openWeeklyDispatchInstructorLesson(date: Date, instructorId: string): void {
  const suggestion = weeklyDispatchInstructorSuggestion(date, instructorId)
  if (!suggestion) return
  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKey(date),
    start_time: suggestion.startTime,
    instructor_id: instructorId,
    vehicle_id: suggestion.vehicleId,
  }
  customMeetingPlaceMode.value = false
  error.value = ''
  drawerOpen.value = true
}

function openWeeklyDispatchVehicleLesson(date: Date, vehicleId: string): void {
  const suggestion = weeklyDispatchVehicleSuggestion(date, vehicleId)
  if (!suggestion) return
  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKey(date),
    start_time: suggestion.startTime,
    instructor_id: suggestion.instructorId,
    vehicle_id: vehicleId,
  }
  customMeetingPlaceMode.value = false
  error.value = ''
  drawerOpen.value = true
}

function dispatchInstructorSuggestion(date: Date, instructorId: string): { startTime: string; vehicleId: string } | null {
  for (let minute = 8 * 60; minute <= 19 * 60; minute += 30) {
    const startTime = String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0')
    for (const vehicle of dispatchVehicleRows.value) {
      if (weeklyDispatchPairIsFreeAt(date, instructorId, vehicle.id, startTime)) return { startTime, vehicleId: vehicle.id }
    }
  }
  return null
}

function dispatchVehicleSuggestion(date: Date, vehicleId: string): { startTime: string; instructorId: string } | null {
  for (let minute = 8 * 60; minute <= 19 * 60; minute += 30) {
    const startTime = String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0')
    for (const instructor of dispatchInstructorRows.value) {
      if (weeklyDispatchPairIsFreeAt(date, instructor.id, vehicleId, startTime)) return { startTime, instructorId: instructor.id }
    }
  }
  return null
}

function openDispatchInstructorLesson(date: Date, instructorId: string): void {
  const suggestion = dispatchInstructorSuggestion(date, instructorId)
  if (!suggestion) return
  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKey(date),
    start_time: suggestion.startTime,
    instructor_id: instructorId,
    vehicle_id: suggestion.vehicleId,
  }
  customMeetingPlaceMode.value = false
  error.value = ''
  drawerOpen.value = true
}

function openDispatchVehicleLesson(date: Date, vehicleId: string): void {
  const suggestion = dispatchVehicleSuggestion(date, vehicleId)
  if (!suggestion) return
  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKey(date),
    start_time: suggestion.startTime,
    instructor_id: suggestion.instructorId,
    vehicle_id: vehicleId,
  }
  customMeetingPlaceMode.value = false
  error.value = ''
  drawerOpen.value = true
}

function studentStartTime(date: Date, studentId: string): string | null {
  const dayKey = dateKey(date)
  const occupied = (allEventIndexes.value.byDate.get(dayKey) ?? [])
    .filter((item) => item.student_id === studentId && ['scheduled', 'planned', 'booked', 'booked_unformalized'].includes(item.status))
    .map((item) => ({ start: new Date(item.starts_at).getTime(), end: new Date(item.ends_at).getTime() }))

  for (let minute = 8 * 60; minute <= 19 * 60; minute += 30) {
    const time = `${String(Math.floor(minute / 60)).padStart(2, '0')}:${String(minute % 60).padStart(2, '0')}`
    const start = buildDateTime(dayKey, time)
    if (!start) continue
    const end = new Date(start.getTime() + 60 * 60_000)
    if (!occupied.some((slot) => start.getTime() < slot.end && end.getTime() > slot.start)) return time
  }

  return null
}

function openStudentLesson(date: Date, studentId: string): void {
  const startTime = studentStartTime(date, studentId)
  if (!startTime) return

  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKey(date),
    start_time: startTime,
    student_id: studentId,
  }
  customMeetingPlaceMode.value = false
  error.value = ''
  drawerOpen.value = true
}

async function loadCalendarContext(): Promise<boolean> {
  try {
    const result = await api<{ timezone: string; as_of: string }>('/api/v1/calendar/context')
    if (!result.data.timezone || !Number.isFinite(Date.parse(result.data.as_of))) throw new Error('Invalid calendar context')
    new Intl.DateTimeFormat('en', { timeZone: result.data.timezone }).format(new Date(result.data.as_of))
    organizationTimezone.value = result.data.timezone
    cursor.value = startOfDay(new Date())
    return true
  } catch (caught: unknown) {
    handleError(caught)
    if (!error.value) error.value = 'Nie udało się pobrać strefy czasowej szkoły. Kalendarz nie może bezpiecznie wyznaczyć terminów.'
    return false
  }
}

onMounted(async () => {
  mobileInstructorViewportQuery?.addEventListener('change', updateMobileInstructorViewport)
  document.addEventListener('pointerdown', handleWeekTimelineDocumentPointerDown, true)
  document.addEventListener('mousedown', handleWeekTimelineDocumentMouseDown, true)
  document.addEventListener('pointermove', handleWeekTimelineDocumentPointerMove, true)
  document.addEventListener('pointerup', handleWeekTimelineDocumentPointerUp, true)
  document.addEventListener('mouseup', handleWeekTimelineDocumentMouseUp, true)
  document.addEventListener('pointercancel', handleWeekTimelineDocumentPointerCancel, true)
  if (!await loadCalendarContext()) return
  try {
    worktimeVisible.value = (await api<{ can_view: boolean }>('/api/v1/calendar/worktime/access')).data.can_view
  } catch {
    worktimeVisible.value = false
  }
  try {
    resourceUtilizationVisible.value = (await api<{ can_view: boolean }>('/api/v1/calendar/resource-utilization/access')).data.can_view
  } catch {
    resourceUtilizationVisible.value = false
  }
  await loadReferences()
  applyInitialSelections()
  const scheduleStudentId = query.get('schedule_student')
  const scheduleCourseId = query.get('schedule_course')
  if (scheduleStudentId && activeStudents.value.some(item => item.id === scheduleStudentId)) {
    openQuickNextLesson(scheduleStudentId, scheduleCourseId)
  }
  if (!worktimeVisible.value && view.value === 'worktime') view.value = 'month'
  if (!resourceUtilizationVisible.value && view.value === 'utilization') view.value = 'month'

  if (query.get('action') === 'create') {
    openCreate()
  }

  await loadEvents()
})

async function loadReferences(): Promise<void> {
  if (referencesLoading.value) return
  referencesLoading.value = true
  referencesError.value = ''
  const results = await Promise.allSettled([
    api<Paginated<Student>>('/api/v1/students?per_page=100'),
    api<Paginated<StaffResource>>('/api/v1/staff?per_page=100'),
    api<Paginated<VehicleResource>>('/api/v1/vehicles?per_page=100'),
    api<LocationResource[]>('/api/v1/locations'),
  ])

  if (results[0].status === 'fulfilled') students.value = results[0].value.data.data
  if (results[1].status === 'fulfilled') staff.value = results[1].value.data.data
  if (results[2].status === 'fulfilled') vehicles.value = results[2].value.data.data
  if (results[3].status === 'fulfilled') locations.value = results[3].value.data
  if (results.some(result => result.status === 'rejected')) {
    referencesError.value = 'Nie udało się załadować części list kursantów, instruktorów, pojazdów lub lokalizacji. Ponów próbę przed planowaniem.'
  }
  referencesLoaded.value = true
  referencesLoading.value = false
}

const calendarViewValues: CalendarView[] = ['month', 'week', 'week-timeline', 'day', 'dispatch', 'weekly-dispatch', 'instructors', 'vehicles', 'student', 'unassigned', 'worktime', 'utilization']
const calendarStatusValues = ['all', 'planned', 'completed', 'cancelled'] as const
const calendarEventTypeValues: CalendarEventType[] = ['general_event', 'driving_lesson', 'individual_theory_session', 'group_theory_session', 'important_date']
const hasCustomCalendarFilters = computed(() => {
  const hasPartialSelection = (selected: string[], available: string[]) =>
    selected.length !== available.length || available.some((id) => !selected.includes(id))

  return selectedTypes.value.length !== calendarEventTypeValues.length
    || calendarEventTypeValues.some((type) => !selectedTypes.value.includes(type))
    || hasPartialSelection(selectedStaff.value, activeStaff.value.map((item) => item.id))
    || hasPartialSelection(selectedVehicles.value, activeVehicles.value.map((item) => item.id))
    || hasPartialSelection(selectedLocations.value, activeLocations.value.map((item) => item.id))
    || statusFilter.value !== 'all'
    || studentFilter.value !== ''
    || eventSearch.value.trim() !== ''
})

function clearCalendarFilters(): void {
  selectedTypes.value = [...calendarEventTypeValues]
  selectedStaff.value = activeStaff.value.map((item) => item.id)
  selectedVehicles.value = activeVehicles.value.map((item) => item.id)
  selectedLocations.value = activeLocations.value.map((item) => item.id)
  statusFilter.value = 'all'
  studentFilter.value = ''
  eventSearch.value = ''
  mobileInstructorId.value = selectedStaff.value[0] ?? ''
}

const initialCalendarStateApplied = ref(false)

function queryIds(name: string, legacyValue: string | null): string[] | null {
  if (query.has(name)) {
    return (query.get(name) ?? '').split(',').map(value => value.trim()).filter(Boolean)
  }
  return legacyValue ? [legacyValue] : null
}

function applyInitialSelections(): void {
  const staffIds = queryIds('staff', initialStaffId)
  const vehicleIds = queryIds('vehicles', initialVehicleId)
  const locationIds = queryIds('locations', initialLocationId)

  selectedStaff.value = staffIds === null
    ? activeStaff.value.map((item) => item.id)
    : activeStaff.value.filter((item) => staffIds.includes(item.id)).map((item) => item.id)
  selectedVehicles.value = vehicleIds === null
    ? activeVehicles.value.map((item) => item.id)
    : activeVehicles.value.filter((item) => vehicleIds.includes(item.id)).map((item) => item.id)
  selectedLocations.value = locationIds === null
    ? activeLocations.value.map((item) => item.id)
    : activeLocations.value.filter((item) => locationIds.includes(item.id)).map((item) => item.id)

  mobileInstructorId.value = selectedStaff.value[0] ?? ''

  const requestedTypes = query.get('types')
  if (requestedTypes !== null) {
    const allowed = requestedTypes.split(',').filter((value): value is CalendarEventType =>
      calendarEventTypeValues.includes(value as CalendarEventType),
    )
    selectedTypes.value = allowed
  }

  const requestedStatus = query.get('status')
  if (requestedStatus && calendarStatusValues.includes(requestedStatus as typeof calendarStatusValues[number])) {
    statusFilter.value = requestedStatus as typeof statusFilter.value
  }

  const requestedStudent = query.get('student')
  if (requestedStudent && activeStudents.value.some((item) => item.id === requestedStudent)) {
    studentFilter.value = requestedStudent
  }

  const requestedSearch = query.get('q')
  if (requestedSearch !== null) eventSearch.value = requestedSearch

  const requestedView = query.get('view')
  if (requestedView && calendarViewValues.includes(requestedView as CalendarView)) {
    view.value = requestedView as CalendarView
  }

  const requestedDate = query.get('date')
  if (requestedDate && /^\d{4}-\d{2}-\d{2}$/.test(requestedDate)) {
    const parsedDate = new Date(`${requestedDate}T12:00:00Z`)
    if (Number.isFinite(parsedDate.getTime()) && dateKey(parsedDate) === requestedDate) {
      cursor.value = parsedDate
    }
  }

  initialCalendarStateApplied.value = true
}

function syncCalendarStateToUrl(): void {
  if (!initialCalendarStateApplied.value) return

  const params = new URLSearchParams(window.location.search)
  params.delete('w')
  params.delete('v')
  params.delete('b')
  params.delete('action')

  const setSelection = (key: string, selected: string[], active: string[]) => {
    if (selected.length === active.length && active.every(id => selected.includes(id))) {
      params.delete(key)
    } else {
      params.set(key, selected.join(','))
    }
  }

  setSelection('staff', selectedStaff.value, activeStaff.value.map(item => item.id))
  setSelection('vehicles', selectedVehicles.value, activeVehicles.value.map(item => item.id))
  setSelection('locations', selectedLocations.value, activeLocations.value.map(item => item.id))

  if (selectedTypes.value.length === calendarEventTypeValues.length
    && calendarEventTypeValues.every(type => selectedTypes.value.includes(type))) {
    params.delete('types')
  } else {
    params.set('types', selectedTypes.value.join(','))
  }

  if (statusFilter.value === 'all') params.delete('status')
  else params.set('status', statusFilter.value)

  if (studentFilter.value) params.set('student', studentFilter.value)
  else params.delete('student')

  if (eventSearch.value.trim()) params.set('q', eventSearch.value.trim())
  else params.delete('q')

  if (view.value === 'month') params.delete('view')
  else params.set('view', view.value)

  params.set('date', dateKey(cursor.value))

  const queryString = params.toString()
  const nextUrl = `${window.location.pathname}${queryString ? `?${queryString}` : ''}${window.location.hash}`
  window.history.replaceState(window.history.state, '', nextUrl)
}

watch(
  [selectedStaff, selectedVehicles, selectedLocations, selectedTypes, statusFilter, studentFilter, eventSearch, view, cursor],
  syncCalendarStateToUrl,
  { deep: true },
)

watch(() => dateKey(cursor.value), (value) => {
  dateJump.value = value
  clearBulkCompletionSelection()
}, { immediate: true })
watch([view, () => dateKey(cursor.value), organizationTimezone, initialCalendarStateApplied], () => {
  if (initialCalendarStateApplied.value) {
    void loadVehicleAvailability()
    void loadInstructorAvailability()
  }
})

async function loadVehicleAvailability(): Promise<void> {
  const sequence = ++vehicleAvailabilitySequence
  if (view.value !== 'vehicles' && view.value !== 'weekly-dispatch' && view.value !== 'dispatch') {
    vehicleAvailabilitySlots.value = []
    vehicleAvailabilityLoading.value = false
    vehicleAvailabilityError.value = ''
    return
  }

  vehicleAvailabilityLoading.value = true
  vehicleAvailabilityError.value = ''
  vehicleAvailabilitySlots.value = []
  try {
    const params = new URLSearchParams({ from: period.value.start.toISOString(), to: period.value.end.toISOString() })
    const result = await api<AvailabilitySlotResponse[]>(`/api/v1/availability-slots?${params.toString()}`)
    if (sequence !== vehicleAvailabilitySequence) return
    vehicleAvailabilitySlots.value = result.data
      .filter((slot): slot is AvailabilitySlotResponse & { vehicle_id: string } => slot.status === 'available' && typeof slot.vehicle_id === 'string')
      .map(slot => ({ id: slot.id, vehicle_id: slot.vehicle_id, location_id: slot.location_id, starts_at: slot.starts_at, ends_at: slot.ends_at }))
    if (view.value === 'weekly-dispatch') {
      instructorAvailabilitySlots.value = result.data
        .filter((slot): slot is AvailabilitySlotResponse & { instructor_id: string } => slot.status === 'available' && typeof slot.instructor_id === 'string')
        .map(slot => ({ id: slot.id, instructor_id: slot.instructor_id, location_id: slot.location_id, starts_at: slot.starts_at, ends_at: slot.ends_at }))
      instructorAvailabilityError.value = ''
      instructorAvailabilityLoading.value = false
    }
  } catch {
    if (sequence !== vehicleAvailabilitySequence) return
    vehicleAvailabilitySlots.value = []
    vehicleAvailabilityError.value = 'Nie udało się pobrać opublikowanych okien dostępności pojazdów.'
    if (view.value === 'weekly-dispatch') {
      instructorAvailabilitySlots.value = []
      instructorAvailabilityError.value = 'Nie udało się pobrać opublikowanych okien dostępności instruktorów.'
      instructorAvailabilityLoading.value = false
    }
  } finally {
    if (sequence === vehicleAvailabilitySequence) vehicleAvailabilityLoading.value = false
  }
}

async function loadInstructorAvailability(): Promise<void> {
  const sequence = ++instructorAvailabilitySequence
  // Weekly dispatch consumes both resource kinds from the single availability
  // projection loaded by loadVehicleAvailability. A second request here would
  // duplicate reads and make the two projections race independently.
  if (view.value === 'weekly-dispatch') {
    instructorAvailabilityLoading.value = false
    return
  }
  if (view.value !== 'instructors' && view.value !== 'dispatch') {
    instructorAvailabilitySlots.value = []
    instructorAvailabilityLoading.value = false
    instructorAvailabilityError.value = ''
    return
  }

  instructorAvailabilityLoading.value = true
  instructorAvailabilityError.value = ''
  instructorAvailabilitySlots.value = []
  try {
    const params = new URLSearchParams({ from: period.value.start.toISOString(), to: period.value.end.toISOString() })
    const result = await api<AvailabilitySlotResponse[]>(`/api/v1/availability-slots?${params.toString()}`)
    if (sequence !== instructorAvailabilitySequence) return
    instructorAvailabilitySlots.value = result.data
      .filter((slot): slot is AvailabilitySlotResponse & { instructor_id: string } => slot.status === 'available' && typeof slot.instructor_id === 'string')
      .map(slot => ({ id: slot.id, instructor_id: slot.instructor_id, location_id: slot.location_id, starts_at: slot.starts_at, ends_at: slot.ends_at }))
  } catch {
    if (sequence !== instructorAvailabilitySequence) return
    instructorAvailabilitySlots.value = []
    instructorAvailabilityError.value = 'Nie udało się pobrać opublikowanych okien dostępności instruktorów.'
  } finally {
    if (sequence === instructorAvailabilitySequence) instructorAvailabilityLoading.value = false
  }
}

async function loadEvents(): Promise<void> {
  const requestSequence = ++eventLoadSequence
  loading.value = true
  error.value = ''

  try {
    const params = new URLSearchParams()
    params.set('from', period.value.start.toISOString())
    params.set('to', period.value.end.toISOString())
    ;(['general_event', 'driving_lesson', 'individual_theory_session', 'group_theory_session', 'important_date'] as CalendarEventType[])
      .forEach((type) => params.append('event_type[]', type))

    const result = await api<CalendarItem[]>(`/api/v1/calendar/events?${params.toString()}`)
    if (requestSequence === eventLoadSequence) {
      events.value = result.data
      eventsLoaded.value = true
    }
  } catch (caught: unknown) {
    if (requestSequence === eventLoadSequence) handleError(caught)
  } finally {
    if (requestSequence === eventLoadSequence) loading.value = false
  }
}

function handleCalendarDialogTab(event: KeyboardEvent): void {
  if (event.key !== 'Tab') return

  const dialog = activeCalendarDialog()
  if (!dialog) return

  // Keep the entire modal keyboard boundary active even if focus is moved
  // outside the calendar workspace (for example by browser/assistive tooling).
  // Include every enabled control, including the close button, in DOM order.
  const controls = Array.from(dialog.querySelectorAll<HTMLElement>(
    'button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), a[href], [tabindex]:not([tabindex="-1"])',
  )).filter(control => control.getClientRects().length > 0
    && getComputedStyle(control).visibility !== 'hidden'
    && !control.closest('[aria-hidden="true"]'))
  const first = controls[0]
  const last = controls[controls.length - 1]

  if (controls.length === 0) {
    event.preventDefault()
    dialog.focus()
  } else if (event.shiftKey && (document.activeElement === first || !dialog.contains(document.activeElement))) {
    event.preventDefault()
    last?.focus()
  } else if (!event.shiftKey && (document.activeElement === last || !dialog.contains(document.activeElement))) {
    event.preventDefault()
    first?.focus()
  }
}

function handleCalendarKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    if (bulkCompletionConfirmOpen.value) bulkCompletionConfirmOpen.value = false
    else if (bulkRescheduleOpen.value) bulkRescheduleOpen.value = false
    else if (bulkReassignOpen.value) bulkReassignOpen.value = false
    else if (bulkCancelOpen.value) bulkCancelOpen.value = false
    else if (vehicleDayCopyOpen.value) vehicleDayCopyOpen.value = false
    else if (vehicleWeekCopyOpen.value) vehicleWeekCopyOpen.value = false
    else if (vehicleMonthCopyOpen.value) vehicleMonthCopyOpen.value = false
    else if (instructorWeekCopyOpen.value) instructorWeekCopyOpen.value = false
    else if (instructorMonthCopyOpen.value) instructorMonthCopyOpen.value = false
    else if (dayCopyOpen.value) dayCopyOpen.value = false
    else if (drawerOpen.value) closeDrawer()
    else if (dailyPlanOpen.value) dailyPlanOpen.value = false
    else if (editingLesson.value) {
      editingLesson.value = null
      lessonDropTarget.value = null
    } else if (selectedGeneralEvent.value) selectedGeneralEvent.value = null
    else if (exportOpen.value) exportOpen.value = false
    else if (availabilityOpen.value) availabilityOpen.value = false
    else if (subscriptionOpen.value) subscriptionOpen.value = false
    return
  }

  const target = event.target
  if (!(target instanceof HTMLElement) || target.isContentEditable || target.closest('input, select, textarea, button, [role="dialog"]')) return

  if (event.altKey && event.key === 'ArrowLeft') {
    event.preventDefault()
    navigate(-1)
  } else if (event.altKey && event.key === 'ArrowRight') {
    event.preventDefault()
    navigate(1)
  }
}

function weeklyPlanStart(): string {
  const localDate = dateKeyInTimeZone(cursor.value, organizationTimezone.value)
  return dateKey(startOfWeek(dateFromCalendarKey(localDate)))
}

function openDailyPlan(): void {
  if (loading.value) return
  dailyPlanDate.value = dateKey(cursor.value)
  dailyPlanOpen.value = true
}

function printDailyPlan(): void {
  if (!dailyPlanOpen.value) return
  window.print()
}

function printPlan(): void {
  window.print()
}

function openExport(): void {
  if (view.value === 'month') {
    const [year, month] = dateKey(cursor.value).split('-').map(Number)
    exportFrom.value = dateKey(new Date(Date.UTC(year, month - 1, 1, 12)))
    exportTo.value = dateKey(new Date(Date.UTC(year, month, 0, 12)))
  } else {
    exportFrom.value = dateKeyInTimeZone(period.value.start, organizationTimezone.value)
    exportTo.value = addCalendarDays(dateKeyInTimeZone(period.value.end, organizationTimezone.value), -1)
  }
  exportStaff.value = selectedStaff.value.length === 1 ? selectedStaff.value[0] ?? '' : ''
  exportError.value = ''
  exportOpen.value = true
}

async function downloadCalendar(): Promise<void> {
  if (exportBusy.value) return
  exportError.value = ''
  const days = (Date.parse(exportTo.value) - Date.parse(exportFrom.value)) / 86400000
  if (!Number.isFinite(days) || days < 0 || days > 92) {
    exportError.value = 'Wybierz zakres od 1 do 93 dni.'
    return
  }
  exportBusy.value = true
  try {
    const params = new URLSearchParams({ from: exportFrom.value, to: exportTo.value })
    if (exportStaff.value) params.set('staff_id', exportStaff.value)
    const response = await fetch('/api/v1/calendar/export.ics?' + params.toString(), {
      credentials: 'same-origin',
      headers: { Accept: 'text/calendar, application/json' },
      cache: 'no-store',
    })
    if (!response.ok || !response.headers.get('Content-Type')?.toLowerCase().startsWith('text/calendar')) {
      throw new Error('Export failed')
    }
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement('a')
    link.href = url
    link.download = 'osk-calendar.ics'
    document.body.appendChild(link)
    link.click()
    link.remove()
    window.setTimeout(() => URL.revokeObjectURL(url), 1000)
    exportOpen.value = false
  } catch {
    exportError.value = 'Nie udało się pobrać kalendarza. Sprawdź uprawnienia lub zaloguj się ponownie.'
  } finally {
    exportBusy.value = false
  }
}

function switchView(next: CalendarView): void {
  view.value = next
  void loadEvents()
}

function navigate(direction: -1 | 1): void {
  if (view.value === 'month') {
    cursor.value = dateFromCalendarKey(`${cursor.value.getUTCFullYear()}-${String(cursor.value.getUTCMonth() + direction + 1).padStart(2, '0')}-01`)
  } else if (view.value === 'week' || view.value === 'week-timeline' || view.value === 'dispatch' || view.value === 'weekly-dispatch' || view.value === 'instructors' || view.value === 'vehicles' || view.value === 'student' || view.value === 'unassigned' || view.value === 'utilization') {
    cursor.value = addDays(cursor.value, direction * 7)
  } else {
    cursor.value = addDays(cursor.value, direction)
  }
  void loadEvents()
}

function jumpToDate(): void {
  const target = parseCalendarDateKey(dateJump.value)
  if (!target) {
    error.value = 'Wybierz prawidłową datę kalendarza.'
    return
  }
  error.value = ''
  cursor.value = target
  void loadEvents()
}

function goToday(): void {
  cursor.value = startOfDay(new Date())
  void loadEvents()
}

function toggleType(type: CalendarEventType): void {
  selectedTypes.value = selectedTypes.value.includes(type)
    ? selectedTypes.value.filter((value) => value !== type)
    : [...selectedTypes.value, type]
  void loadEvents()
}

function toggleSelection(target: 'staff' | 'vehicles' | 'locations', id: string): void {
  const list = target === 'staff'
    ? selectedStaff
    : target === 'vehicles'
      ? selectedVehicles
      : selectedLocations

  list.value = list.value.includes(id)
    ? list.value.filter((value) => value !== id)
    : [...list.value, id]
}

function selectAll(target: 'staff' | 'vehicles' | 'locations'): void {
  if (target === 'staff') selectedStaff.value = activeStaff.value.map((item) => item.id)
  if (target === 'vehicles') selectedVehicles.value = activeVehicles.value.map((item) => item.id)
  if (target === 'locations') selectedLocations.value = activeLocations.value.map((item) => item.id)
}

function clearAll(target: 'staff' | 'vehicles' | 'locations'): void {
  if (target === 'staff') selectedStaff.value = []
  if (target === 'vehicles') selectedVehicles.value = []
  if (target === 'locations') selectedLocations.value = []
}

function isFormalLesson(item: CalendarItem): item is FormalLessonCalendarItem {
  return item.event_type === 'driving_lesson' && item.source_kind === 'training_session'
}

function isIndividualTheorySession(item: CalendarItem): boolean {
  return item.event_type === 'individual_theory_session' && item.source_kind === 'training_session'
}

function openQuickNextLesson(studentId: string | null, courseId: string | null = null): void {
  if (!studentId) return
  selectedLesson.value = null
  quickNextCourseId.value = courseId
  quickNextStudentId.value = studentId
}

function chooseQuickNextLesson(value: { studentId: string; courseId: string; instructorId: string; vehicleId: string; startsAt: string; endsAt: string }): void {
  const start = new Date(value.startsAt)
  const end = new Date(value.endsAt)
  const localTime = (date: Date): string => new Intl.DateTimeFormat('en-GB', { timeZone: organizationTimezone.value, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(date)
  const minutes = Math.round((end.getTime() - start.getTime()) / 60000)
  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKeyInTimeZone(start, organizationTimezone.value),
    start_time: localTime(start),
    duration: String(Math.floor(minutes / 60)).padStart(2, '0') + ':' + String(minutes % 60).padStart(2, '0'),
    student_id: value.studentId,
    course_enrollment_id: value.courseId,
    instructor_id: value.instructorId,
    vehicle_id: value.vehicleId,
  }
  customMeetingPlaceMode.value = false
  quickNextStudentId.value = null
  quickNextCourseId.value = null
  error.value = ''
  drawerOpen.value = true
}

function fillCancelledSlotFromWaitlist(value: { studentId: string; courseId: string; instructorId: string; vehicleId: string; locationId: string; startsAt: string; endsAt: string }): void {
  const start = new Date(value.startsAt)
  const end = new Date(value.endsAt)
  const localTime = (date: Date): string => new Intl.DateTimeFormat('en-GB', { timeZone: organizationTimezone.value, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(date)
  const minutes = Math.round((end.getTime() - start.getTime()) / 60000)
  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKeyInTimeZone(start, organizationTimezone.value),
    start_time: localTime(start),
    duration: String(Math.floor(minutes / 60)).padStart(2, '0') + ':' + String(minutes % 60).padStart(2, '0'),
    student_id: value.studentId,
    course_enrollment_id: value.courseId,
    instructor_id: value.instructorId,
    vehicle_id: value.vehicleId,
    location_id: value.locationId,
  }
  selectedLesson.value = null
  customMeetingPlaceMode.value = false
  error.value = ''
  notice.value = 'Sprawdź dane i konflikty w edytorze. Zapis nastąpi dopiero po ręcznym potwierdzeniu.'
  drawerOpen.value = true
}

function openLesson(item: CalendarItem): void {
  if (item.event_type === 'general_event' && item.source_kind === 'calendar_event') {
    selectedGeneralEvent.value = item
    return
  }
  if (isFormalLesson(item) || isIndividualTheorySession(item)) selectedLesson.value = item
}

function editGeneralEvent(item: CalendarItem): void {
  const start = new Date(item.starts_at)
  const end = new Date(item.ends_at)
  const localTime = (date: Date): string => new Intl.DateTimeFormat('en-GB', {
    timeZone: organizationTimezone.value, hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).format(date)
  const minutes = Math.round((end.getTime() - start.getTime()) / 60_000)
  selectedGeneralEvent.value = null
  editingGeneralEvent.value = item
  form.value = {
    ...emptyForm(),
    event_type: 'general_event',
    name: item.name ?? '',
    start_date: dateKeyInTimeZone(start, organizationTimezone.value),
    start_time: localTime(start),
    duration: String(Math.floor(minutes / 60)).padStart(2, '0') + ':' + String(minutes % 60).padStart(2, '0'),
    student_id: item.student_id ?? '',
    instructor_id: item.instructor_id ?? '',
    vehicle_id: item.vehicle_id ?? '',
    location_id: item.location_id ?? '',
    custom_meeting_place: item.custom_meeting_place ?? '',
  }
  customMeetingPlaceMode.value = Boolean(item.custom_meeting_place)
  error.value = ''
  notice.value = ''
  drawerOpen.value = true
}

function openLessonEditor(item: CalendarItem, target: LessonDropTarget | null = null): void {
  if (!isFormalLesson(item) || item.status !== 'planned') return
  selectedLesson.value = null
  editingLesson.value = item
  lessonDropTarget.value = target ? {
    date: target.date,
    time: target.time,
    startsAt: target.startsAt,
    instructorId: target.instructorId,
    vehicleId: target.vehicleId,
  } : null
}

function startLessonDrag(event: DragEvent, item: CalendarItem): void {
  if (!isFormalLesson(item) || item.status !== 'planned') return
  const source = event.currentTarget instanceof HTMLElement
    ? event.currentTarget.dataset.lessonId
    : undefined
  const lessonId = source || item.source_id
  draggedLessonSourceId.value = lessonId
  weeklyDispatchDropTarget.value = null
  if (!event.dataTransfer) return
  event.dataTransfer.effectAllowed = 'move'
  event.dataTransfer.setData('application/x-osk-training-session', lessonId)
  event.dataTransfer.setData('text/plain', lessonId)
}

// Only the active in-app drag state is authoritative. Chromium can retain
// stale DataTransfer text from a preceding native drag; falling back to it
// after dragend cleared the active state can open the editor for another lesson.
function consumeDraggedLessonId(event: DragEvent): string | null {
  if (event.type !== 'drop') return null
  // The custom in-app MIME value belongs to this native drag session. Prefer
  // it over reactive state so consecutive drags cannot reuse the previous
  // lesson if dragend delivery and Vue updates are interleaved by Chromium.
  const transferredId = event.dataTransfer?.getData('application/x-osk-training-session').trim() || ''
  const activeId = draggedLessonSourceId.value
  draggedLessonSourceId.value = null
  return transferredId || activeId
}

function allowLessonDrop(event: DragEvent): void {
  event.preventDefault()
  if (event.dataTransfer) event.dataTransfer.dropEffect = 'move'
}

function trackWeeklyDispatchDropTarget(
  event: DragEvent,
  date: string,
  resourceId: string,
  resourceKind: 'instructor' | 'vehicle',
): void {
  allowLessonDrop(event)
  if (draggedLessonSourceId.value !== null) {
    weeklyDispatchDropTarget.value = { date, resourceId, resourceKind }
  }
}

function dropWeeklyDispatchResourceAtPosition(
  event: DragEvent,
  resourceId: string,
  resourceKind: 'instructor' | 'vehicle',
): void {
  const resource = event.currentTarget
  if (!(resource instanceof HTMLElement)) return
  const daysContainer = resource.querySelector<HTMLElement>('.weekly-dispatch-days')
  if (!daysContainer) return

  // Native HTML drag may retarget drop to the resource wrapper. Do not reject
  // the event against the aggregate days-container rectangle: Chromium can
  // report the resource wrapper as the drop target even when the pointer is
  // physically over a nested day. Resolve the concrete day below by hit-test
  // first and its own rectangle second.
  // Native HTML drag may retarget drop to the resource wrapper. This bubble
  // fallback resolves the physical day/availability target without preempting
  // a more specific day or availability handler during capture.
  const pointTargets = document.elementsFromPoint(event.clientX, event.clientY)
  const availabilityTarget = pointTargets
    .map(target => target instanceof Element
      ? target.closest<HTMLElement>('.weekly-dispatch-availability-drop-target')
      : null)
    .find((target): target is HTMLElement => Boolean(target && resource.contains(target))) ?? null
  const slotId = availabilityTarget?.dataset.slotId
  if (slotId) {
    event.preventDefault()
    event.stopPropagation()
    if (resourceKind === 'instructor') {
      const slot = instructorAvailabilitySlots.value.find(candidate =>
        candidate.id === slotId && candidate.instructor_id === resourceId)
      if (slot) dropLessonAtAvailability(event, slot, { kind: 'instructor', id: resourceId })
    } else {
      const slot = vehicleAvailabilitySlots.value.find(candidate =>
        candidate.id === slotId && candidate.vehicle_id === resourceId)
      if (slot) dropLessonAtAvailability(event, slot, { kind: 'vehicle', id: resourceId })
    }
    return
  }

  // Chromium can dispatch the native drop to the resource wrapper even
  // when the pointer is physically over a nested day cell. Resolve that
  // physical child first; retain the rectangle fallback for retargeted events
  // whose hit-test resolves to a non-day wrapper.
  const physicalDay = pointTargets
    .map(target => target instanceof Element
      ? target.closest<HTMLElement>('.weekly-dispatch-day')
      : null)
    .find((day): day is HTMLElement => Boolean(day && resource.contains(day))) ?? null
  const geometricDay = Array.from(resource.querySelectorAll<HTMLElement>('.weekly-dispatch-day'))
    .find(day => {
      const rect = day.getBoundingClientRect()
      const visibleLeft = Math.max(rect.left, 0)
      const visibleRight = Math.min(rect.right, window.innerWidth)
      const visibleTop = Math.max(rect.top, 0)
      const visibleBottom = Math.min(rect.bottom, window.innerHeight)
      return event.clientX >= visibleLeft && event.clientX <= visibleRight
        && event.clientY >= visibleTop && event.clientY <= visibleBottom
    }) ?? null
  // Chromium can retarget the native drop to the resource wrapper while its
  // hit-test coordinates no longer resolve to the nested day. The last
  // dragenter/dragover-captured day is the strongest fallback for this same
  // resource; startLessonDrag clears it and dragend clears it after the drop.
  const trackedTarget = weeklyDispatchDropTarget.value
  const trackedDay = trackedTarget && draggedLessonSourceId.value !== null
    && trackedTarget.resourceId === resourceId
    && trackedTarget.resourceKind === resourceKind
    ? Array.from(resource.querySelectorAll<HTMLElement>('.weekly-dispatch-day'))
      .find(day => day.dataset.date === trackedTarget.date) ?? null
    : null
  const targetDay = physicalDay ?? trackedDay ?? geometricDay
  const date = targetDay?.dataset.date
  if (!date) return
  event.preventDefault()
  event.stopPropagation()
  if (resourceKind === 'instructor') dropLesson(event, date, resourceId)
  else dropVehicleLesson(event, date, resourceId)
}

function dropWeeklyDispatchBoardAtPosition(event: DragEvent): void {
  const board = event.currentTarget
  if (!(board instanceof HTMLElement)) return

  // Chromium may retarget a native drop to the board instead of the nested
  // day/availability element. The rendered day cells share the
  // weekly-dispatch-day class; their stable test ids identify resource kind.
  // Resolve the physical pointer location against those actual DOM contracts.
  const instructorSelector = '.weekly-dispatch-day[data-testid="weekly-dispatch-instructor-day"]'
  const vehicleSelector = '.weekly-dispatch-day[data-testid="weekly-dispatch-vehicle-day"]'
  // Preserve the browser's semantic drop target before consulting hit-testing.
  // Chromium can retarget native drag events to an overlay or ancestor; when
  // event.target is still inside a resource day it is the strongest evidence
  // of the intended destination. Pointer hit-testing and geometry are fallbacks.
  const eventTargetDay = event.target instanceof Element
    ? event.target.closest<HTMLElement>(`${instructorSelector}, ${vehicleSelector}`)
    : null
  const pointTargets = document.elementsFromPoint(event.clientX, event.clientY)
  const trackedTarget = weeklyDispatchDropTarget.value
  const trackedDay = trackedTarget && draggedLessonSourceId.value !== null
    ? Array.from(board.querySelectorAll<HTMLElement>(`${instructorSelector}, ${vehicleSelector}`))
      .find(candidate => candidate.dataset.date === trackedTarget.date
        && candidate.dataset.resourceId === trackedTarget.resourceId
        && candidate.matches(trackedTarget.resourceKind === 'instructor' ? instructorSelector : vehicleSelector)) ?? null
    : null
  const day = (eventTargetDay && board.contains(eventTargetDay) ? eventTargetDay : null)
    ?? pointTargets
      .map(target => target instanceof Element
        ? target.closest<HTMLElement>(`${instructorSelector}, ${vehicleSelector}`)
        : null)
      .find((candidate): candidate is HTMLElement => Boolean(candidate && board.contains(candidate)))
    ?? Array.from(board.querySelectorAll<HTMLElement>(`${instructorSelector}, ${vehicleSelector}`))
      .find(candidate => {
        const bounds = candidate.getBoundingClientRect()
        return event.clientX >= bounds.left && event.clientX <= bounds.right
          && event.clientY >= bounds.top && event.clientY <= bounds.bottom
      })
    ?? trackedDay
  if (!day) return

  const resourceId = day.dataset.resourceId
  const date = day.dataset.date
  if (!resourceId || !date) return

  event.preventDefault()
  event.stopPropagation()

  // Prefer the actual hit-tested slot, with a geometry fallback for browser
  // retargeting/overlays. A slot is valid only when it belongs to this day and
  // to the resource represented by the day cell.
  const slotTarget = pointTargets
    .map(target => target instanceof Element
      ? target.closest<HTMLElement>('.weekly-dispatch-availability-drop-target')
      : null)
    .find((candidate): candidate is HTMLElement => Boolean(candidate && day.contains(candidate)))
    ?? Array.from(day.querySelectorAll<HTMLElement>('.weekly-dispatch-availability-drop-target'))
      .find(candidate => {
        const bounds = candidate.getBoundingClientRect()
        return event.clientX >= bounds.left && event.clientX <= bounds.right
          && event.clientY >= bounds.top && event.clientY <= bounds.bottom
      })
  const slotId = slotTarget?.dataset.slotId

  if (day.matches(instructorSelector)) {
    const slot = slotId
      ? instructorAvailabilitySlots.value.find(candidate => candidate.id === slotId && candidate.instructor_id === resourceId)
      : undefined
    if (slot) dropLessonAtAvailability(event, slot, { kind: 'instructor', id: resourceId })
    else dropLesson(event, date, resourceId)
    return
  }

  const slot = slotId
    ? vehicleAvailabilitySlots.value.find(candidate => candidate.id === slotId && candidate.vehicle_id === resourceId)
    : undefined
  if (slot) dropLessonAtAvailability(event, slot, { kind: 'vehicle', id: resourceId })
  else dropVehicleLesson(event, date, resourceId)
}

function dropLesson(event: DragEvent, date: string, instructorId: string): void {
  // Native drag events can be retargeted to an overlay or ancestor even when
  // the pointer is physically over a published availability window. Resolve
  // the physical drop point first; the day-level capture handler runs before
  // the nested slot handler and must not consume the lesson as a plain-day drop.
  const physicalTarget = document.elementFromPoint(event.clientX, event.clientY)
  const availabilityTarget = (physicalTarget instanceof Element ? physicalTarget : null)
    ?.closest<HTMLElement>('.weekly-dispatch-availability-drop-target')
    ?? (event.target instanceof Element
      ? event.target.closest<HTMLElement>('.weekly-dispatch-availability-drop-target')
      : null)
  const hitTestSlot = instructorAvailabilityForDay(instructorId, date)
    .find(slot => {
      const element = Array.from(document.querySelectorAll<HTMLElement>('.weekly-dispatch-availability-drop-target'))
        .find(candidate => candidate.dataset.slotId === slot.id)
      if (!element) return false
      const rect = element.getBoundingClientRect()
      return event.clientX >= rect.left && event.clientX <= rect.right
        && event.clientY >= rect.top && event.clientY <= rect.bottom
    })
  // A plain day drop must not be silently reinterpreted as a drop into
  // the day's only published availability window. That window is a target
  // only when the pointer/event actually identifies it; otherwise preserve
  // the lesson's wall-clock time and open the ordinary day editor.
  const slotId = availabilityTarget?.dataset.slotId ?? hitTestSlot?.id
  if (slotId) {
    // A native drop can be retargeted to the day during capture. Resolve the
    // actual published availability window from the pointer coordinates as
    // well as the event target, so the lesson is moved to the slot instant
    // rather than merely retaining its original wall-clock time.
    event.preventDefault()
    event.stopPropagation()
    const slot = instructorAvailabilitySlots.value.find(candidate =>
      candidate.id === slotId && candidate.instructor_id === instructorId)
    if (slot) dropLessonAtAvailability(event, slot, { kind: 'instructor', id: instructorId })
    return
  }
  event.preventDefault()
  event.stopPropagation()
  const id = consumeDraggedLessonId(event)
  const item = events.value.find((candidate) => candidate.source_id === id && isFormalLesson(candidate))
  if (!item || item.status !== 'planned') return
  const time = formatTime(item.starts_at)
  const startsAt = buildDateTime(date, time)
  if (!startsAt) return
  openLessonEditor(item, { date, instructorId, time, startsAt: startsAt.toISOString() })
}

function dropVehicleLesson(event: DragEvent, date: string, vehicleId: string): void {
  event.preventDefault()
  event.stopPropagation()
  const id = consumeDraggedLessonId(event)
  const item = events.value.find((candidate) => candidate.source_id === id && isFormalLesson(candidate))
  if (!item || item.status !== 'planned') return
  const time = formatTime(item.starts_at)
  const startsAt = buildDateTime(date, time)
  if (!startsAt) return
  openLessonEditor(item, { date, vehicleId, time, startsAt: startsAt.toISOString() })
}

function dropLessonAtAvailability(
  event: DragEvent,
  slot: { starts_at: string; ends_at: string },
  resource: { kind: 'instructor' | 'vehicle'; id: string },
): void {
  event.preventDefault()
  event.stopPropagation()
  const id = consumeDraggedLessonId(event)
  const item = events.value.find((candidate) => candidate.source_id === id && isFormalLesson(candidate))
  if (!item || item.status !== 'planned') return

  const slotStart = new Date(slot.starts_at)
  const slotEnd = new Date(slot.ends_at)
  const lessonDuration = new Date(item.ends_at).getTime() - new Date(item.starts_at).getTime()
  if (Number.isNaN(slotStart.getTime()) || Number.isNaN(slotEnd.getTime())
    || slotEnd.getTime() - slotStart.getTime() < lessonDuration) return

  const target = {
    date: dateKeyInTimeZone(slotStart, organizationTimezone.value),
    time: formatTime(slot.starts_at),
    startsAt: slotStart.toISOString(),
    ...(resource.kind === 'instructor' ? { instructorId: resource.id } : { vehicleId: resource.id }),
  }
  if (!buildDateTime(target.date, target.time)) return
  openLessonEditor(item, target)
}

function dropVehicleLessonAtPosition(event: DragEvent, vehicleId: string): void {
  const target = event.target
  const day = target instanceof Element
    ? target.closest<HTMLElement>('.instructor-week-day')
    : null
  const date = day?.dataset.workDate
  if (!date) return
  dropVehicleLesson(event, date, vehicleId)
}

function dropWeekTimelineLesson(event: DragEvent, date: string, time: string): void {
  event.preventDefault()
  const id = consumeDraggedLessonId(event)
  const item = events.value.find((candidate) => candidate.source_id === id && isFormalLesson(candidate))
  if (!item || item.status !== 'planned' || !buildDateTime(date, time)) return
  openLessonEditor(item, { date, time })
}

function dropWeekTimelineAtPosition(event: DragEvent, date: string): void {
  event.preventDefault()
  event.stopPropagation()
  const canvas = event.currentTarget
  if (!(canvas instanceof HTMLElement)) return

  // Prefer the slot that actually received the native drop. Geometry-based
  // selection remains a fallback for drops on the canvas between slot buttons.
  // Drag events may be retargeted to a capturing ancestor or an overlay.
  // Resolve the actual point under the pointer so the selected slot is the
  // one the operator visibly dropped onto, not the first slot in a nearby row.
  const pointTarget = document.elementFromPoint(event.clientX, event.clientY)
  const hitSlot = pointTarget instanceof Element
    ? pointTarget.closest<HTMLButtonElement>('.day-timeline-slot')
    : null
  const rows = Array.from(canvas.querySelectorAll<HTMLElement>('.day-timeline-row'))
  const targetRow = hitSlot?.closest<HTMLElement>('.day-timeline-row') ?? rows.reduce<HTMLElement | null>((nearest, row) => {
    const distance = Math.abs(row.getBoundingClientRect().top + 15 - event.clientY)
    if (!nearest) return row
    return distance < Math.abs(nearest.getBoundingClientRect().top + 15 - event.clientY) ? row : nearest
  }, null)
  const targetSlot = hitSlot ?? targetRow?.querySelector<HTMLButtonElement>('.day-timeline-slot')
  const time = targetSlot?.dataset.time

  if (!targetSlot || targetSlot.disabled || !time) return
  dropWeekTimelineLesson(event, date, time)
}

function finishLessonDrag(event: DragEvent): void {
  // A drop handler consumes the lesson ID before dragend. Always clear any
  // remaining state so a cancelled or rejected drag cannot leak into the
  // next drag session.
  if (event.type === 'dragend') {
    draggedLessonSourceId.value = null
    weeklyDispatchDropTarget.value = null
  }
}

function lessonStatus(item: CalendarItem): string {
  if (item.status === 'completed') return 'Zakończona'
  if (item.status === 'cancelled') return 'Anulowana'
  return 'Zaplanowana'
}

function dailyPlanStatus(item: CalendarItem): string {
  return ({
    planned: 'Zaplanowana',
    scheduled: 'Zaplanowane',
    booked: 'Zarezerwowana',
    formalized: 'Przekazana do szkolenia',
    completed: 'Zakończona',
    cancelled: 'Anulowana',
  } as Record<string, string>)[item.status] ?? item.status
}

function weekTimelineSlotAtPoint(
  clientX: number,
  clientY: number,
  dayKey: string,
  eventTarget: EventTarget | null = null,
  preferEventTarget = false,
  dayElement: HTMLElement | null = null,
): HTMLButtonElement | null {
  // Resolve within the exact day that owns this pointer sequence. During Vue
  // leave/enter transitions, multiple boards can temporarily contain the same
  // date; a document-wide first-match lookup can select the outgoing day.
  const day = dayElement?.isConnected && dayElement.dataset.dayKey === dayKey
    ? dayElement
    : null
  const canvas = day?.querySelector<HTMLElement>('.week-timeline-canvas')
  const scrollport = day?.querySelector<HTMLElement>('.week-timeline-scroll')
  const scrollRect = scrollport?.getBoundingClientRect()
  // The canvas is taller than its scrollport. A point can be visible inside
  // the clipped scrollport while browser layout reports a canvas rect spanning
  // the entire scrolled content; validate the visible viewport, then hit-test
  // the actual slot button rectangles below.
  if (!day || !canvas || !scrollRect
    || clientX < scrollRect.left || clientX > scrollRect.right
    || clientY < scrollRect.top || clientY > scrollRect.bottom) return null

  // Without pointer capture, pointerup's target is the physical release target.
  // Prefer it to geometric reconstruction, which is ambiguous because timeline
  // row separators have zero height while their slot buttons extend 30px below.
  const physicalTarget = document.elementFromPoint(clientX, clientY)
  // On pointerdown the dispatched target is the element that actually
  // received the press. A transparent event-layer boundary can make the
  // independent elementFromPoint hit-test report an adjacent event card.
  // On release, prefer the physical hit-test so a drag ending over an event
  // card is rejected even if the original target was retargeted.
  const eventElement = eventTarget instanceof Element ? eventTarget : null
  const eventSlot = eventElement?.closest<HTMLButtonElement>('.day-timeline-slot')
  if (preferEventTarget && eventSlot && day.contains(eventSlot) && !eventSlot.disabled) {
    const rect = eventSlot.getBoundingClientRect()
    if (clientX >= rect.left && clientX <= rect.right
      && clientY >= rect.top && clientY <= rect.bottom) return eventSlot
  }
  if (physicalTarget instanceof Element && physicalTarget.closest('.day-timeline-event')) return null
  if (!preferEventTarget && eventSlot && day.contains(eventSlot) && !eventSlot.disabled) {
    const rect = eventSlot.getBoundingClientRect()
    if (clientX >= rect.left && clientX <= rect.right
      && clientY >= rect.top && clientY <= rect.bottom) return eventSlot
  }

  const physicalSlot = physicalTarget instanceof Element
    ? physicalTarget.closest<HTMLButtonElement>('.day-timeline-slot')
    : null
  if (physicalSlot && day.contains(physicalSlot) && !physicalSlot.disabled) return physicalSlot

  // Fallback for browser events whose target is retargeted to a container:
  // resolve against actual slot button rectangles, not zero-height row separators.
  const slots = Array.from(day.querySelectorAll<HTMLButtonElement>('.day-timeline-slot'))
  return slots.find((slot) => {
    if (slot.disabled) return false
    const rect = slot.getBoundingClientRect()
    return clientX >= rect.left && clientX <= rect.right
      && clientY >= rect.top && clientY <= rect.bottom
  }) ?? null
}

function startWeekTimelineRangeAtSlot(
  event: MouseEvent | PointerEvent,
  dayKey: string,
  slot: HTMLButtonElement,
  pointerId: number,
): void {
  if (weekTimelineRangeAnchor.value) return
  // A new input sequence supersedes click suppression left by an earlier drag.
  suppressWeekTimelineSlotClick = false
  if (event.button !== 0 || slot.disabled) return

  const elapsedMinutes = Number(slot.dataset.elapsedMinutes)
  const time = slot.dataset.time
  if (!Number.isFinite(elapsedMinutes) || !time) return

  // The slot button that received the press is the authoritative origin.
  // Avoid re-hit-testing its coordinates: overlapping timeline layers and
  // scrolling can make elementFromPoint disagree with the event target.
  weekTimelineRangeAnchor.value = {
    dayKey,
    dayElement: slot.closest<HTMLElement>('.week-timeline-day') as HTMLElement,
    elapsedMinutes,
    time,
    pointerId,
    lastElapsedMinutes: null,
    lastTime: null,
  }
}

function cancelWeekTimelineRange(): void {
  weekTimelineRangeAnchor.value = null
}

function handleWeekTimelineRangeRelease(event: MouseEvent | PointerEvent, dayKey: string): void {
  const anchor = weekTimelineRangeAnchor.value
  if (!anchor) return

  // Pointer capture can retarget pointerup to the origin button. A matching
  // mouseup listener is a second native-browser completion path for mouse
  // input; whichever event arrives first consumes the anchor, so it cannot
  // open the draft twice.
  // With no pointer capture, pointerup/mouseup exposes the physical
  // release target. Prefer that dispatched slot before consulting the
  // independent hit-test, which can disagree at overlapping event boundaries.
  const releaseSlot = weekTimelineSlotAtPoint(event.clientX, event.clientY, dayKey, event.target, true, anchor.dayElement)
  suppressWeekTimelineSlotClick = !releaseSlot
    || Number(releaseSlot.dataset.elapsedMinutes) !== anchor.elapsedMinutes

  finishWeekTimelineRange(event, dayKey)
}

function startWeekTimelineRangeFromDocument(event: MouseEvent | PointerEvent): void {
  if (event.button !== 0 || weekTimelineRangeAnchor.value) return
  const eventTarget = event.target instanceof Element ? event.target : null
  const physicalTarget = document.elementFromPoint(event.clientX, event.clientY)
  const day = eventTarget?.closest<HTMLElement>('.week-timeline-day')
    ?? (physicalTarget instanceof Element ? physicalTarget.closest<HTMLElement>('.week-timeline-day') : null)
  const dayKey = day?.dataset.dayKey
  if (!day || !dayKey) return
  const slot = weekTimelineSlotAtPoint(event.clientX, event.clientY, dayKey, event.target, true, day)
  if (!slot || !day.contains(slot)) return
  startWeekTimelineRangeAtSlot(event, dayKey, slot, event instanceof PointerEvent ? event.pointerId : -1)
}

function handleWeekTimelineDocumentPointerDown(event: PointerEvent): void {
  startWeekTimelineRangeFromDocument(event)
}

function handleWeekTimelineDocumentMouseDown(event: MouseEvent): void {
  startWeekTimelineRangeFromDocument(event)
}

function rememberWeekTimelineRangeEndpoint(event: MouseEvent | PointerEvent): void {
  const anchor = weekTimelineRangeAnchor.value
  if (!anchor || (event instanceof PointerEvent && anchor.pointerId !== event.pointerId)) return
  const slot = weekTimelineSlotAtPoint(event.clientX, event.clientY, anchor.dayKey, event.target, true, anchor.dayElement)
  if (!slot || slot.disabled) return
  const elapsedMinutes = Number(slot.dataset.elapsedMinutes)
  const time = slot.dataset.time
  if (!Number.isFinite(elapsedMinutes) || !time || elapsedMinutes === anchor.elapsedMinutes) return
  anchor.lastElapsedMinutes = elapsedMinutes
  anchor.lastTime = time
}

function handleWeekTimelineDocumentPointerMove(event: PointerEvent): void {
  rememberWeekTimelineRangeEndpoint(event)
}

function handleWeekTimelineDocumentPointerUp(event: PointerEvent): void {
  const anchor = weekTimelineRangeAnchor.value
  if (!anchor || anchor.pointerId !== event.pointerId) return
  handleWeekTimelineRangeRelease(event, anchor.dayKey)
}

function handleWeekTimelineDocumentMouseUp(event: MouseEvent): void {
  const anchor = weekTimelineRangeAnchor.value
  if (!anchor) return
  handleWeekTimelineRangeRelease(event, anchor.dayKey)
}

function handleWeekTimelineDocumentPointerCancel(event: PointerEvent): void {
  if (weekTimelineRangeAnchor.value?.pointerId === event.pointerId) cancelWeekTimelineRange()
}

function finishWeekTimelineRange(event: MouseEvent | PointerEvent, dayKey: string): void {
  const anchor = weekTimelineRangeAnchor.value
  weekTimelineRangeAnchor.value = null
  const pointerIdMatches = !(event instanceof PointerEvent) || anchor?.pointerId === event.pointerId
  if (!anchor || anchor.dayKey !== dayKey || !pointerIdMatches) return
  // Resolve the release coordinate for mouse, touch and pen alike. Event
  // targets are not a reliable destination after pointer capture or overlay hit-testing.
  // Match the release target resolution used by the document handler.
  // If pointer capture ever retargets the event, the slot geometry check in
  // weekTimelineSlotAtPoint rejects the origin and falls back to elementFromPoint.
  const target = weekTimelineSlotAtPoint(event.clientX, event.clientY, dayKey, event.target, true, anchor.dayElement)
  const releasedElapsedMinutes = target && !target.disabled
    ? Number(target.dataset.elapsedMinutes)
    : null
  const releasedTime = target && !target.disabled ? target.dataset.time : null
  // Some browser input paths retarget pointerup to the pressed slot. That
  // target is valid DOM but not the physical end of the drag; in that case use
  // the last distinct slot observed during pointermove instead of discarding
  // the completed range as a zero-length selection.
  const releaseIsDistinct = releasedElapsedMinutes !== null
    && Number.isFinite(releasedElapsedMinutes)
    && releasedElapsedMinutes !== anchor.elapsedMinutes
  const endElapsedMinutes = releaseIsDistinct ? releasedElapsedMinutes : anchor.lastElapsedMinutes
  const endTime = releaseIsDistinct ? releasedTime : anchor.lastTime
  if (endElapsedMinutes === null || !Number.isFinite(endElapsedMinutes)
    || !endTime || endElapsedMinutes === anchor.elapsedMinutes) return

  const durationMinutes = Math.abs(endElapsedMinutes - anchor.elapsedMinutes)
  if (durationMinutes < 30 || durationMinutes > 240) {
    notice.value = 'Przeciągany zakres musi mieć od 30 minut do 4 godzin.'
    return
  }
  const startTime = endElapsedMinutes < anchor.elapsedMinutes ? endTime : anchor.time
  if (!buildDateTime(dayKey, startTime)) return

  openCreate(dateFromCalendarKey(dayKey))
  form.value.event_type = 'driving_lesson'
  form.value.start_time = startTime
  form.value.duration = String(Math.floor(durationMinutes / 60)).padStart(2, '0')
    + ':' + String(durationMinutes % 60).padStart(2, '0')
  notice.value = 'Wstępnie ustawiono jazdę z zaznaczonego zakresu. Uzupełnij kursanta i zasoby; zapis nastąpi dopiero po potwierdzeniu.'
}

function openWeekTimelineSlot(dayKey: string, tick: { time: string; ambiguous: boolean }): void {
  if (suppressWeekTimelineSlotClick) {
    suppressWeekTimelineSlotClick = false
    return
  }
  if (weekTimelineRangeAnchor.value) return
  if (tick.ambiguous || !buildDateTime(dayKey, tick.time)) return
  openCreate(dateFromCalendarKey(dayKey))
  form.value.start_time = tick.time
}

function openTimelineSlot(tick: { time: string; ambiguous: boolean }): void {
  if (tick.ambiguous) return
  const start = buildDateTime(dateKey(cursor.value), tick.time)
  if (!start) return
  openCreate(cursor.value)
  form.value.start_time = tick.time
}

function openCreate(date?: Date): void {
  editingGeneralEvent.value = null
  const base = date ?? cursor.value
  form.value = {
    ...emptyForm(),
    start_date: dateKey(base),
  }
  customMeetingPlaceMode.value = false
  error.value = ''
  drawerOpen.value = true
}

function openLessonFromFreeWindow(selection: { candidate: { starts_at: string; ends_at: string; timezone: string; instructor_id: string; vehicle_id: string | null; location_id: string | null; duration_minutes: number }; studentId: string }): void {
  const candidate = selection.candidate
  const start = new Date(candidate.starts_at)
  if (!Number.isFinite(start.getTime()) || candidate.timezone !== organizationTimezone.value) {
    error.value = 'Propozycja ma nieprawidłową strefę lub czas. Wyszukaj wolne okna ponownie.'
    return
  }

  const localTime = new Intl.DateTimeFormat('en-GB', {
    timeZone: organizationTimezone.value,
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).format(start)
  const hours = Math.floor(candidate.duration_minutes / 60)
  const minutes = candidate.duration_minutes % 60

  editingGeneralEvent.value = null
  form.value = {
    ...emptyForm(),
    event_type: 'driving_lesson',
    start_date: dateKeyInTimeZone(start, organizationTimezone.value),
    start_time: localTime,
    duration: String(hours).padStart(2, '0') + ':' + String(minutes).padStart(2, '0'),
    student_id: selection.studentId,
    instructor_id: candidate.instructor_id,
    vehicle_id: candidate.vehicle_id ?? '',
    location_id: candidate.location_id ?? '',
  }
  customMeetingPlaceMode.value = false
  error.value = ''
  notice.value = 'Wstępnie uzupełniono formularz z propozycji. Wybierz lub potwierdź kurs i sprawdź podgląd konfliktów. Zapis nastąpi dopiero po ręcznym potwierdzeniu; serwer ponownie zweryfikuje zasoby.'
  freeWindowSearchOpen.value = false
  drawerOpen.value = true
}

function closeDrawer(): void {
  resourcePreflightSequence += 1
  if (resourcePreflightTimer !== null) clearTimeout(resourcePreflightTimer)
  resourcePreflightTimer = null
  drawerOpen.value = false
  editingGeneralEvent.value = null
  customMeetingPlaceMode.value = false
  courseLoadSequence += 1
  studentCourses.value = []
  courseLoading.value = false
  courseLoadError.value = ''
  error.value = ''
}

function setMeetingPlaceMode(custom: boolean): void {
  customMeetingPlaceMode.value = custom
  if (custom) {
    form.value.location_id = ''
  } else {
    form.value.custom_meeting_place = ''
  }
}

async function saveEvent(): Promise<void> {
  error.value = ''
  notice.value = ''

  const start = buildDateTime(form.value.start_date, form.value.start_time)
  const durationMinutes = parseDuration(form.value.duration)
  if (!start || durationMinutes <= 0) {
    error.value = !start
      ? 'Podana godzina nie istnieje lub występuje dwukrotnie w strefie czasowej szkoły. Wybierz jednoznaczny czas lokalny.'
      : 'Podaj poprawny czas trwania.'
    return
  }

  if (form.value.event_type === 'driving_lesson' && (durationMinutes < 15 || durationMinutes > 240)) {
    error.value = 'Czas trwania jazdy musi wynosić od 15 minut do 4 godzin.'
    return
  }

  if (form.value.event_type === 'driving_lesson' && (!form.value.student_id || !form.value.instructor_id)) {
    error.value = 'Formalna jazda wymaga wskazania kursanta i instruktora.'
    return
  }

  if (form.value.event_type === 'driving_lesson' && !form.value.course_enrollment_id) {
    error.value = 'Wybierz aktywny kurs, do którego przypisać jazdę.'
    return
  }

  saving.value = true
  try {
    const endsAt = new Date(start.getTime() + durationMinutes * 60_000)
    const common = {
      name: form.value.name.trim() || null,
      starts_at: start.toISOString(),
      ends_at: endsAt.toISOString(),
      student_id: form.value.student_id || null,
      instructor_id: form.value.instructor_id || null,
      vehicle_id: form.value.vehicle_id || null,
      location_id: customMeetingPlaceMode.value ? null : (form.value.location_id || null),
      custom_meeting_place: customMeetingPlaceMode.value
        ? (form.value.custom_meeting_place.trim() || null)
        : null,
    }

    if (form.value.event_type === 'general_event' && editingGeneralEvent.value) {
      await api<CalendarItem>('/api/v1/calendar/events/' + encodeURIComponent(editingGeneralEvent.value.source_id), {
        method: 'PATCH',
        headers: { 'If-Match': '"v' + editingGeneralEvent.value.version + '"' },
        body: JSON.stringify({ event_type: 'general_event', ...common }),
      })
    } else if (form.value.event_type === 'general_event') {
      await api<CalendarItem>('/api/v1/calendar/events', {
        method: 'POST',
        idempotent: true,
        body: JSON.stringify({ event_type: 'general_event', ...common }),
      })
    } else {
      await api<CalendarItem>('/api/v1/calendar/driving-lessons', {
        method: 'POST',
        idempotent: true,
        body: JSON.stringify({ ...common, course_enrollment_id: form.value.course_enrollment_id }),
      })
    }

    notice.value = form.value.event_type === 'driving_lesson'
      ? 'Jazda została zaplanowana.'
      : editingGeneralEvent.value ? 'Wydarzenie zostało zaktualizowane.' : 'Wydarzenie zostało dodane.'
    closeDrawer()
    await loadEvents()
  } catch (caught: unknown) {
    handleError(caught)
  } finally {
    saving.value = false
  }
}

function emptyForm(): EventForm {
  return {
    event_type: 'general_event',
    name: '',
    start_date: dateKeyInTimeZone(new Date(), organizationTimezone.value),
    start_time: '08:00',
    duration: '01:00',
    student_id: '',
    course_enrollment_id: '',
    instructor_id: '',
    vehicle_id: '',
    location_id: '',
    custom_meeting_place: '',
  }
}


function formatRegistrationNumber(value: string): string {
  const normalized = value.trim().replace(/\s+/g, '')
  return normalized.replace(/^([A-Z]{1,3})(?=\d)/i, '$1 ')
}

function eventLabel(item: CalendarItem): string {
  if (item.name?.trim()) return item.name
  if (item.event_type === 'driving_lesson') return 'Jazda'
  if (item.event_type === 'individual_theory_session') return 'Sesja teorii'
  if (item.event_type === 'group_theory_session') return 'Teoria grupowa'
  if (item.event_type === 'important_date') return 'Ważna data'
  return 'Wydarzenie'
}

function eventMeta(item: CalendarItem): string {
  if (item.all_day) return 'Cały dzień'
  return `${formatEventTime(item.starts_at)}–${formatEventTime(item.ends_at)}`
}

function eventAccessibleLabel(item: CalendarItem): string {
  const type = item.event_type === 'driving_lesson'
    ? 'Jazda'
    : item.event_type === 'individual_theory_session' ? 'Teoria indywidualna'
      : item.event_type === 'group_theory_session' ? 'Teoria grupowa'
      : item.event_type === 'important_date' ? 'Ważna data' : 'Wydarzenie'
  const date = formatCalendarDateKey(eventDateKey(item))
  const time = item.all_day
    ? 'Cały dzień'
    : `${formatEventTime(item.starts_at)}–${formatEventTime(item.ends_at)}`
  const details = eventDetails(item)
  return [type, eventLabel(item), date, time, dailyPlanStatus(item), details]
    .filter(Boolean)
    .join('. ')
}

function localWallClockKey(value: string): string {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: organizationTimezone.value,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(new Date(value))
  return ['year', 'month', 'day', 'hour', 'minute']
    .map(type => parts.find(part => part.type === type)?.value ?? '')
    .join('-')
}

function timeZoneOffsetLabel(value: string): string {
  return new Intl.DateTimeFormat('en-US', {
    timeZone: organizationTimezone.value,
    timeZoneName: 'shortOffset',
  }).formatToParts(new Date(value)).find(part => part.type === 'timeZoneName')?.value ?? ''
}

function formatEventTime(value: string): string {
  const wallClock = localWallClockKey(value)
  const offset = timeZoneOffsetLabel(value)
  const repeated = events.value.some(item =>
    [item.starts_at, item.ends_at].some(candidate =>
      new Date(candidate).getTime() !== new Date(value).getTime()
      && localWallClockKey(candidate) === wallClock
      && timeZoneOffsetLabel(candidate) !== offset,
    ),
  )
  const time = formatTime(value)
  return repeated ? `${time} (${offset})` : time
}

function eventDetails(item: CalendarItem): string {
  const parts = [
    item.student_id ? studentMap.value.get(item.student_id) : null,
    item.instructor_id ? staffMap.value.get(item.instructor_id) : null,
    item.vehicle_id ? vehicleMap.value.get(item.vehicle_id) : null,
    item.location_id ? locationMap.value.get(item.location_id) : null,
    item.custom_meeting_place,
  ].filter((value): value is string => Boolean(value))

  return parts.join(' · ')
}

function typeLabel(type: CalendarEventType): string {
  if (type === 'general_event') return 'Wydarzenia'
  if (type === 'driving_lesson') return 'Jazdy'
  if (type === 'individual_theory_session') return 'Sesje teorii indywidualnej'
  if (type === 'group_theory_session') return 'Sesje teorii grupowej'
  return 'Ważne daty'
}

function typeClass(item: CalendarItem): string {
  if (item.event_type === 'driving_lesson') return 'drive'
  if (item.event_type === 'individual_theory_session' || item.event_type === 'group_theory_session') return 'theory'
  if (item.event_type === 'important_date') return 'important'
  return 'general'
}

function matchesSelection(id: string | null, selected: string[], total: number): boolean {
  if (!referencesLoaded.value || total === 0 || selected.length === total) return true
  if (selected.length === 0) return id === null
  return id !== null && selected.includes(id)
}

function matchesLocation(item: CalendarItem): boolean {
  const total = activeLocations.value.length
  if (!referencesLoaded.value || total === 0 || selectedLocations.value.length === total) return true
  if (selectedLocations.value.length === 0) return item.location_id === null

  if (item.event_type === 'important_date' && item.location_id === null) {
    return true
  }

  return item.location_id !== null && selectedLocations.value.includes(item.location_id)
}

function eventDateKey(item: CalendarItem): string {
  if (item.source_date) return item.source_date
  return dateKeyInTimeZone(new Date(item.starts_at), organizationTimezone.value)
}

function formatTime(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', {
    hour: '2-digit', minute: '2-digit', timeZone: organizationTimezone.value,
  }).format(new Date(value))
}

function formatCalendarDateKey(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', {
    day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'UTC',
  }).format(new Date(`${value}T12:00:00Z`))
}

function formatShortDate(value: Date): string {
  const key = dateKeyInTimeZone(value, organizationTimezone.value)
  return new Intl.DateTimeFormat('pl-PL', {
    day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'UTC',
  }).format(new Date(`${key}T12:00:00Z`))
}

function formatDayNumber(value: Date): string {
  return new Intl.DateTimeFormat('pl-PL', {
    day: 'numeric', timeZone: 'UTC',
  }).format(new Date(`${dateKey(value)}T12:00:00Z`))
}

function buildDateTime(date: string, time: string): Date | null {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date) || !/^\d{2}:\d{2}$/.test(time)) return null
  const candidates = zonedDateTimeCandidates(date, time, organizationTimezone.value)
  return candidates.length === 1 ? new Date(candidates[0]) : null
}

function dateKeyInTimeZone(value: Date, timezone: string): string {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
  }).formatToParts(value)
  const part = (type: string): string => parts.find((item) => item.type === type)?.value ?? ''
  return `${part('year')}-${part('month')}-${part('day')}`
}

function dateFromCalendarKey(value: string): Date {
  const [year, month, day] = value.split('-').map(Number)
  return new Date(Date.UTC(year, month - 1, day, 12))
}

function addCalendarDays(value: string, days: number): string {
  const [year, month, day] = value.split('-').map(Number)
  const date = new Date(Date.UTC(year, month - 1, day + days, 12))
  return [date.getUTCFullYear(), String(date.getUTCMonth() + 1).padStart(2, '0'), String(date.getUTCDate()).padStart(2, '0')].join('-')
}

function zonedDateTimeCandidates(date: string, time: string, timezone: string): number[] {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date)
  const clock = /^(\d{2}):(\d{2})$/.exec(time)
  if (!match || !clock) return []
  const [year, month, day, hour, minute] = [...match.slice(1), ...clock.slice(1)].map(Number)
  if (month < 1 || month > 12 || day < 1 || day > 31 || hour > 23 || minute > 59) return []
  const target = Date.UTC(year, month - 1, day, hour, minute)
  const formatter = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  })
  const offsets = new Set<number>()
  for (const delta of [-36, -12, 0, 12, 36]) {
    const sample = target + delta * 60 * 60_000
    const values = formatter.formatToParts(new Date(sample))
    const part = (type: string): number => Number(values.find((item) => item.type === type)?.value ?? NaN)
    offsets.add(Date.UTC(part('year'), part('month') - 1, part('day'), part('hour'), part('minute')) - sample)
  }
  return [...offsets].map((offset) => target - offset)
    .filter((candidate, index, all) => all.indexOf(candidate) === index)
    .filter((candidate) => {
      const values = formatter.formatToParts(new Date(candidate))
      const actual = (type: string): string => values.find((item) => item.type === type)?.value ?? ''
      return actual('year') === match[1] && actual('month') === match[2] && actual('day') === match[3]
        && actual('hour') === clock[1] && actual('minute') === clock[2]
    })
    .sort((left, right) => left - right)
}

function calendarDayBoundary(date: string, timezone: string): Date {
  for (let minute = 0; minute <= 180; minute++) {
    const clock = `${String(Math.floor(minute / 60)).padStart(2, '0')}:${String(minute % 60).padStart(2, '0')}`
    const candidates = zonedDateTimeCandidates(date, clock, timezone)
    if (candidates.length > 0) return new Date(candidates[0])
  }
  throw new Error(`Cannot resolve local calendar day boundary for ${date} in ${timezone}`)
}

function parseDuration(value: string): number {
  const match = /^(\d{1,2}):(\d{2})$/.exec(value.trim())
  if (!match) return 0

  const hours = Number(match[1])
  const minutes = Number(match[2])
  if (minutes > 59) return 0

  return hours * 60 + minutes
}

function startOfDay(value: Date): Date {
  return dateFromCalendarKey(dateKeyInTimeZone(value, organizationTimezone.value))
}

function addDays(value: Date, days: number): Date {
  const copy = new Date(value)
  copy.setUTCDate(copy.getUTCDate() + days)
  return copy
}

function startOfWeek(value: Date): Date {
  const day = value.getUTCDay() || 7
  return addDays(value, 1 - day)
}

function monthGridStart(value: Date): Date {
  return startOfWeek(dateFromCalendarKey(`${value.getUTCFullYear()}-${String(value.getUTCMonth() + 1).padStart(2, '0')}-01`))
}

function dateKey(value: Date): string {
  const year = value.getUTCFullYear()
  const month = String(value.getUTCMonth() + 1).padStart(2, '0')
  const day = String(value.getUTCDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

function periodRange(value: Date, mode: CalendarView): { start: Date; end: Date } {
  let startDay: Date
  let endDay: Date
  if (mode === 'month') {
    startDay = monthGridStart(value)
    endDay = addDays(startDay, 42)
  } else if (mode === 'week' || mode === 'week-timeline' || mode === 'dispatch' || mode === 'weekly-dispatch' || mode === 'instructors' || mode === 'vehicles' || mode === 'student' || mode === 'unassigned' || mode === 'utilization') {
    startDay = startOfWeek(value)
    endDay = addDays(startDay, 7)
  } else {
    startDay = dateFromCalendarKey(dateKey(value))
    endDay = addDays(startDay, 1)
  }
  return { start: calendarDayBoundary(dateKey(startDay), organizationTimezone.value), end: calendarDayBoundary(dateKey(endDay), organizationTimezone.value) }
}

function handleError(caught: unknown): void {
  if (caught instanceof ApiError) {
    const fieldMessage = Object.values(caught.fields).flat()[0]
    error.value = fieldMessage ?? caught.message
    return
  }

  error.value = 'Nie udało się wykonać operacji.'
}
</script>

<template>
  <main
    class="calendar-workspace"
    tabindex="-1"
    aria-labelledby="calendar-page-title"
    @keydown="handleCalendarKeydown"
  >
    <a
      class="skip-link"
      href="#calendar-results-heading"
    >
      Przejdź do treści kalendarza
    </a>
    <header class="page-header">
      <div>
        <span class="section-kicker">Kalendarz OSK</span>
        <h1
          id="calendar-page-title"
          tabindex="-1"
        >
          Kalendarz
        </h1>
        <p>Jeden harmonogram dla jazd, wydarzeń i ważnych terminów.</p>
      </div>
      <div class="availability-actions">
        <button
          class="button ghost"
          type="button"
          :disabled="loading"
          data-testid="open-daily-plan-print"
          @click="openDailyPlan"
        >
          Plan dnia do druku
        </button>
        <a
          class="button ghost"
          data-testid="download-weekly-dispatch-pdf"
          :href="`/api/v1/calendar/day-plan.pdf?week_start=${encodeURIComponent(weeklyPlanStart())}`"
          :download="`plan-tygodnia-${weeklyPlanStart()}.pdf`"
        >
          Plan tygodnia PDF
        </a>
        <button
          class="button ghost"
          type="button"
          @click="printPlan"
        >
          Drukuj plan
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="subscriptionOpen || !referencesLoaded"
          @click="subscriptionOpen = true"
        >
          Subskrypcje kalendarza
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="exportOpen || !referencesLoaded"
          @click="openExport"
        >
          Eksportuj kalendarz (ICS)
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="availabilityOpen"
          @click="availabilityOpen = true"
        >
          Dostępność i rezerwacje
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="freeWindowSearchOpen || !referencesLoaded"
          data-testid="open-free-window-search"
          @click="freeWindowSearchOpen = true"
        >
          Znajdź wolne okna jazd
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="bulkRescheduleEligibleCount < 2 || bulkRescheduleOpen || loading || !referencesLoaded"
          data-testid="open-bulk-reschedule"
          @click="dispatchBulkSelectionScope = null; rememberCalendarModalTrigger($event); bulkRescheduleOpen = true"
        >
          Zbiorczo przeplanuj jazdy ({{ bulkRescheduleEligibleCount }})
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="bulkRescheduleEligibleCount < 2 || bulkReassignOpen || loading || !referencesLoaded"
          data-testid="open-bulk-resource-reassign"
          @click="dispatchBulkSelectionScope = null; rememberCalendarModalTrigger($event); bulkReassignOpen = true"
        >
          Zbiorczo zmień instruktora / pojazd / lokalizację
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="bulkRescheduleEligibleCount < 2 || bulkCancelOpen || loading || !referencesLoaded"
          data-testid="open-bulk-cancel"
          @click="dispatchBulkSelectionScope = null; rememberCalendarModalTrigger($event); bulkCancelOpen = true"
        >
          Zbiorczo anuluj jazdy ({{ bulkRescheduleEligibleCount }})
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="dayCopyOpen || !referencesLoaded || loading"
          data-testid="open-calendar-day-copy"
          @click="rememberCalendarModalTrigger($event); dayCopyOpen = true"
        >
          Kopiuj dzień instruktora
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="instructorMonthCopyOpen || !referencesLoaded || loading"
          data-testid="open-calendar-instructor-month-copy"
          @click="rememberCalendarModalTrigger($event); instructorMonthCopyOpen = true"
        >
          Kopiuj miesiąc instruktora
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="vehicleMonthCopyOpen || !referencesLoaded || loading"
          data-testid="open-calendar-vehicle-month-copy"
          @click="rememberCalendarModalTrigger($event); vehicleMonthCopyOpen = true"
        >
          Kopiuj miesiąc pojazdu
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="instructorWeekCopyOpen || !referencesLoaded || loading"
          data-testid="open-calendar-instructor-week-copy"
          @click="rememberCalendarModalTrigger($event); instructorWeekCopyOpen = true"
        >
          Kopiuj tydzień instruktora
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="vehicleWeekCopyOpen || !referencesLoaded || loading"
          data-testid="open-calendar-vehicle-week-copy"
          @click="rememberCalendarModalTrigger($event); vehicleWeekCopyOpen = true"
        >
          Kopiuj tydzień pojazdu
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="vehicleDayCopyOpen || !referencesLoaded || loading"
          data-testid="open-calendar-vehicle-day-copy"
          @click="rememberCalendarModalTrigger($event); vehicleDayCopyOpen = true"
        >
          Kopiuj dzień pojazdu
        </button>
        <button
          class="button ghost"
          type="button"
          :disabled="weeklyDispatchCopyOpen || !referencesLoaded || loading"
          data-testid="open-calendar-weekly-dispatch-copy"
          @click="rememberCalendarModalTrigger($event); weeklyDispatchCopyOpen = true"
        >
          Kopiuj tydzień całego OSK
        </button>
        <button
          class="button primary"
          type="button"
          @click="openCreate()"
        >
          Dodaj wydarzenie
        </button>
      </div>
    </header>

    <div
      v-if="error"
      class="flash error calendar-reference-error"
      role="alert"
      data-testid="calendar-load-error"
    >
      <span>{{ error }}</span>
      <button
        class="button ghost"
        type="button"
        :disabled="loading"
        @click="loadEvents"
      >
        {{ loading ? 'Ponawianie…' : 'Ponów ładowanie kalendarza' }}
      </button>
    </div>
    <p
      v-if="notice && !drawerOpen"
      class="flash success"
      role="status"
    >
      {{ notice }}
    </p>
    <div
      v-if="referencesError"
      class="flash error calendar-reference-error"
      role="alert"
    >
      <span>{{ referencesError }}</span>
      <button
        class="button ghost"
        type="button"
        :disabled="referencesLoading"
        @click="loadReferences"
      >
        {{ referencesLoading ? 'Ponawianie…' : 'Ponów ładowanie danych' }}
      </button>
    </div>

    <FreeDrivingWindowSearchPanel
      v-if="freeWindowSearchOpen"
      :timezone="organizationTimezone"
      :instructors="activeInstructors"
      :vehicles="activeVehicles"
      :locations="activeLocations"
      :students="activeStudents"
      @close="freeWindowSearchOpen = false"
      @select="openLessonFromFreeWindow"
    />
    <LearnerBookingRequestPanel :organization-timezone="organizationTimezone" />
    <CalendarWaitlistPanel :organization-timezone="organizationTimezone" />
    <CalendarDayCopyPanel
      v-if="dayCopyOpen"
      :organization-timezone="organizationTimezone"
      :instructors="staff"
      :students="students"
      @close="closeWorkspacePanel('day-copy')"
      @saved="loadEvents"
    />
    <CalendarInstructorMonthCopyPanel
      v-if="instructorMonthCopyOpen"
      :organization-timezone="organizationTimezone"
      :instructors="staff"
      :students="students"
      :vehicles="vehicles"
      @close="closeWorkspacePanel('instructor-month-copy')"
      @saved="loadEvents"
    />
    <CalendarVehicleMonthCopyPanel
      v-if="vehicleMonthCopyOpen"
      :organization-timezone="organizationTimezone"
      :vehicles="vehicles"
      :students="students"
      :instructors="staff"
      @close="closeWorkspacePanel('vehicle-month-copy')"
      @saved="loadEvents"
    />
    <CalendarWeeklyDispatchCopyPanel
      v-if="weeklyDispatchCopyOpen"
      :organization-timezone="organizationTimezone"
      :instructors="staff"
      :students="students"
      :vehicles="vehicles"
      @close="closeWorkspacePanel('weekly-dispatch-copy')"
      @saved="loadEvents"
    />
    <CalendarInstructorWeekCopyPanel
      v-if="instructorWeekCopyOpen"
      :organization-timezone="organizationTimezone"
      :instructors="staff"
      :students="students"
      :vehicles="vehicles"
      @close="closeWorkspacePanel('instructor-week-copy')"
      @saved="loadEvents"
    />
    <CalendarVehicleWeekCopyPanel
      v-if="vehicleWeekCopyOpen"
      :organization-timezone="organizationTimezone"
      :vehicles="vehicles"
      :students="students"
      :instructors="staff"
      @close="closeWorkspacePanel('vehicle-week-copy')"
      @saved="loadEvents"
    />
    <CalendarVehicleDayCopyPanel
      v-if="vehicleDayCopyOpen"
      :organization-timezone="organizationTimezone"
      :vehicles="vehicles"
      :instructors="staff"
      :students="students"
      @close="closeWorkspacePanel('vehicle-day-copy')"
      @saved="loadEvents"
    />

    <section
      v-if="exportOpen"
      class="calendar-card"
      data-testid="calendar-export"
    >
      <h2>Eksport kalendarza</h2>
      <p>Plik zawiera jazdy i wydarzenia, bez nazwisk kursantów i adresów. Import nie zapewnia automatycznej synchronizacji.</p>
      <form @submit.prevent="downloadCalendar">
        <fieldset :disabled="exportBusy">
          <label>
            Eksport od
            <input
              v-model="exportFrom"
              type="date"
              required
            >
          </label>
          <label>
            Eksport do (włącznie)
            <input
              v-model="exportTo"
              type="date"
              required
            >
          </label>
          <label>
            Pracownik eksportu
            <select v-model="exportStaff">
              <option value="">
                Wszystkie dostępne wydarzenia
              </option>
              <option
                v-for="item in activeStaff"
                :key="item.id"
                :value="item.id"
              >
                {{ item.first_name }} {{ item.last_name }}
              </option>
            </select>
          </label>
          <button
            class="button primary"
            type="submit"
          >
            Pobierz plik ICS
          </button>
          <button
            class="button ghost"
            type="button"
            @click="exportOpen = false"
          >
            Anuluj eksport
          </button>
        </fieldset>
        <p
          v-if="exportError"
          role="alert"
        >
          {{ exportError }}
        </p>
      </form>
    </section>

    <CalendarSubscriptionPanel
      v-if="subscriptionOpen"
      :staff="activeStaff"
      @close="subscriptionOpen = false"
    />

    <AvailabilityPanel
      v-if="availabilityOpen"
      :initial-month="dateKey(cursor).slice(0, 7)"
      :organization-timezone="organizationTimezone"
      :initial-instructor-id="availabilityInstructorId"
      :initial-section="availabilitySection"
      @changed="loadEvents"
      @close="availabilityOpen = false"
    />

    <div
      class="calendar-layout"
      :class="{ 'calendar-layout--single': view === 'utilization' }"
    >
      <aside
        v-if="view !== 'utilization'"
        class="calendar-sidebar"
        aria-label="Filtry kalendarza"
      >
        <section class="filter-section">
          <h2>Rodzaje</h2>
          <label
            v-for="type in (['general_event', 'driving_lesson', 'individual_theory_session', 'group_theory_session', 'important_date'] as CalendarEventType[])"
            :key="type"
            class="check-row"
          >
            <input
              type="checkbox"
              :checked="selectedTypes.includes(type)"
              @change="toggleType(type)"
            >
            <span
              class="filter-dot"
              :class="type === 'driving_lesson' ? 'drive' : type === 'individual_theory_session' || type === 'group_theory_session' ? 'theory' : type === 'important_date' ? 'important' : 'general'"
            />
            <span>{{ typeLabel(type) }}</span>
          </label>
        </section>

        <section
          class="filter-section calendar-event-legend"
          aria-label="Legenda kolorów wpisów kalendarza"
          data-testid="calendar-event-legend"
        >
          <h2>Legenda wpisów</h2>
          <ul>
            <li>
              <span
                class="filter-dot general"
                aria-hidden="true"
              />
              Wydarzenie ogólne
            </li>
            <li>
              <span
                class="filter-dot drive"
                aria-hidden="true"
              />
              Jazda praktyczna
            </li>
            <li>
              <span
                class="filter-dot theory"
                aria-hidden="true"
              />
              Sesja teorii indywidualnej
            </li>
            <li>
              <span
                class="filter-dot theory"
                aria-hidden="true"
              />
              Sesja teorii grupowej
            </li>
            <li>
              <span
                class="filter-dot important"
                aria-hidden="true"
              />
              Ważna data
            </li>
          </ul>
          <small>Kolor określa rodzaj wpisu, nie jego status ani dostępność zasobu.</small>
        </section>

        <section class="filter-section">
          <div class="filter-heading">
            <h2>Pracownicy</h2>
            <a href="/pracownicy">Dodaj</a>
          </div>
          <div class="select-actions">
            <button
              type="button"
              @click="selectAll('staff')"
            >
              Zaznacz wszystko
            </button>
            <button
              type="button"
              @click="clearAll('staff')"
            >
              Wyczyść
            </button>
          </div>
          <label
            v-for="item in activeStaff"
            :key="item.id"
            class="check-row resource"
          >
            <input
              type="checkbox"
              :checked="selectedStaff.includes(item.id)"
              @change="toggleSelection('staff', item.id)"
            >
            <span>{{ item.first_name }} {{ item.last_name }}</span>
            <span
              v-if="staffDocumentWarnings(item).length"
              class="resource-warning-indicator"
              :class="resourceWarningClass(staffDocumentWarnings(item))"
              :title="resourceWarningTitle(staffDocumentWarnings(item))"
              :aria-label="resourceWarningTitle(staffDocumentWarnings(item))"
              data-testid="staff-document-warning-indicator"
            >!</span>
          </label>
          <p
            v-if="activeStaff.length === 0"
            class="empty-filter"
          >
            Brak dostępnych pracowników.
          </p>
        </section>

        <section class="filter-section">
          <div class="filter-heading">
            <h2>Pojazdy</h2>
            <a href="/pojazdy">Dodaj</a>
          </div>
          <div class="select-actions">
            <button
              type="button"
              @click="selectAll('vehicles')"
            >
              Zaznacz wszystko
            </button>
            <button
              type="button"
              @click="clearAll('vehicles')"
            >
              Wyczyść
            </button>
          </div>
          <label
            v-for="item in activeVehicles"
            :key="item.id"
            class="check-row resource"
          >
            <input
              type="checkbox"
              :checked="selectedVehicles.includes(item.id)"
              @change="toggleSelection('vehicles', item.id)"
            >
            <span>{{ item.make }} {{ item.model }}</span>
            <small>{{ item.registration_number }}</small>
            <span
              v-if="vehicleDocumentWarnings(item).length"
              class="resource-warning-indicator"
              :class="resourceWarningClass(vehicleDocumentWarnings(item))"
              :title="resourceWarningTitle(vehicleDocumentWarnings(item))"
              :aria-label="resourceWarningTitle(vehicleDocumentWarnings(item))"
              data-testid="vehicle-document-warning-indicator"
            >!</span>
          </label>
          <p
            v-if="activeVehicles.length === 0"
            class="empty-filter"
          >
            Brak dostępnych pojazdów.
          </p>
        </section>

        <section
          class="filter-section resource-document-legend"
          aria-label="Legenda ważności dokumentów zasobów"
          data-testid="resource-document-legend"
        >
          <h2>Ważność dokumentów</h2>
          <p>Ostrzeżenia wynikają z dat zapisanych przy pracowniku lub pojeździe i są liczone według daty lokalnej OSK.</p>
          <ul>
            <li><span class="resource-warning-indicator expired">!</span> Dokument wygasł</li>
            <li><span class="resource-warning-indicator expiring">!</span> Dokument wygasa w ciągu 30 dni</li>
            <li><span class="resource-warning-indicator unknown">!</span> Nieprawidłowa data źródłowa</li>
          </ul>
          <small>To informacja dla biura. Ostateczna walidacja możliwości zapisania jazdy pozostaje po stronie serwera.</small>
        </section>

        <section class="filter-section">
          <div class="filter-heading">
            <h2>Lokalizacje</h2>
            <a href="/lokalizacje">Dodaj</a>
          </div>
          <div class="select-actions">
            <button
              type="button"
              @click="selectAll('locations')"
            >
              Zaznacz wszystko
            </button>
            <button
              type="button"
              @click="clearAll('locations')"
            >
              Wyczyść
            </button>
          </div>
          <label
            v-for="item in activeLocations"
            :key="item.id"
            class="check-row resource"
          >
            <input
              type="checkbox"
              :checked="selectedLocations.includes(item.id)"
              @change="toggleSelection('locations', item.id)"
            >
            <span>{{ item.name }}</span>
            <small>{{ item.street_and_number }}, {{ item.city_name }}</small>
          </label>
          <p
            v-if="activeLocations.length === 0"
            class="empty-filter"
          >
            Brak dostępnych lokalizacji.
          </p>
        </section>
      </aside>

      <section
        class="calendar-card"
        :aria-busy="loading"
        aria-labelledby="calendar-results-heading"
        data-testid="calendar-card"
      >
        <div class="calendar-toolbar">
          <label
            v-if="view !== 'utilization'"
            class="calendar-student-filter"
          >
            Kursant
            <select
              v-model="studentFilter"
              data-testid="calendar-student-filter"
            >
              <option value="">Wszyscy kursanci</option>
              <option
                v-for="item in activeStudents"
                :key="item.id"
                :value="item.id"
              >
                {{ item.first_name }} {{ item.last_name }}
              </option>
            </select>
          </label>
          <label
            v-if="view !== 'utilization'"
            class="calendar-search"
          >
            Szukaj kursanta / zasobu
            <input
              v-model="eventSearch"
              type="search"
              placeholder="Nazwisko, instruktor, pojazd…"
              data-testid="calendar-search"
            >
          </label>
          <label
            v-if="view !== 'utilization'"
            class="calendar-status-filter"
          >
            Status
            <select
              v-model="statusFilter"
              data-testid="calendar-status-filter"
            >
              <option value="all">Wszystkie</option><option value="planned">Zaplanowane</option><option value="completed">Zakończone</option><option value="cancelled">Anulowane</option>
            </select>
          </label>
          <button
            v-if="view !== 'utilization' && hasCustomCalendarFilters"
            class="button secondary"
            type="button"
            data-testid="calendar-clear-filters"
            @click="clearCalendarFilters"
          >
            Wyczyść wszystkie filtry
          </button>
          <label
            v-if="view !== 'utilization'"
            class="calendar-date-jump"
          >
            Przejdź do daty
            <input
              v-model="dateJump"
              type="date"
              aria-label="Przejdź do daty"
              data-testid="calendar-date-jump"
            >
          </label>
          <button
            v-if="view !== 'utilization'"
            class="button secondary calendar-date-jump-button"
            type="button"
            data-testid="calendar-date-jump-submit"
            :disabled="!dateJump"
            @click="jumpToDate"
          >
            Przejdź
          </button>
          <div
            v-if="view !== 'utilization'"
            class="period-nav"
          >
            <button
              type="button"
              aria-label="Poprzedni okres"
              @click="navigate(-1)"
            >
              ‹
            </button>
            <button
              type="button"
              @click="goToday"
            >
              Dzisiaj
            </button>
            <button
              type="button"
              aria-label="Następny okres"
              @click="navigate(1)"
            >
              ›
            </button>
          </div>

          <h2
            v-if="view !== 'utilization'"
            id="calendar-results-heading"
            class="period-label"
            tabindex="-1"
            aria-live="polite"
          >
            {{ periodLabel }}
          </h2>

          <div
            class="view-switch"
            role="group"
            aria-label="Widok kalendarza"
          >
            <button
              type="button"
              :class="{ active: view === 'month' }"
              :aria-pressed="view === 'month'"
              @click="switchView('month')"
            >
              Miesiąc
            </button>
            <button
              type="button"
              :class="{ active: view === 'week' }"
              :aria-pressed="view === 'week'"
              @click="switchView('week')"
            >
              Tydzień
            </button>
            <button
              type="button"
              data-testid="calendar-week-timeline-button"
              aria-label="Oś tygodnia"
              :class="{ active: view === 'week-timeline' }"
              :aria-pressed="view === 'week-timeline'"
              @click="switchView('week-timeline')"
            >
              Tydzień · oś
            </button>
            <button
              type="button"
              :class="{ active: view === 'day' }"
              :aria-pressed="view === 'day'"
              @click="switchView('day')"
            >
              Dzień
            </button>
            <button
              type="button"
              data-testid="calendar-dispatch-view-button"
              :class="{ active: view === 'dispatch' }"
              :aria-pressed="view === 'dispatch'"
              @click="switchView('dispatch')"
            >
              Dyspozytornia dnia
            </button>
            <button
              type="button"
              data-testid="calendar-weekly-dispatch-view-button"
              :class="{ active: view === 'weekly-dispatch' }"
              :aria-pressed="view === 'weekly-dispatch'"
              @click="switchView('weekly-dispatch')"
            >
              Dyspozytornia tygodnia
            </button>
            <button
              type="button"
              :class="{ active: view === 'instructors' }"
              :aria-pressed="view === 'instructors'"
              @click="switchView('instructors')"
            >
              Instruktorzy
            </button>
            <button
              type="button"
              data-testid="calendar-vehicle-view-button"
              :class="{ active: view === 'vehicles' }"
              :aria-pressed="view === 'vehicles'"
              @click="switchView('vehicles')"
            >
              Pojazdy
            </button>
            <button
              type="button"
              data-testid="calendar-unassigned-view-button"
              :class="{ active: view === 'unassigned' }"
              :aria-pressed="view === 'unassigned'"
              @click="switchView('unassigned')"
            >
              Do przydzielenia ({{ unassignedLessonCount }})
            </button>
            <button
              v-if="resourceUtilizationVisible"
              data-testid="calendar-resource-utilization-view-button"
              :class="{ active: view === 'utilization' }"
              :aria-pressed="view === 'utilization'"
              @click="switchView('utilization')"
            >
              Obłożenie zasobów
            </button>
            <button
              v-if="worktimeVisible"
              type="button"
              data-testid="calendar-worktime-view-button"
              :class="{ active: view === 'worktime' }"
              :aria-pressed="view === 'worktime'"
              @click="switchView('worktime')"
            >
              Czas pracy
            </button>
            <button
              type="button"
              data-testid="calendar-student-view-button"
              :class="{ active: view === 'student' }"
              :aria-pressed="view === 'student'"
              @click="switchView('student')"
            >
              Kursant
            </button>
          </div>
        </div>

        <div
          v-if="loading"
          class="calendar-state"
          role="status"
          aria-live="polite"
        >
          Ładowanie kalendarza…
        </div>
        <div
          v-if="!loading && view !== 'worktime' && view !== 'utilization' && eventsLoaded && !error && filteredEvents.length === 0"
          class="calendar-state calendar-empty"
          role="status"
          data-testid="calendar-empty-state"
        >
          <strong>Brak wydarzeń w tym okresie</strong>
          <p>Wybierz inny zakres, zmień filtry albo dodaj nowe wydarzenie.</p>
          <button
            class="button primary"
            type="button"
            @click="openCreate()"
          >
            Dodaj wydarzenie
          </button>
        </div>

        <CalendarResourceUtilizationPanel
          v-if="!loading && !error && view === 'utilization'"
          :organization-timezone="organizationTimezone"
          :locations="activeLocations"
        />
        <CalendarWorktimePanel v-if="!loading && !error && worktimeVisible && view === 'worktime'" />

        <template v-if="!loading && !error && view === 'month'">
          <div class="weekday-row">
            <span
              v-for="label in WEEKDAY_LABELS"
              :key="label"
            >{{ label }}</span>
          </div>
          <div
            class="mobile-month-agenda"
            data-testid="mobile-month-agenda"
          >
            <section
              v-for="day in mobileMonthDays"
              :key="day.key"
              class="mobile-agenda-day"
            >
              <header>
                <strong>{{ day.key }}</strong>
                <button
                  type="button"
                  @click="openCreate(day.date)"
                >
                  ＋ Dodaj
                </button>
              </header>
              <button
                v-for="item in day.items"
                :key="`${item.source_kind}-${item.source_id}`"
                type="button"
                class="mobile-agenda-item"
                :aria-label="eventAccessibleLabel(item)"
                @click="openLesson(item)"
              >
                <span>{{ eventMeta(item) }}</span>
                <strong>{{ eventLabel(item) }}</strong>
                <small>{{ eventDetails(item) }}</small>
              </button>
            </section>
          </div>
          <div class="month-grid">
            <div
              v-for="day in monthDays"
              :key="day.key"
              class="month-day"
              :class="{ muted: !day.currentMonth, today: day.today }"
              @dblclick="openCreate(day.date)"
            >
              <button
                class="day-number"
                type="button"
                :aria-label="'Dodaj wpis: ' + day.key"
                @click="openCreate(day.date)"
                @dblclick.stop
              >
                {{ formatDayNumber(day.date) }}
              </button>
              <template
                v-for="item in day.items.slice(0, 4)"
                :key="`${item.source_kind}-${item.source_id}`"
              >
                <button
                  v-if="item.event_type === 'general_event' || isFormalLesson(item) || isIndividualTheorySession(item)"
                  class="calendar-chip lesson-trigger"
                  :class="typeClass(item)"
                  :title="eventDetails(item)"
                  :aria-label="eventAccessibleLabel(item)"
                  type="button"
                  @click.stop="openLesson(item)"
                  @dblclick.stop
                >
                  <b>{{ eventMeta(item) }}</b>
                  {{ eventLabel(item) }} · {{ lessonStatus(item) }}
                </button>
                <span
                  v-else
                  class="calendar-chip"
                  :class="typeClass(item)"
                  :title="eventDetails(item)"
                >
                  <b>{{ eventMeta(item) }}</b>
                  {{ eventLabel(item) }}
                </span>
              </template>
              <span
                v-if="day.items.length > 4"
                class="more-items"
              >+{{ day.items.length - 4 }} więcej</span>
            </div>
          </div>
        </template>

        <div
          v-else-if="view === 'week-timeline'"
          class="week-timeline-board"
          data-testid="calendar-week-timeline"
        >
          <section
            v-for="(day, index) in weekTimelineDays"
            :key="day.key"
            class="week-timeline-day"
            :class="{ today: day.today }"
            :data-day-key="day.key"
          >
            <header class="week-timeline-day-heading">
              <button
                type="button"
                @click="openCreate(day.date)"
              >
                <span>{{ WEEKDAY_LABELS[index] }}</span>
                <strong>{{ formatDayNumber(day.date) }}</strong>
              </button>
              <small>{{ Math.round(day.timeline.durationMinutes / 60) }} h</small>
            </header>
            <div
              v-if="day.timeline.allDay.length"
              class="week-timeline-all-day"
              aria-label="Wpisy całodniowe"
            >
              <span
                v-for="item in day.timeline.allDay"
                :key="item.id"
                :class="typeClass(item)"
              >{{ eventLabel(item) }}</span>
            </div>
            <div class="week-timeline-scroll">
              <div
                class="week-timeline-canvas"
                :style="{ height: day.canvasHeight + 'px' }"
                @dragover.capture.prevent="allowLessonDrop"
                @drop.capture="dropWeekTimelineAtPosition($event, day.key)"
              >
                <div
                  v-for="tick in day.timeline.ticks"
                  :key="tick.key"
                  class="day-timeline-row"
                  :style="{ top: (tick.elapsedMinutes / day.timeline.durationMinutes * 100) + '%' }"
                >
                  <span class="day-timeline-time">{{ tick.label }}</span>
                  <button
                    class="day-timeline-slot"
                    type="button"
                    :data-time="tick.time"
                    :data-elapsed-minutes="tick.elapsedMinutes"
                    :disabled="tick.ambiguous"
                    :aria-label="tick.ambiguous ? 'Godzina niejednoznaczna: ' + tick.label : 'Dodaj wpis od ' + tick.label"
                    :title="tick.ambiguous ? 'Wybierz inną godzinę — ta godzina występuje dwukrotnie.' : 'Dodaj wpis od ' + tick.label + ' lub upuść tu jazdę, aby ją przenieść'"
                    @click="openWeekTimelineSlot(day.key, tick)"
                    @dragenter.prevent="allowLessonDrop"
                    @dragover.capture.prevent="allowLessonDrop"
                  />
                </div>
                <div class="day-timeline-events">
                  <article
                    v-for="position in day.timeline.timed"
                    :key="position.event.id"
                    class="day-timeline-event"
                    :class="typeClass(position.event)"
                    :aria-label="eventAccessibleLabel(position.event)"
                    :style="{
                      top: position.top + '%',
                      height: position.height + '%',
                      left: position.left + '%',
                      width: position.width + '%',
                    }"
                  >
                    <button
                      class="day-timeline-event-trigger"
                      :aria-label="eventAccessibleLabel(position.event)"
                      type="button"
                      :draggable="isFormalLesson(position.event) && position.event.status === 'planned'"
                      @dragstart="startLessonDrag($event, position.event)"
                      @dragend="finishLessonDrag($event)"
                      @click="position.event.event_type === 'general_event' || isFormalLesson(position.event) || isIndividualTheorySession(position.event) ? openLesson(position.event) : openCreate(day.date)"
                    >
                      <strong>{{ eventLabel(position.event) }}</strong>
                      <span>{{ position.startLabel }}–{{ position.endLabel }}</span>
                      <small>{{ eventDetails(position.event) }}</small>
                    </button>
                    <button
                      v-if="position.event.event_type === 'general_event' || isFormalLesson(position.event) || isIndividualTheorySession(position.event)"
                      class="lesson-action"
                      type="button"
                      :aria-label="(position.event.event_type === 'general_event' ? 'Szczegóły wydarzenia: ' : 'Szczegóły jazdy: ') + eventAccessibleLabel(position.event)"
                      @click="openLesson(position.event)"
                    >
                      Szczegóły jazdy
                    </button>
                  </article>
                </div>
              </div>
            </div>
            <p
              v-if="day.timeline.timed.length === 0 && day.timeline.allDay.length === 0"
              class="week-timeline-empty"
            >
              Brak wpisów
            </p>
          </section>
        </div>

        <div
          v-else-if="view === 'week'"
          class="week-grid"
        >
          <section
            v-for="(day, index) in weekDays"
            :key="day.key"
            class="week-day"
            :class="{ today: day.today }"
          >
            <button
              class="week-day-heading"
              type="button"
              @click="openCreate(day.date)"
            >
              <span>{{ WEEKDAY_LABELS[index] }}</span>
              <strong>{{ formatDayNumber(day.date) }}</strong>
            </button>
            <article
              v-for="item in day.items"
              :key="`${item.source_kind}-${item.source_id}`"
              class="agenda-item"
              :class="typeClass(item)"
              :aria-label="eventAccessibleLabel(item)"
            >
              <small>{{ eventMeta(item) }}</small>
              <strong>{{ eventLabel(item) }}</strong>
              <span>{{ eventDetails(item) }}</span>
              <button
                v-if="isFormalLesson(item) || isIndividualTheorySession(item)"
                class="lesson-action"
                type="button"
                @click="openLesson(item)"
              >
                {{ item.event_type === 'general_event' ? 'Szczegóły wydarzenia' : 'Szczegóły jazdy' }} · {{ lessonStatus(item) }}
              </button>
            </article>
            <p
              v-if="day.items.length === 0"
              class="empty-day"
            >
              Brak wpisów
            </p>
          </section>
        </div>


        <section
          v-else-if="view === 'dispatch'"
          class="calendar-dispatch-board"
          data-testid="calendar-dispatch-board"
          aria-label="Dyspozytornia dnia"
        >
          <p
            class="dispatch-drag-hint"
            role="note"
          >
            Przeciągnij zaplanowaną jazdę na instruktora lub pojazd, aby przygotować zmianę. Możesz też użyć przycisku „Edytuj / przypisz”; zapis zawsze wymaga potwierdzenia.
          </p>
          <header
            class="dispatch-summary"
            role="group"
            aria-label="Podsumowanie dyspozytorni"
            aria-live="polite"
            aria-atomic="true"
          >
            <div>
              <strong>{{ dispatchSummary.total }}</strong>
              <span>Jazdy tego dnia</span>
            </div>
            <div>
              <strong>{{ dispatchSummary.fullyAssigned }}</strong>
              <span>Kompletnie przydzielone</span>
            </div>
            <div>
              <strong>{{ dispatchSummary.missingInstructor }}</strong>
              <span>Bez instruktora</span>
            </div>
            <div>
              <strong>{{ dispatchSummary.missingVehicle }}</strong>
              <span>Bez pojazdu</span>
            </div>
          </header>
          <section
            class="dispatch-bulk-completion"
            data-testid="dispatch-bulk-completion"
            aria-labelledby="dispatch-bulk-completion-heading"
          >
            <header>
              <h3 id="dispatch-bulk-completion-heading">
                Zakończ wiele jazd
              </h3>
              <span>{{ dispatchPlannedLessons.length }} zaplanowanych jazd</span>
            </header>
            <p>Wybierz od 2 do 20 jazd i jawnie potwierdź obecność lub nieobecność kursanta dla każdej z nich. Tylko obecność nalicza godziny szkolenia.</p>
            <div
              v-if="dispatchPlannedLessons.length"
              class="dispatch-bulk-completion-list"
            >
              <div
                v-for="item in dispatchPlannedLessons"
                :key="'bulk-complete-' + item.source_id"
                class="dispatch-bulk-completion-row"
                data-testid="dispatch-bulk-completion-row"
                :data-lesson-id="item.source_id"
              >
                <label>
                  <input
                    v-model="bulkCompletionSelection"
                    type="checkbox"
                    :value="item.source_id"
                    :disabled="bulkCompletionBusy || (!bulkCompletionSelection.includes(item.source_id) && bulkCompletionSelection.length >= 20)"
                  >
                  <span>{{ eventMeta(item) }} · {{ eventLabel(item) }} <small>{{ eventDetails(item) }}</small></span>
                </label>
                <label>
                  Obecność
                  <select
                    v-model="bulkCompletionAttendance[item.source_id]"
                    :aria-label="'Obecność dla jazdy: ' + eventLabel(item)"
                    :disabled="bulkCompletionBusy || !bulkCompletionSelection.includes(item.source_id)"
                  >
                    <option value="">Wybierz</option>
                    <option value="present">Obecny</option>
                    <option value="absent">Nieobecny</option>
                  </select>
                </label>
              </div>
            </div>
            <p
              v-else
              class="dispatch-bulk-completion-empty"
              role="status"
            >
              Brak zaplanowanych jazd do zakończenia w tym dniu.
            </p>
            <div class="dispatch-bulk-completion-actions">
              <div
                class="dispatch-bulk-selected-actions"
                role="group"
                aria-label="Operacje na zaznaczonych jazdach"
              >
                <span>Operacje na zaznaczonych jazdach ({{ bulkCompletionSelection.length }}/20)</span>
                <button
                  type="button"
                  data-testid="dispatch-bulk-reassign"
                  :disabled="bulkCompletionSelection.length < 2 || bulkCompletionSelection.length > 20 || bulkReassignOpen"
                  @click="openDispatchBulkPanel('bulk-reassign', $event)"
                >
                  Zmień zasoby
                </button>
                <button
                  type="button"
                  data-testid="dispatch-bulk-reschedule"
                  :disabled="bulkCompletionSelection.length < 2 || bulkCompletionSelection.length > 20 || bulkRescheduleOpen"
                  @click="openDispatchBulkPanel('bulk-reschedule', $event)"
                >
                  Przeplanuj
                </button>
                <button
                  type="button"
                  data-testid="dispatch-bulk-cancel"
                  :disabled="bulkCompletionSelection.length < 2 || bulkCompletionSelection.length > 20 || bulkCancelOpen"
                  @click="openDispatchBulkPanel('bulk-cancel', $event)"
                >
                  Anuluj wybrane
                </button>
              </div>
              <span aria-live="polite">Zaznaczono {{ selectedBulkCompletionLessons.length }} / 20</span>
              <button
                type="button"
                class="dispatch-edit"
                :disabled="!canConfirmBulkCompletion || bulkCompletionBusy"
                @click="bulkCompletionConfirmOpen = true"
              >
                Sprawdź i potwierdź zakończenie
              </button>
              <div
                v-if="bulkCompletionConfirmOpen"
                class="dispatch-bulk-completion-confirm"
                role="group"
                aria-label="Potwierdzenie zbiorczego zakończenia jazd"
              >
                <p>Potwierdzasz zakończenie {{ selectedBulkCompletionLessons.length }} jazd. Zapis obejmie obecność, formalne godziny dla obecnych kursantów, historię audytową i zwolnienie zasobów. Operacja jest atomowa — błąd jednej jazdy wycofa całą grupę.</p>
                <button
                  type="button"
                  :disabled="bulkCompletionBusy"
                  @click="clearBulkCompletionSelection"
                >
                  Anuluj
                </button>
                <button
                  type="button"
                  class="button primary"
                  :disabled="!canConfirmBulkCompletion || bulkCompletionBusy"
                  @click="completeBulkLessons"
                >
                  {{ bulkCompletionBusy ? 'Zapisywanie…' : 'Potwierdź zakończenie ' + selectedBulkCompletionLessons.length + ' jazd' }}
                </button>
              </div>
            </div>
          </section>
          <section
            v-if="dispatchUnassigned.length"
            class="dispatch-unassigned"
            aria-labelledby="dispatch-unassigned-heading"
          >
            <header>
              <h3 id="dispatch-unassigned-heading">
                Wymaga przydziału
              </h3>
              <span>{{ dispatchUnassignedFiltered.length }} z {{ dispatchUnassigned.length }} jazd</span>
              <button
                type="button"
                class="button primary"
                data-testid="dispatch-open-bulk-assignment"
                :aria-expanded="dispatchBulkAssignmentOpen"
                aria-controls="dispatch-bulk-assignment"
                @click="dispatchBulkAssignmentOpen = !dispatchBulkAssignmentOpen"
              >
                {{ dispatchBulkAssignmentOpen ? 'Zamknij zbiorcze przydzielanie' : 'Zbiorczo przydziel zasoby' }}
              </button>
            </header>
            <section
              v-if="dispatchBulkAssignmentOpen"
              id="dispatch-bulk-assignment"
              class="dispatch-bulk-assignment"
              aria-label="Zbiorcze przydzielanie zasobów w dyspozytorni dnia"
              data-testid="dispatch-bulk-assignment"
            >
              <UnassignedLessonsQueue
                :key="dateKey(cursor)"
                :events="dispatchLessons"
                :students="students"
                :instructors="activeStaff"
                :vehicles="activeVehicles"
                :organization-timezone="organizationTimezone"
                @edit="openLessonEditor($event)"
                @saved="onBulkAssignmentSaved"
              />
            </section>
            <div
              class="dispatch-unassigned-filters"
              role="group"
              aria-label="Filtr brakującego zasobu"
            >
              <button
                type="button"
                data-testid="dispatch-unassigned-filter-all"
                :aria-pressed="dispatchUnassignedFilter === 'all'"
                @click="dispatchUnassignedFilter = 'all'"
              >
                Wszystkie
              </button>
              <button
                type="button"
                data-testid="dispatch-unassigned-filter-instructor"
                :aria-pressed="dispatchUnassignedFilter === 'instructor'"
                @click="dispatchUnassignedFilter = 'instructor'"
              >
                Brak instruktora
              </button>
              <button
                type="button"
                data-testid="dispatch-unassigned-filter-vehicle"
                :aria-pressed="dispatchUnassignedFilter === 'vehicle'"
                @click="dispatchUnassignedFilter = 'vehicle'"
              >
                Brak pojazdu
              </button>
            </div>
            <p
              v-if="dispatchUnassignedFiltered.length === 0"
              role="status"
            >
              Brak jazd z wybranym brakiem przydziału.
            </p>
            <article
              v-for="item in dispatchUnassignedFiltered"
              :key="`${item.source_kind}-${item.source_id}`"
              class="dispatch-lesson dispatch-lesson-warning"
              data-testid="dispatch-lesson-card"
              :data-lesson-id="item.source_id"
              :draggable="isFormalLesson(item) && item.status === 'planned'"
              @dragstart="startLessonDrag($event, item)"
              @dragend="finishLessonDrag"
            >
              <button
                type="button"
                class="dispatch-lesson-open"
                :aria-label="eventAccessibleLabel(item)"
                @click="openLesson(item)"
              >
                <span>{{ eventMeta(item) }}</span>
                <strong>{{ eventLabel(item) }}</strong>
                <small>{{ eventDetails(item) }}</small>
              </button>
              <span
                class="dispatch-missing"
                role="note"
              >
                {{ !item.instructor_id ? 'Brak instruktora' : '' }}{{ !item.instructor_id && !item.vehicle_id ? ' · ' : '' }}{{ !item.vehicle_id ? 'Brak pojazdu' : '' }}
              </span>
              <button
                v-if="item.status === 'planned'"
                type="button"
                class="dispatch-edit"
                :aria-label="'Edytuj jazdę: ' + eventLabel(item)"
                @click="openLessonEditor(item)"
              >
                Przydziel / edytuj
              </button>
            </article>
          </section>
          <div
            class="dispatch-mobile-resource-switch"
            role="group"
            aria-label="Zasoby dyspozytorni"
            data-testid="dispatch-mobile-resource-switch"
          >
            <button
              type="button"
              :aria-pressed="mobileDispatchResourceFocus === 'instructors'"
              aria-controls="dispatch-instructor-group"
              @click="mobileDispatchResourceFocus = 'instructors'"
            >
              Instruktorzy ({{ dispatchInstructorRows.length }})
            </button>
            <button
              type="button"
              :aria-pressed="mobileDispatchResourceFocus === 'vehicles'"
              aria-controls="dispatch-vehicle-group"
              @click="mobileDispatchResourceFocus = 'vehicles'"
            >
              Pojazdy ({{ dispatchVehicleRows.length }})
            </button>
          </div>
          <p
            v-if="vehicleAvailabilityLoading || instructorAvailabilityLoading"
            class="vehicle-availability-state"
            role="status"
            data-testid="dispatch-availability-loading"
          >
            Ładowanie opublikowanych okien dostępności zasobów…
          </p>
          <div
            v-else-if="vehicleAvailabilityError || instructorAvailabilityError"
            class="vehicle-availability-state calendar-form-error"
            role="alert"
            data-testid="dispatch-availability-error"
          >
            {{ vehicleAvailabilityError || instructorAvailabilityError }}
            <button
              type="button"
              class="button ghost"
              @click="loadVehicleAvailability(); loadInstructorAvailability()"
            >
              Ponów
            </button>
          </div>
          <p
            v-else
            class="vehicle-availability-state"
            role="note"
          >
            Opublikowane okna „Dostępny” są podglądem planu, nie rezerwacją ani gwarancją braku konfliktu. Zapis jazdy nadal wymaga serwerowego sprawdzenia.
          </p>
          <div class="dispatch-resource-columns">
            <section
              id="dispatch-instructor-group"
              class="dispatch-resource-group"
              :class="{ 'dispatch-resource-group-mobile-hidden': mobileDispatchResourceFocus !== 'instructors' }"
              data-testid="dispatch-instructor-group"
              aria-labelledby="dispatch-instructors-heading"
            >
              <header class="dispatch-resource-toolbar">
                <h3 id="dispatch-instructors-heading">
                  Instruktorzy
                </h3>
                <label>
                  Kolejność
                  <select
                    v-model="dispatchInstructorSort"
                    data-testid="dispatch-instructor-sort"
                    aria-label="Kolejność instruktorów"
                  >
                    <option value="default">Domyślna</option>
                    <option value="least-loaded">Najmniejsze obciążenie</option>
                    <option value="most-loaded">Największe obciążenie</option>
                  </select>
                </label>
              </header>
              <article
                v-for="person in dispatchInstructorRows"
                :key="person.id"
                class="dispatch-resource"
                role="group"
                :aria-label="`Instruktor ${person.first_name} ${person.last_name}, ${person.items.length} jazd`"
                data-testid="dispatch-resource-lane"
                data-resource-kind="instructor"
                :data-resource-id="person.id"
                @dragover.capture="allowLessonDrop"
                @drop="dropLesson($event, dateKey(cursor), person.id)"
              >
                <header>
                  <strong>{{ person.first_name }} {{ person.last_name }}</strong>
                  <span>{{ person.items.length }} jazd</span>
                </header>
                <div
                  v-if="instructorAvailabilityForDay(person.id, dateKey(cursor)).length"
                  class="vehicle-availability-windows"
                  :data-testid="'dispatch-instructor-availability-' + person.id"
                >
                  <span
                    v-for="slot in instructorAvailabilityForDay(person.id, dateKey(cursor))"
                    :key="slot.id"
                    class="vehicle-availability-window dispatch-availability-drop-target"
                    role="group"
                    :aria-label="'Opublikowane okno instruktora ' + person.first_name + ' ' + person.last_name + ': ' + instructorAvailabilityTimeRange(slot) + '. Upuść jazdę, aby przygotować zmianę.'"
                    :data-testid="'dispatch-instructor-slot-' + slot.id"
                    @dragover.capture="allowLessonDrop"
                    @drop.capture="dropLessonAtAvailability($event, slot, { kind: 'instructor', id: person.id })"
                  >
                    Opublikowane okno · {{ instructorAvailabilityTimeRange(slot) }} · upuść jazdę, aby przygotować zmianę
                  </span>
                </div>
                <p
                  v-else-if="!instructorAvailabilityLoading && !instructorAvailabilityError"
                  class="instructor-week-empty"
                  role="status"
                >
                  Brak opublikowanych okien dostępności tego instruktora w tym dniu.
                </p>
                <div
                  v-if="person.items.length"
                  class="dispatch-resource-list"
                >
                  <article
                    v-for="item in person.items"
                    :key="`${item.source_kind}-${item.source_id}`"
                    class="dispatch-lesson"
                    :draggable="isFormalLesson(item) && item.status === 'planned'"
                    data-testid="dispatch-lesson-card"
                    :data-lesson-id="item.source_id"
                    @dragstart="startLessonDrag($event, item)"
                    @dragend="finishLessonDrag"
                  >
                    <button
                      type="button"
                      class="dispatch-lesson-open"
                      :aria-label="eventAccessibleLabel(item)"
                      @click="openLesson(item)"
                    >
                      <span>{{ eventMeta(item) }}</span>
                      <strong>{{ eventLabel(item) }}</strong>
                      <small>{{ eventDetails(item) }}</small>
                    </button>
                    <button
                      v-if="item.status === 'planned'"
                      type="button"
                      class="dispatch-edit"
                      :aria-label="'Edytuj / przypisz jazdę: ' + eventLabel(item)"
                      @click="openLessonEditor(item)"
                    >
                      Edytuj / przypisz
                    </button>
                  </article>
                </div>
                <p
                  v-else
                  class="dispatch-resource-empty"
                >
                  Brak jazd
                </p>
                <button
                  v-if="dispatchInstructorSuggestion(dateFromCalendarKey(dateKey(cursor)), person.id)"
                  type="button"
                  class="weekly-dispatch-quick-create"
                  data-testid="dispatch-instructor-quick-create"
                  :data-date="dateKey(cursor)"
                  :data-resource-id="person.id"
                  @click="openDispatchInstructorLesson(dateFromCalendarKey(dateKey(cursor)), person.id)"
                >
                  + Dodaj jazdę {{ dispatchInstructorSuggestion(dateFromCalendarKey(dateKey(cursor)), person.id)?.startTime }}
                </button>
                <p
                  v-else
                  class="dispatch-resource-empty"
                  role="note"
                >
                  Brak wspólnego wolnego terminu instruktora i pojazdu (08:00–19:00).
                </p>
              </article>
              <p
                v-if="dispatchInstructorRows.length === 0"
                class="dispatch-resource-empty"
              >
                Brak instruktorów w aktywnym filtrze.
              </p>
            </section>
            <section
              id="dispatch-vehicle-group"
              class="dispatch-resource-group"
              :class="{ 'dispatch-resource-group-mobile-hidden': mobileDispatchResourceFocus !== 'vehicles' }"
              data-testid="dispatch-vehicle-group"
              aria-labelledby="dispatch-vehicles-heading"
            >
              <header class="dispatch-resource-toolbar">
                <h3 id="dispatch-vehicles-heading">
                  Pojazdy
                </h3>
                <label>
                  Kolejność
                  <select
                    v-model="dispatchVehicleSort"
                    data-testid="dispatch-vehicle-sort"
                    aria-label="Kolejność pojazdów"
                  >
                    <option value="default">Domyślna</option>
                    <option value="least-loaded">Najmniejsze obciążenie</option>
                    <option value="most-loaded">Największe obciążenie</option>
                  </select>
                </label>
              </header>
              <article
                v-for="vehicle in dispatchVehicleRows"
                :key="vehicle.id"
                class="dispatch-resource"
                role="group"
                :aria-label="`Pojazd ${vehicle.make} ${vehicle.model}, ${vehicle.registration_number}, ${vehicle.items.length} jazd`"
                data-testid="dispatch-resource-lane"
                data-resource-kind="vehicle"
                :data-resource-id="vehicle.id"
                @dragover.capture="allowLessonDrop"
                @drop="dropVehicleLesson($event, dateKey(cursor), vehicle.id)"
              >
                <header>
                  <strong>{{ vehicle.make }} {{ vehicle.model }} · {{ vehicle.registration_number }}</strong>
                  <span>{{ vehicle.items.length }} jazd</span>
                </header>
                <div
                  v-if="vehicleAvailabilityForDay(vehicle.id, dateKey(cursor)).length"
                  class="vehicle-availability-windows"
                  :data-testid="'dispatch-vehicle-availability-' + vehicle.id"
                >
                  <span
                    v-for="slot in vehicleAvailabilityForDay(vehicle.id, dateKey(cursor))"
                    :key="slot.id"
                    class="vehicle-availability-window dispatch-availability-drop-target"
                    role="group"
                    :aria-label="'Opublikowane okno pojazdu ' + vehicle.make + ' ' + vehicle.model + ': ' + vehicleAvailabilityTimeRange(slot) + '. Upuść jazdę, aby przygotować zmianę.'"
                    :data-testid="'dispatch-vehicle-slot-' + slot.id"
                    @dragover.capture="allowLessonDrop"
                    @drop.capture="dropLessonAtAvailability($event, slot, { kind: 'vehicle', id: vehicle.id })"
                  >
                    Opublikowane okno · {{ vehicleAvailabilityTimeRange(slot) }}
                  </span>
                </div>
                <p
                  v-else-if="!vehicleAvailabilityLoading && !vehicleAvailabilityError"
                  class="instructor-week-empty"
                  role="status"
                >
                  Brak opublikowanych okien dostępności tego pojazdu w tym dniu.
                </p>
                <div
                  v-if="vehicle.items.length"
                  class="dispatch-resource-list"
                >
                  <article
                    v-for="item in vehicle.items"
                    :key="`${item.source_kind}-${item.source_id}`"
                    class="dispatch-lesson"
                    :draggable="isFormalLesson(item) && item.status === 'planned'"
                    data-testid="dispatch-lesson-card"
                    :data-lesson-id="item.source_id"
                    @dragstart="startLessonDrag($event, item)"
                    @dragend="finishLessonDrag"
                  >
                    <button
                      type="button"
                      class="dispatch-lesson-open"
                      :aria-label="eventAccessibleLabel(item)"
                      @click="openLesson(item)"
                    >
                      <span>{{ eventMeta(item) }}</span>
                      <strong>{{ eventLabel(item) }}</strong>
                      <small>{{ eventDetails(item) }}</small>
                    </button>
                    <button
                      v-if="item.status === 'planned'"
                      type="button"
                      class="dispatch-edit"
                      :aria-label="'Edytuj / przypisz jazdę: ' + eventLabel(item)"
                      @click="openLessonEditor(item)"
                    >
                      Edytuj / przypisz
                    </button>
                  </article>
                </div>
                <p
                  v-else
                  class="dispatch-resource-empty"
                >
                  Brak jazd
                </p>
                <button
                  v-if="dispatchVehicleSuggestion(dateFromCalendarKey(dateKey(cursor)), vehicle.id)"
                  type="button"
                  class="weekly-dispatch-quick-create"
                  data-testid="dispatch-vehicle-quick-create"
                  :data-date="dateKey(cursor)"
                  :data-resource-id="vehicle.id"
                  @click="openDispatchVehicleLesson(dateFromCalendarKey(dateKey(cursor)), vehicle.id)"
                >
                  + Dodaj jazdę {{ dispatchVehicleSuggestion(dateFromCalendarKey(dateKey(cursor)), vehicle.id)?.startTime }}
                </button>
                <p
                  v-else
                  class="dispatch-resource-empty"
                  role="note"
                >
                  Brak wspólnego wolnego terminu pojazdu i instruktora (08:00–19:00).
                </p>
              </article>
              <p
                v-if="dispatchVehicleRows.length === 0"
                class="dispatch-resource-empty"
              >
                Brak pojazdów w aktywnym filtrze.
              </p>
            </section>
          </div>
          <p
            v-if="dispatchSummary.total === 0"
            class="dispatch-resource-empty"
            role="status"
          >
            Brak jazd w wybranym dniu.
          </p>
        </section>
        <section
          v-else-if="view === 'weekly-dispatch'"
          class="weekly-dispatch-board"
          data-testid="calendar-weekly-dispatch"
          aria-label="Dyspozytornia tygodnia"
          @drop="dropWeeklyDispatchBoardAtPosition"
        >
          <header
            class="weekly-dispatch-summary"
            role="group"
            aria-label="Podsumowanie tygodnia"
            aria-live="polite"
            aria-atomic="true"
          >
            <div>
              <strong>{{ weeklyDispatchSummary.total }}</strong>
              <span>Formalne jazdy</span>
            </div>
            <div>
              <strong>{{ weeklyDispatchSummary.assigned }}</strong>
              <span>Kompletnie przydzielone</span>
            </div>
            <div>
              <strong>{{ weeklyDispatchSummary.missingInstructor }}</strong>
              <span>Brak instruktora</span>
            </div>
            <div>
              <strong>{{ weeklyDispatchSummary.missingVehicle }}</strong>
              <span>Brak pojazdu</span>
            </div>
          </header>
          <section
            class="weekly-dispatch-bulk-actions"
            data-testid="weekly-dispatch-bulk-actions"
            aria-labelledby="weekly-dispatch-bulk-actions-title"
          >
            <header>
              <h3 id="weekly-dispatch-bulk-actions-title">
                Operacje zbiorcze na jazdach tygodnia
              </h3>
              <span aria-live="polite">
                Zaznaczono {{ weeklyDispatchSelectedLessons.length }} / 20
              </span>
            </header>
            <p>
              Wybierz od 2 do 20 zaplanowanych jazd w pasach instruktorów lub pojazdów.
              Zaznaczenie tej samej jazdy w obu perspektywach pozostaje jednym wyborem.
            </p>
            <div
              class="weekly-dispatch-bulk-actions-buttons"
              role="group"
              aria-label="Operacje na zaznaczonych jazdach tygodnia"
            >
              <button
                type="button"
                data-testid="weekly-dispatch-bulk-reassign"
                :disabled="weeklyDispatchSelectedLessons.length < 2 || weeklyDispatchSelectedLessons.length > 20 || bulkReassignOpen"
                @click="openWeeklyDispatchBulkPanel('bulk-reassign', $event)"
              >
                Zmień zasoby
              </button>
              <button
                type="button"
                data-testid="weekly-dispatch-bulk-reschedule"
                :disabled="weeklyDispatchSelectedLessons.length < 2 || weeklyDispatchSelectedLessons.length > 20 || bulkRescheduleOpen"
                @click="openWeeklyDispatchBulkPanel('bulk-reschedule', $event)"
              >
                Przeplanuj
              </button>
              <button
                type="button"
                data-testid="weekly-dispatch-bulk-cancel"
                :disabled="weeklyDispatchSelectedLessons.length < 2 || weeklyDispatchSelectedLessons.length > 20 || bulkCancelOpen"
                @click="openWeeklyDispatchBulkPanel('bulk-cancel', $event)"
              >
                Anuluj wybrane
              </button>
              <button
                type="button"
                class="dispatch-edit"
                data-testid="weekly-dispatch-bulk-clear"
                :disabled="weeklyDispatchBulkSelection.length === 0"
                @click="clearBulkCompletionSelection"
              >
                Wyczyść wybór
              </button>
            </div>
          </section>
          <section
            v-if="weeklyDispatchSelectedLessons.length > 0"
            class="dispatch-bulk-completion"
            data-testid="weekly-dispatch-bulk-completion"
            aria-labelledby="weekly-dispatch-bulk-completion-heading"
          >
            <header>
              <h3 id="weekly-dispatch-bulk-completion-heading">
                Rozlicz obecność i zakończ wybrane jazdy
              </h3>
              <span>{{ weeklyDispatchSelectedLessons.length }} wybranych jazd</span>
            </header>
            <p>Wskaż obecność lub nieobecność kursanta dla każdej zaznaczonej jazdy. Tylko obecność nalicza godziny szkolenia. Zakończenie obejmie wyłącznie zaznaczone jazdy tygodnia.</p>
            <div class="dispatch-bulk-completion-list">
              <div
                v-for="item in weeklyDispatchSelectedLessons"
                :key="'weekly-bulk-complete-' + item.source_id"
                class="dispatch-bulk-completion-row"
                :data-lesson-id="item.source_id"
              >
                <span>{{ eventMeta(item) }} · {{ eventLabel(item) }} <small>{{ eventDetails(item) }}</small></span>
                <label>
                  Obecność
                  <select
                    v-model="bulkCompletionAttendance[item.source_id]"
                    :aria-label="'Obecność dla jazdy: ' + eventLabel(item)"
                    :disabled="bulkCompletionBusy"
                  >
                    <option value="">Wybierz</option>
                    <option value="present">Obecny</option>
                    <option value="absent">Nieobecny</option>
                  </select>
                </label>
              </div>
            </div>
            <div class="dispatch-bulk-completion-actions">
              <span aria-live="polite">Zaznaczono {{ selectedBulkCompletionLessons.length }} / 20</span>
              <button
                type="button"
                class="dispatch-edit"
                data-testid="weekly-dispatch-bulk-completion-review"
                :disabled="!canConfirmBulkCompletion || bulkCompletionBusy"
                @click="bulkCompletionConfirmOpen = true"
              >
                Sprawdź i potwierdź zakończenie
              </button>
              <div
                v-if="bulkCompletionConfirmOpen"
                class="dispatch-bulk-completion-confirm"
                role="group"
                aria-label="Potwierdzenie zbiorczego zakończenia jazd"
              >
                <p>Potwierdzasz zakończenie {{ selectedBulkCompletionLessons.length }} jazd. Zapis obejmie obecność, formalne godziny dla obecnych kursantów, historię audytową i zwolnienie zasobów. Operacja jest atomowa — błąd jednej jazdy wycofa całą grupę.</p>
                <button
                  type="button"
                  :disabled="bulkCompletionBusy"
                  @click="clearBulkCompletionSelection"
                >
                  Anuluj
                </button>
                <button
                  type="button"
                  class="button primary"
                  data-testid="weekly-dispatch-bulk-completion-confirm"
                  :disabled="!canConfirmBulkCompletion || bulkCompletionBusy"
                  @click="completeBulkLessons"
                >
                  {{ bulkCompletionBusy ? 'Zapisywanie…' : 'Potwierdź zakończenie ' + selectedBulkCompletionLessons.length + ' jazd' }}
                </button>
              </div>
            </div>
          </section>
          <section
            class="weekly-dispatch-queue"
            aria-labelledby="weekly-dispatch-queue-title"
          >
            <header>
              <h3 id="weekly-dispatch-queue-title">
                Wymaga przydziału — cały tydzień
              </h3>
              <span>{{ weeklyDispatchUnassignedFiltered.length }} z {{ weeklyDispatchUnassigned.length }} jazd</span>
              <button
                type="button"
                class="button primary"
                data-testid="weekly-dispatch-open-bulk-assignment"
                :aria-expanded="weeklyDispatchBulkAssignmentOpen"
                aria-controls="weekly-dispatch-bulk-assignment"
                @click="weeklyDispatchBulkAssignmentOpen = !weeklyDispatchBulkAssignmentOpen"
              >
                {{ weeklyDispatchBulkAssignmentOpen ? 'Zamknij zbiorcze przydzielanie' : 'Zbiorczo przydziel zasoby' }}
              </button>
            </header>
            <div
              class="weekly-dispatch-queue-filters"
              role="group"
              aria-label="Filtr brakującego zasobu"
            >
              <button
                type="button"
                data-testid="weekly-dispatch-unassigned-filter-all"
                :aria-pressed="weeklyDispatchUnassignedFilter === 'all'"
                @click="weeklyDispatchUnassignedFilter = 'all'"
              >
                Wszystkie
              </button>
              <button
                type="button"
                data-testid="weekly-dispatch-unassigned-filter-instructor"
                :aria-pressed="weeklyDispatchUnassignedFilter === 'instructor'"
                @click="weeklyDispatchUnassignedFilter = 'instructor'"
              >
                Brak instruktora
              </button>
              <button
                type="button"
                data-testid="weekly-dispatch-unassigned-filter-vehicle"
                :aria-pressed="weeklyDispatchUnassignedFilter === 'vehicle'"
                @click="weeklyDispatchUnassignedFilter = 'vehicle'"
              >
                Brak pojazdu
              </button>
            </div>
            <p
              v-if="weeklyDispatchUnassignedFiltered.length === 0"
              role="status"
            >
              Brak jazd wymagających przydziału w tym tygodniu.
            </p>
            <p
              class="weekly-dispatch-queue-hint"
              role="note"
            >
              Przeciągnij zaplanowaną jazdę do dnia instruktora lub pojazdu, aby przygotować przydział. Zapis nadal wymaga potwierdzenia w edytorze.
            </p>
            <section
              v-for="group in weeklyDispatchUnassignedGroups"
              :key="'queue-day-' + group.key"
              class="weekly-dispatch-queue-day"
              role="group"
              :aria-label="'Braki przydziału: ' + group.label + ', ' + group.items.length + ' jazd'"
              data-testid="weekly-dispatch-unassigned-day-group"
              :data-date="group.key"
            >
              <header class="weekly-dispatch-queue-day-header">
                <h4>{{ group.label }}</h4>
                <span>{{ group.items.length }} {{ group.items.length === 1 ? 'jazda' : 'jazdy' }}</span>
              </header>
              <div
                v-for="item in group.items"
                :key="'queue-' + item.source_id"
                class="dispatch-lesson dispatch-lesson-warning"
                role="group"
                :aria-label="eventAccessibleLabel(item) + '. ' + (!item.instructor_id ? 'Brak instruktora. ' : '') + (!item.vehicle_id ? 'Brak pojazdu.' : '')"
                data-testid="weekly-dispatch-unassigned"
                :data-lesson-id="item.source_id"
                :draggable="isFormalLesson(item) && item.status === 'planned'"
                @dragstart="startLessonDrag($event, item)"
                @dragend="finishLessonDrag($event)"
              >
                <button
                  type="button"
                  class="weekly-dispatch-lesson weekly-dispatch-lesson-open"
                  data-testid="weekly-dispatch-unassigned-drag-handle"
                  :data-lesson-id="item.source_id"
                  :aria-label="'Edytuj / przypisz jazdę: ' + eventAccessibleLabel(item) + '. Przeciągnij do przydziału lub wybierz, aby edytować.'"
                  @click="openLessonEditor(item)"
                >
                  <small>{{ eventMeta(item) }}</small>
                  <strong>{{ eventLabel(item) }}</strong>
                  <span class="dispatch-missing">
                    {{ !item.instructor_id ? 'Brak instruktora' : '' }}{{ !item.instructor_id && !item.vehicle_id ? ' · ' : '' }}{{ !item.vehicle_id ? 'Brak pojazdu' : '' }}
                  </span>
                </button>
              </div>
            </section>
          </section>
          <section
            v-if="weeklyDispatchBulkAssignmentOpen"
            id="weekly-dispatch-bulk-assignment"
            class="weekly-dispatch-bulk-assignment"
            aria-label="Zbiorcze przydzielanie zasobów w tygodniu"
            data-testid="weekly-dispatch-bulk-assignment"
          >
            <UnassignedLessonsQueue
              :events="weeklyDispatchAssignmentEvents"
              :students="students"
              :instructors="activeStaff"
              :vehicles="activeVehicles"
              :organization-timezone="organizationTimezone"
              @edit="openLessonEditor($event)"
              @saved="onBulkAssignmentSaved"
            />
          </section>
          <div
            class="weekly-dispatch-mobile-switch"
            role="group"
            aria-label="Perspektywa zasobów"
            data-testid="weekly-dispatch-mobile-switch"
          >
            <button
              type="button"
              data-testid="weekly-dispatch-instructors-switch"
              :aria-pressed="mobileDispatchResourceFocus === 'instructors'"
              aria-controls="weekly-instructors-group"
              @click="mobileDispatchResourceFocus = 'instructors'"
            >
              Instruktorzy ({{ weeklyDispatchInstructorRows.length }})
            </button>
            <button
              type="button"
              data-testid="weekly-dispatch-vehicles-switch"
              :aria-pressed="mobileDispatchResourceFocus === 'vehicles'"
              aria-controls="weekly-vehicles-group"
              @click="mobileDispatchResourceFocus = 'vehicles'"
            >
              Pojazdy ({{ weeklyDispatchVehicleRows.length }})
            </button>
          </div>
          <div class="weekly-dispatch-perspectives">
            <section
              id="weekly-instructors-group"
              :class="{ 'weekly-dispatch-hidden': mobileDispatchResourceFocus !== 'instructors' }"
              role="group"
              :aria-label="`Perspektywa instruktorów, ${weeklyDispatchInstructorRows.length} zasobów`"
              aria-labelledby="weekly-instructors-title"
            >
              <header class="weekly-dispatch-resource-toolbar">
                <h3 id="weekly-instructors-title">
                  Instruktorzy
                </h3>
                <label>
                  Kolejność
                  <select
                    v-model="weeklyDispatchInstructorSort"
                    data-testid="weekly-dispatch-instructor-sort"
                    aria-label="Kolejność instruktorów"
                  >
                    <option value="default">
                      Domyślna
                    </option>
                    <option value="least-loaded">
                      Najmniejsze obciążenie
                    </option>
                    <option value="most-loaded">
                      Największe obciążenie
                    </option>
                  </select>
                </label>
              </header>
              <p
                v-if="vehicleAvailabilityLoading"
                class="vehicle-availability-state"
                role="status"
                data-testid="weekly-dispatch-instructor-availability-loading"
              >
                Ładowanie opublikowanych okien dostępności instruktorów…
              </p>
              <p
                v-else-if="instructorAvailabilityError"
                class="vehicle-availability-state calendar-form-error"
                role="alert"
                data-testid="weekly-dispatch-instructor-availability-error"
              >
                {{ instructorAvailabilityError }}
                <button
                  type="button"
                  class="button ghost"
                  data-testid="weekly-dispatch-instructor-availability-retry"
                  @click="loadVehicleAvailability"
                >
                  Ponów
                </button>
              </p>
              <article
                v-for="person in weeklyDispatchInstructorRows"
                :key="person.id"
                class="weekly-dispatch-resource"
                role="group"
                :data-resource-id="person.id"
                :aria-label="`Instruktor ${person.first_name} ${person.last_name}, ${person.workload.total} jazd, ${formatResourceWorkloadMinutes(person.workload.minutes)}`"
                @dragenter.capture.prevent="allowLessonDrop"
                @dragover.capture.prevent="allowLessonDrop"
                @drop.prevent="dropWeeklyDispatchResourceAtPosition($event, person.id, 'instructor')"
              >
                <header>
                  <strong>{{ person.first_name }} {{ person.last_name }}</strong>
                  <span>{{ person.workload.total }} jazd · {{ formatResourceWorkloadMinutes(person.workload.minutes) }}</span>
                </header>
                <InstructorAvailabilityOverlay
                  :instructor-id="person.id"
                  :days="weekDays"
                  :organization-timezone="organizationTimezone"
                  @edit-weekly="openInstructorAvailability(person.id, 'weekly')"
                  @edit-absences="openInstructorAvailability(person.id, 'absence')"
                />
                <div class="weekly-dispatch-days">
                  <section
                    v-for="day in weeklyDispatchDays"
                    :key="day.key"
                    class="weekly-dispatch-day"
                    data-testid="weekly-dispatch-instructor-day"
                    :data-date="day.key"
                    :data-resource-id="person.id"
                    role="group"
                    :aria-label="`${day.label}: ${weeklyDispatchResourceDaySummary(person.items, day.key, 'instructor')}`"
                    @dragenter.capture.prevent="trackWeeklyDispatchDropTarget($event, day.key, person.id, 'instructor')"
                    @dragover.capture.prevent="trackWeeklyDispatchDropTarget($event, day.key, person.id, 'instructor')"
                    @drop.capture.prevent="dropLesson($event, day.key, person.id)"
                  >
                    <h4>{{ day.label }}</h4>
                    <span
                      v-for="slot in instructorAvailabilityForDay(person.id, day.key)"
                      :key="'availability-' + slot.id"
                      class="vehicle-availability-window weekly-dispatch-availability-drop-target"
                      role="group"
                      :aria-label="'Opublikowane okno instruktora ' + person.first_name + ' ' + person.last_name + ': ' + instructorAvailabilityTimeRange(slot) + '. Upuść jazdę, aby przygotować zmianę.'"
                      data-testid="weekly-dispatch-instructor-availability"
                      :data-slot-id="slot.id"
                      @dragover.capture="allowLessonDrop"
                      @drop.capture="dropLessonAtAvailability($event, slot, { kind: 'instructor', id: person.id })"
                    >
                      Opublikowane okno · {{ instructorAvailabilityTimeRange(slot) }}
                    </span>
                    <small
                      v-if="!instructorAvailabilityLoading && !instructorAvailabilityError && instructorAvailabilityForDay(person.id, day.key).length === 0"
                      class="vehicle-availability-state"
                      role="note"
                    >
                      Brak opublikowanych okien.
                    </small>
                    <small
                      class="weekly-dispatch-day-summary"
                      data-testid="weekly-dispatch-resource-day-summary"
                    >
                      {{ weeklyDispatchResourceDaySummary(person.items, day.key, 'instructor') }}
                    </small>
                    <template
                      v-for="item in person.items.filter(entry => dateKeyInTimeZone(new Date(entry.starts_at), organizationTimezone) === day.key)"
                      :key="item.source_id"
                    >
                      <label
                        v-if="isFormalLesson(item) && item.status === 'planned'"
                        class="weekly-dispatch-lesson-select"
                      >
                        <input
                          v-model="weeklyDispatchBulkSelection"
                          type="checkbox"
                          data-testid="weekly-dispatch-lesson-select"
                          :data-lesson-id="item.source_id"
                          :value="item.source_id"
                          :aria-label="'Zaznacz do operacji zbiorczej: ' + eventAccessibleLabel(item)"
                          :disabled="weeklyDispatchBulkSelection.length >= 20 && !weeklyDispatchBulkSelection.includes(item.source_id)"
                        >
                        <span>Wybierz do operacji zbiorczej</span>
                      </label>
                      <article
                        class="weekly-dispatch-lesson"
                        :data-lesson-id="item.source_id"
                      >
                        <!-- The visible action button is the native drag source; it also remains the explicit editor action. -->
                        <button
                          type="button"
                          class="weekly-dispatch-lesson-open"
                          :aria-label="eventAccessibleLabel(item)"
                          :data-lesson-id="item.source_id"
                          :draggable="isFormalLesson(item) && item.status === 'planned'"
                          @dragstart="startLessonDrag($event, item)"
                          @dragend="finishLessonDrag($event)"
                          @click="openLesson(item)"
                        >
                          <strong>{{ eventMeta(item) }}</strong>
                          <span>{{ eventLabel(item) }}</span>
                        </button>
                      </article>
                      <button
                        v-if="item.status === 'planned'"
                        type="button"
                        class="dispatch-edit"
                        :aria-label="'Edytuj / przypisz jazdę: ' + eventAccessibleLabel(item)"
                        @click="openLessonEditor(item)"
                      >
                        Edytuj / przypisz
                      </button>
                    </template>
                    <button
                      v-if="weeklyDispatchInstructorSuggestion(dateFromCalendarKey(day.key), person.id)"
                      type="button"
                      class="weekly-dispatch-quick-create"
                      data-testid="weekly-dispatch-instructor-quick-create"
                      :data-date="day.key"
                      :data-resource-id="person.id"
                      @click="openWeeklyDispatchInstructorLesson(dateFromCalendarKey(day.key), person.id)"
                    >
                      + Dodaj jazdę {{ weeklyDispatchInstructorSuggestion(dateFromCalendarKey(day.key), person.id)?.startTime }}
                    </button>
                    <p
                      v-else
                      class="weekly-dispatch-slot-unavailable"
                      role="note"
                    >
                      Brak wspólnego wolnego terminu instruktora i pojazdu (08:00–19:00).
                    </p>
                  </section>
                </div>
              </article>
              <p
                v-if="weeklyDispatchInstructorRows.length === 0"
                role="status"
              >
                Brak instruktorów w aktywnym filtrze.
              </p>
            </section>
            <section
              id="weekly-vehicles-group"
              :class="{ 'weekly-dispatch-hidden': mobileDispatchResourceFocus !== 'vehicles' }"
              role="group"
              :aria-label="`Perspektywa pojazdów, ${weeklyDispatchVehicleRows.length} zasobów`"
              aria-labelledby="weekly-vehicles-title"
            >
              <header class="weekly-dispatch-resource-toolbar">
                <h3 id="weekly-vehicles-title">
                  Pojazdy
                </h3>
                <label>
                  Kolejność
                  <select
                    v-model="weeklyDispatchVehicleSort"
                    data-testid="weekly-dispatch-vehicle-sort"
                    aria-label="Kolejność pojazdów"
                  >
                    <option value="default">
                      Domyślna
                    </option>
                    <option value="least-loaded">
                      Najmniejsze obciążenie
                    </option>
                    <option value="most-loaded">
                      Największe obciążenie
                    </option>
                  </select>
                </label>
              </header>
              <p
                v-if="vehicleAvailabilityLoading"
                class="vehicle-availability-state"
                role="status"
              >
                Ładowanie opublikowanych okien dostępności pojazdów…
              </p>
              <p
                v-else-if="vehicleAvailabilityError"
                class="vehicle-availability-state calendar-form-error"
                role="alert"
              >
                {{ vehicleAvailabilityError }}
                <button
                  type="button"
                  class="button ghost"
                  @click="loadVehicleAvailability"
                >
                  Ponów
                </button>
              </p>
              <p
                v-else
                class="vehicle-availability-state"
                role="note"
              >
                Opublikowane okna są podglądem statusu „Dostępny”, nie gwarancją braku konfliktu. Zapis jazdy nadal wymaga serwerowego sprawdzenia.
              </p>
              <p
                v-if="!vehicleAvailabilityLoading && !vehicleAvailabilityError && vehicleAvailabilitySlots.length === 0"
                class="vehicle-availability-state"
                data-testid="weekly-dispatch-vehicle-availability-empty"
                role="status"
              >
                Brak opublikowanych okien dostępności pojazdów w tym tygodniu.
              </p>
              <article
                v-for="vehicle in weeklyDispatchVehicleRows"
                :key="vehicle.id"
                class="weekly-dispatch-resource"
                role="group"
                :data-resource-id="vehicle.id"
                :aria-label="`Pojazd ${vehicle.make} ${vehicle.model}, ${vehicle.registration_number}, ${vehicle.workload.total} jazd, ${formatResourceWorkloadMinutes(vehicle.workload.minutes)}`"
                @dragenter.capture.prevent="allowLessonDrop"
                @dragover.capture.prevent="allowLessonDrop"
                @drop.prevent="dropWeeklyDispatchResourceAtPosition($event, vehicle.id, 'vehicle')"
              >
                <header>
                  <strong>{{ vehicle.make }} {{ vehicle.model }} · {{ vehicle.registration_number }}</strong>
                  <span>{{ vehicle.workload.total }} jazd · {{ formatResourceWorkloadMinutes(vehicle.workload.minutes) }}</span>
                </header>
                <div class="weekly-dispatch-days">
                  <section
                    v-for="day in weeklyDispatchDays"
                    :key="day.key"
                    class="weekly-dispatch-day"
                    data-testid="weekly-dispatch-vehicle-day"
                    :data-date="day.key"
                    :data-resource-id="vehicle.id"
                    role="group"
                    :aria-label="`${day.label}: ${weeklyDispatchResourceDaySummary(vehicle.items, day.key, 'vehicle')}`"
                    @dragenter.capture.prevent="trackWeeklyDispatchDropTarget($event, day.key, vehicle.id, 'vehicle')"
                    @dragover.capture.prevent="trackWeeklyDispatchDropTarget($event, day.key, vehicle.id, 'vehicle')"
                    @drop.prevent="dropVehicleLesson($event, day.key, vehicle.id)"
                  >
                    <h4>{{ day.label }}</h4>
                    <span
                      v-for="slot in vehicleAvailabilityForDay(vehicle.id, day.key)"
                      :key="'availability-' + slot.id"
                      class="vehicle-availability-window weekly-dispatch-availability-drop-target"
                      role="group"
                      :aria-label="'Opublikowane okno pojazdu ' + vehicle.make + ' ' + vehicle.model + ': ' + vehicleAvailabilityTimeRange(slot) + '. Upuść jazdę, aby przygotować zmianę.'"
                      data-testid="weekly-dispatch-vehicle-availability"
                      :data-slot-id="slot.id"
                      @dragover.capture="allowLessonDrop"
                      @drop.capture="dropLessonAtAvailability($event, slot, { kind: 'vehicle', id: vehicle.id })"
                    >
                      Opublikowane okno · {{ vehicleAvailabilityTimeRange(slot) }}
                    </span>
                    <small
                      v-if="!vehicleAvailabilityLoading && !vehicleAvailabilityError && vehicleAvailabilityForDay(vehicle.id, day.key).length === 0"
                      class="vehicle-availability-state"
                      role="note"
                    >
                      Brak opublikowanych okien.
                    </small>
                    <small
                      class="weekly-dispatch-day-summary"
                      data-testid="weekly-dispatch-resource-day-summary"
                    >
                      {{ weeklyDispatchResourceDaySummary(vehicle.items, day.key, 'vehicle') }}
                    </small>
                    <template
                      v-for="item in vehicle.items.filter(entry => dateKeyInTimeZone(new Date(entry.starts_at), organizationTimezone) === day.key)"
                      :key="item.source_id"
                    >
                      <label
                        v-if="isFormalLesson(item) && item.status === 'planned'"
                        class="weekly-dispatch-lesson-select"
                      >
                        <input
                          v-model="weeklyDispatchBulkSelection"
                          type="checkbox"
                          data-testid="weekly-dispatch-lesson-select"
                          :data-lesson-id="item.source_id"
                          :value="item.source_id"
                          :aria-label="'Zaznacz do operacji zbiorczej: ' + eventAccessibleLabel(item)"
                          :disabled="weeklyDispatchBulkSelection.length >= 20 && !weeklyDispatchBulkSelection.includes(item.source_id)"
                        >
                        <span>Wybierz do operacji zbiorczej</span>
                      </label>
                      <article
                        class="weekly-dispatch-lesson"
                        :data-lesson-id="item.source_id"
                      >
                        <!-- The visible action button is the native drag source; it also remains the explicit editor action. -->
                        <button
                          type="button"
                          class="weekly-dispatch-lesson-open"
                          :aria-label="eventAccessibleLabel(item)"
                          :data-lesson-id="item.source_id"
                          :draggable="isFormalLesson(item) && item.status === 'planned'"
                          @dragstart="startLessonDrag($event, item)"
                          @dragend="finishLessonDrag($event)"
                          @click="openLesson(item)"
                        >
                          <strong>{{ eventMeta(item) }}</strong>
                          <span>{{ eventLabel(item) }}</span>
                        </button>
                      </article>
                      <button
                        v-if="item.status === 'planned'"
                        type="button"
                        class="dispatch-edit"
                        :aria-label="'Edytuj / przypisz jazdę: ' + eventAccessibleLabel(item)"
                        @click="openLessonEditor(item)"
                      >
                        Edytuj / przypisz
                      </button>
                    </template>
                    <button
                      v-if="weeklyDispatchVehicleSuggestion(dateFromCalendarKey(day.key), vehicle.id)"
                      type="button"
                      class="weekly-dispatch-quick-create"
                      data-testid="weekly-dispatch-vehicle-quick-create"
                      :data-date="day.key"
                      :data-resource-id="vehicle.id"
                      @click="openWeeklyDispatchVehicleLesson(dateFromCalendarKey(day.key), vehicle.id)"
                    >
                      + Dodaj jazdę {{ weeklyDispatchVehicleSuggestion(dateFromCalendarKey(day.key), vehicle.id)?.startTime }}
                    </button>
                    <p
                      v-else
                      class="weekly-dispatch-slot-unavailable"
                      role="note"
                    >
                      Brak wspólnego wolnego terminu pojazdu i instruktora (08:00–19:00).
                    </p>
                  </section>
                </div>
              </article>
              <p
                v-if="weeklyDispatchVehicleRows.length === 0"
                role="status"
              >
                Brak pojazdów w aktywnym filtrze.
              </p>
            </section>
          </div>
        </section>
        <div
          v-else-if="view === 'vehicles'"
          class="instructor-week-board vehicle-week-board"
          data-testid="vehicle-week-board"
        >
          <p
            v-if="vehicleAvailabilityLoading"
            class="vehicle-availability-state"
            role="status"
          >
            Ładowanie opublikowanych okien dostępności pojazdów…
          </p>
          <p
            v-else-if="vehicleAvailabilityError"
            class="vehicle-availability-state calendar-form-error"
            role="alert"
          >
            {{ vehicleAvailabilityError }}
            <button
              type="button"
              class="button ghost"
              @click="loadVehicleAvailability"
            >
              Ponów
            </button>
          </p>
          <p
            v-else
            class="vehicle-availability-state"
            role="note"
          >
            Pokazywane są wyłącznie opublikowane okna ze statusem „Dostępny”. To podgląd publikacji, nie gwarancja braku konfliktu; zapis jazdy nadal wymaga serwerowego sprawdzenia.
          </p>
          <section
            class="instructor-mobile-day"
            data-testid="vehicle-mobile-day"
            aria-label="Mobilny plan dnia pojazdu"
          >
            <header class="instructor-mobile-day-header">
              <label>
                Pojazd dnia
                <select
                  v-model="mobileVehicleId"
                  aria-label="Pojazd dnia"
                  :disabled="mobileVehicleOptions.length === 0"
                >
                  <option
                    v-for="vehicle in mobileVehicleOptions"
                    :key="vehicle.id"
                    :value="vehicle.id"
                  >
                    {{ vehicle.make }} {{ vehicle.model }} · {{ vehicle.registration_number }}
                  </option>
                </select>
              </label>
              <div class="instructor-mobile-day-navigation">
                <button
                  type="button"
                  aria-label="Poprzedni dzień"
                  @click="navigateVehicleMobileDay(-1)"
                >
                  ‹
                </button>
                <strong>{{ mobileInstructorDayLabel }}</strong>
                <button
                  type="button"
                  aria-label="Następny dzień"
                  @click="navigateVehicleMobileDay(1)"
                >
                  ›
                </button>
                <button
                  type="button"
                  class="instructor-mobile-today"
                  @click="goToday"
                >
                  Dzisiaj
                </button>
              </div>
            </header>
            <div
              class="instructor-mobile-day-metrics"
              aria-live="polite"
            >
              <div>
                <strong>{{ mobileVehicleDayWorkload.total }}</strong>
                <span>Jazdy</span>
              </div>
              <div>
                <strong>{{ mobileVehicleDayWorkload.planned }}</strong>
                <span>Zaplanowane</span>
              </div>
              <div>
                <strong>{{ mobileVehicleDayWorkload.completed }}</strong>
                <span>Zakończone</span>
              </div>
              <div>
                <strong>{{ formatResourceWorkloadMinutes(mobileVehicleDayWorkload.minutes) }}</strong>
                <span>Czas pracy</span>
              </div>
            </div>
            <button
              type="button"
              class="quick-lesson mobile-day-quick-create"
              data-testid="mobile-vehicle-quick-create"
              :disabled="!mobileVehicleId || !mobileVehicleSuggestion(cursor, mobileVehicleId)"
              :aria-label="'Dodaj jazdę pojazdem na ' + mobileInstructorDayLabel"
              @click="mobileVehicleId && openMobileVehicleLesson(cursor, mobileVehicleId)"
            >
              {{ mobileVehicleId && mobileVehicleSuggestion(cursor, mobileVehicleId)
                ? '＋ Dodaj jazdę ' + (mobileVehicleSuggestion(cursor, mobileVehicleId)?.startTime ?? '')
                : 'Brak wspólnego wolnego terminu' }}
            </button>
            <div
              v-if="mobileVehicleId && mobileVehicleAvailabilitySlots.length"
              class="vehicle-availability-windows"
              :data-testid="'mobile-vehicle-availability-windows-' + mobileVehicleId"
            >
              <span
                v-for="slot in mobileVehicleAvailabilitySlots"
                :key="slot.id"
                class="vehicle-availability-window"
              >
                Opublikowane okno · {{ vehicleAvailabilityTimeRange(slot) }}
              </span>
            </div>
            <p
              v-else-if="mobileVehicleId && !vehicleAvailabilityLoading && !vehicleAvailabilityError"
              class="instructor-week-empty"
              role="status"
            >
              Brak opublikowanych dostępnych okien dla tego pojazdu w tym dniu.
            </p>
            <div
              v-if="!mobileVehicleId"
              class="calendar-state"
            >
              Wybierz pojazd, aby zobaczyć jego plan dnia.
            </div>
            <div
              v-else-if="mobileVehicleDayItems.length"
              class="instructor-mobile-day-list"
            >
              <article
                v-for="item in mobileVehicleDayItems"
                :key="`${item.source_kind}-${item.source_id}`"
                class="instructor-mobile-day-item"
                :class="typeClass(item)"
                :aria-label="eventAccessibleLabel(item)"
              >
                <button
                  v-if="isFormalLesson(item) || isIndividualTheorySession(item)"
                  type="button"
                  class="instructor-mobile-day-open"
                  @click="openLesson(item)"
                >
                  <span>{{ eventMeta(item) }}</span>
                  <strong>{{ eventLabel(item) }} · {{ lessonStatus(item) }}</strong>
                  <small>{{ eventDetails(item) }}</small>
                </button>
                <div
                  v-else
                  class="instructor-mobile-day-open"
                >
                  <span>{{ eventMeta(item) }}</span>
                  <strong>{{ eventLabel(item) }}</strong>
                  <small>{{ eventDetails(item) }}</small>
                </div>
                <button
                  v-if="isFormalLesson(item) && item.status === 'planned'"
                  type="button"
                  class="instructor-mobile-day-edit"
                  :aria-label="'Edytuj jazdę: ' + eventLabel(item)"
                  @click="openLessonEditor(item)"
                >
                  Edytuj jazdę
                </button>
              </article>
            </div>
            <div
              v-else
              class="instructor-mobile-day-empty"
              role="status"
            >
              <strong>Brak jazd przypisanych do pojazdu w tym dniu.</strong>
              <p>Możesz przejść do kolejnego dnia albo wrócić do grafiku tygodniowego.</p>
            </div>
          </section>
          <section
            v-for="vehicle in vehicleWeekColumns"
            :key="vehicle.id"
            class="instructor-week-column"
            data-testid="vehicle-week-column"
            :data-vehicle-id="vehicle.id"
            @dragover.capture.prevent="allowLessonDrop"
            @drop.capture="dropVehicleLessonAtPosition($event, vehicle.id)"
          >
            <header class="instructor-week-heading">
              <strong>{{ vehicle.make }} {{ vehicle.model }}</strong>
              <span>{{ vehicle.registration_number }} · Grafik tygodniowy</span>
              <small
                class="resource-week-workload"
                data-testid="vehicle-week-workload"
              >
                Jazdy: {{ vehicle.workload.total }} · zaplanowane: {{ vehicle.workload.planned }} · zakończone: {{ vehicle.workload.completed }} · {{ formatResourceWorkloadMinutes(vehicle.workload.minutes) }}
              </small>
              <small
                v-if="vehicle.documentWarnings.length"
                class="resource-document-warning"
                data-testid="vehicle-document-warning"
              >
                {{ vehicle.documentWarnings.map(formatVehicleDocumentWarning).join(' · ') }}
              </small>
              <small
                class="vehicle-availability-summary"
                :data-testid="'vehicle-availability-summary-' + vehicle.id"
              >
                {{ vehicleAvailabilityForVehicle(vehicle.id).length > 0
                  ? 'Opublikowane dostępne okna: ' + vehicleAvailabilityForVehicle(vehicle.id).length
                  : 'Brak opublikowanych dostępnych okien' }}
              </small>
            </header>
            <section
              v-for="day in vehicle.days"
              :key="day.key"
              class="instructor-week-day"
              :class="{ today: day.today }"
              :data-work-date="day.key"
              @dragenter.prevent
              @dragover.capture.prevent="allowLessonDrop"
            >
              <div class="instructor-week-day-heading">
                <strong>{{ WEEKDAY_LABELS[(day.date.getUTCDay() + 6) % 7] }} · {{ formatDayNumber(day.date) }}</strong>
                <button
                  type="button"
                  class="quick-lesson"
                  :disabled="!vehicleStartTime(day.date, vehicle.id)"
                  :aria-label="'Dodaj jazdę pojazdem: ' + vehicle.registration_number + ' · ' + day.key"
                  @click="openVehicleLesson(day.date, vehicle.id)"
                >
                  {{ vehicleStartTime(day.date, vehicle.id) ? '＋ Dodaj jazdę ' + vehicleStartTime(day.date, vehicle.id) : 'Brak wolnego okna' }}
                </button>
              </div>
              <div
                v-if="vehicleAvailabilityForDay(vehicle.id, day.key).length"
                class="vehicle-availability-windows"
                :data-testid="'vehicle-availability-windows-' + vehicle.id + '-' + day.key"
              >
                <span
                  v-for="slot in vehicleAvailabilityForDay(vehicle.id, day.key)"
                  :key="slot.id"
                  class="vehicle-availability-window"
                >
                  Opublikowane okno · {{ vehicleAvailabilityTimeRange(slot) }}
                </span>
              </div>
              <article
                v-for="item in day.items"
                :key="item.id"
                class="instructor-week-item"
                :class="typeClass(item)"
                :aria-label="eventAccessibleLabel(item)"
              >
                <button
                  v-if="isFormalLesson(item) || isIndividualTheorySession(item)"
                  type="button"
                  class="instructor-week-item-trigger"
                  :draggable="isFormalLesson(item) && item.status === 'planned'"
                  @dragstart="startLessonDrag($event, item)"
                  @dragend="finishLessonDrag($event)"
                  @click="openLesson(item)"
                >
                  <span>{{ eventMeta(item) }}</span>
                  <strong>{{ eventLabel(item) }} · {{ lessonStatus(item) }}</strong>
                  <small>{{ eventDetails(item) }}</small>
                </button>
                <div v-else>
                  <span>{{ eventMeta(item) }}</span>
                  <strong>{{ eventLabel(item) }}</strong>
                  <small>{{ eventDetails(item) }}</small>
                </div>
                <button
                  v-if="isFormalLesson(item) && item.status === 'planned'"
                  type="button"
                  class="instructor-week-edit"
                  :aria-label="'Edytuj / przesuń jazdę: ' + eventLabel(item)"
                  @click.stop="openLessonEditor(item)"
                >
                  Edytuj / przesuń
                </button>
              </article>
              <p
                v-if="day.items.length === 0"
                class="instructor-week-empty"
              >
                Brak wpisów
              </p>
            </section>
          </section>
          <div
            v-if="vehicleWeekColumns.length === 0"
            class="calendar-state"
          >
            Wybierz co najmniej jeden pojazd w filtrach, aby zobaczyć jego grafik.
          </div>
          <section class="instructor-week-column unassigned-week-column">
            <header class="instructor-week-heading">
              <strong>Bez pojazdu</strong>
              <span>Wpisy nieprzypisane do pojazdu</span>
            </header>
            <section
              v-for="day in unassignedVehicleWeekDays"
              :key="day.key"
              class="instructor-week-day"
            >
              <div class="instructor-week-day-heading">
                <strong>{{ WEEKDAY_LABELS[(day.date.getUTCDay() + 6) % 7] }} · {{ formatDayNumber(day.date) }}</strong>
              </div>
              <article
                v-for="item in day.items"
                :key="item.id"
                class="instructor-week-item"
                :class="typeClass(item)"
                :aria-label="eventAccessibleLabel(item)"
              >
                <span>{{ eventMeta(item) }}</span>
                <strong>{{ eventLabel(item) }}</strong>
                <small>{{ eventDetails(item) }}</small>
              </article>
              <p
                v-if="day.items.length === 0"
                class="instructor-week-empty"
              >
                Brak wpisów
              </p>
            </section>
          </section>
        </div>

        <section
          v-else-if="view === 'student'"
          class="student-week-workspace"
          data-testid="student-week-workspace"
        >
          <header class="student-week-summary">
            <div>
              <span class="section-kicker">Plan kursanta</span>
              <h2>{{ selectedStudentLabel || 'Wybierz kursanta' }}</h2>
              <p v-if="selectedStudentLabel">
                Tydzień · {{ periodLabel }} · {{ organizationTimezone }}
              </p>
              <p v-else>
                Wybierz kursanta z filtra nad kalendarzem, aby zobaczyć jego plan jazd i wydarzeń.
              </p>
            </div>
            <div
              v-if="selectedStudentLabel"
              class="student-week-metrics"
              aria-live="polite"
            >
              <div>
                <strong>{{ studentWeekSummary.total }}</strong>
                <span>Jazdy łącznie</span>
              </div>
              <div>
                <strong>{{ studentWeekSummary.planned }}</strong>
                <span>Zaplanowane</span>
              </div>
              <div>
                <strong>{{ studentWeekSummary.completed }}</strong>
                <span>Zakończone</span>
              </div>
              <div>
                <strong>{{ Math.floor(studentWeekSummary.minutes / 60) }} h {{ studentWeekSummary.minutes % 60 }} min</strong>
                <span>Czas jazd</span>
              </div>
            </div>
          </header>
          <div
            v-if="!studentFilter"
            class="calendar-state"
            data-testid="student-week-empty-selection"
          >
            Wybierz konkretnego kursanta w filtrze „Kursant”, aby otworzyć jego tygodniowy plan.
          </div>
          <div
            v-else
            class="student-week-board"
          >
            <section
              v-for="(day, index) in studentWeekDays"
              :key="day.key"
              class="student-week-day"
              :class="{ today: day.today }"
            >
              <header>
                <strong>{{ WEEKDAY_LABELS[index] }} · {{ formatDayNumber(day.date) }}</strong>
                <span>{{ day.items.filter(isFormalLesson).length }} jazd</span>
                <button
                  type="button"
                  class="quick-lesson student-week-quick-create"
                  :disabled="!studentStartTime(day.date, studentFilter)"
                  :aria-label="'Dodaj jazdę kursantowi: ' + selectedStudentLabel + ' · ' + day.key"
                  @click="openStudentLesson(day.date, studentFilter)"
                >
                  {{ studentStartTime(day.date, studentFilter) ? '＋ Dodaj jazdę ' + studentStartTime(day.date, studentFilter) : 'Brak wolnego okna' }}
                </button>
              </header>
              <article
                v-for="item in day.items"
                :key="`${item.source_kind}-${item.source_id}`"
                class="student-week-item"
                :class="typeClass(item)"
                :aria-label="eventAccessibleLabel(item)"
              >
                <button
                  v-if="isFormalLesson(item) || isIndividualTheorySession(item)"
                  type="button"
                  @click="openLesson(item)"
                >
                  <span>{{ eventMeta(item) }}</span>
                  <strong>{{ eventLabel(item) }} · {{ lessonStatus(item) }}</strong>
                  <small>{{ eventDetails(item) }}</small>
                </button>
                <div v-else>
                  <span>{{ eventMeta(item) }}</span>
                  <strong>{{ eventLabel(item) }}</strong>
                  <small>{{ eventDetails(item) }}</small>
                </div>
              </article>
              <p
                v-if="day.items.length === 0"
                class="instructor-week-empty"
              >
                Brak wpisów
              </p>
            </section>
          </div>
        </section>

        <UnassignedLessonsQueue
          v-else-if="view === 'unassigned'"
          :events="events.filter(isFormalLesson)"
          :students="students"
          :instructors="activeStaff"
          :vehicles="activeVehicles"
          :organization-timezone="organizationTimezone"
          @edit="openLessonEditor($event)"
          @saved="onBulkAssignmentSaved"
        />

        <div
          v-else-if="view === 'instructors'"
          class="instructor-week-board"
          data-testid="instructor-week-board"
        >
          <section
            class="instructor-mobile-day"
            data-testid="instructor-mobile-day"
            aria-label="Mobilny plan dnia instruktora"
          >
            <header class="instructor-mobile-day-header">
              <label>
                Instruktor dnia
                <select
                  v-model="mobileInstructorId"
                  aria-label="Instruktor dnia"
                  :disabled="mobileInstructorOptions.length === 0"
                >
                  <option
                    v-for="person in mobileInstructorOptions"
                    :key="person.id"
                    :value="person.id"
                  >
                    {{ person.first_name }} {{ person.last_name }}
                  </option>
                </select>
              </label>
              <div class="instructor-mobile-day-navigation">
                <button
                  type="button"
                  aria-label="Poprzedni dzień"
                  @click="navigateInstructorMobileDay(-1)"
                >
                  ‹
                </button>
                <strong>{{ mobileInstructorDayLabel }}</strong>
                <button
                  type="button"
                  aria-label="Następny dzień"
                  @click="navigateInstructorMobileDay(1)"
                >
                  ›
                </button>
                <button
                  type="button"
                  class="instructor-mobile-today"
                  @click="goToday"
                >
                  Dzisiaj
                </button>
              </div>
            </header>
            <div
              class="instructor-mobile-day-metrics"
              aria-live="polite"
            >
              <div>
                <strong>{{ mobileInstructorDayWorkload.total }}</strong>
                <span>Jazdy</span>
              </div>
              <div>
                <strong>{{ mobileInstructorDayWorkload.planned }}</strong>
                <span>Zaplanowane</span>
              </div>
              <div>
                <strong>{{ mobileInstructorDayWorkload.completed }}</strong>
                <span>Zakończone</span>
              </div>
              <div>
                <strong>{{ formatResourceWorkloadMinutes(mobileInstructorDayWorkload.minutes) }}</strong>
                <span>Czas pracy</span>
              </div>
            </div>
            <button
              type="button"
              class="quick-lesson mobile-day-quick-create"
              data-testid="mobile-instructor-quick-create"
              :disabled="!mobileInstructorId || !mobileInstructorSuggestion(cursor, mobileInstructorId)"
              :aria-label="'Dodaj jazdę instruktorowi na ' + mobileInstructorDayLabel"
              @click="mobileInstructorId && openMobileInstructorLesson(cursor, mobileInstructorId)"
            >
              {{ mobileInstructorId && mobileInstructorSuggestion(cursor, mobileInstructorId)
                ? '＋ Dodaj jazdę ' + (mobileInstructorSuggestion(cursor, mobileInstructorId)?.startTime ?? '')
                : 'Brak wspólnego wolnego terminu' }}
            </button>
            <InstructorAvailabilityOverlay
              v-if="mobileInstructorViewport && mobileInstructorId"
              :instructor-id="mobileInstructorId"
              :days="mobileInstructorAvailabilityDays"
              :organization-timezone="organizationTimezone"
              single-day
              @edit-weekly="openInstructorAvailability(mobileInstructorId, 'weekly')"
              @edit-absences="openInstructorAvailability(mobileInstructorId, 'absence')"
            />
            <div
              v-if="mobileInstructorViewport && instructorAvailabilityError"
              class="calendar-state"
              role="alert"
            >
              {{ instructorAvailabilityError }}
              <button
                type="button"
                @click="loadInstructorAvailability"
              >
                Ponów
              </button>
            </div>
            <div
              v-else-if="mobileInstructorAvailabilityLoading"
              class="calendar-state"
              role="status"
            >
              Ładowanie opublikowanych okien dostępności instruktora…
            </div>
            <div
              v-if="mobileInstructorViewport && mobileInstructorId && mobileInstructorAvailabilitySlots.length"
              class="vehicle-availability-windows"
              :data-testid="'mobile-instructor-availability-windows-' + mobileInstructorId"
            >
              <strong>Opublikowane dostępne okna</strong>
              <span
                v-for="slot in mobileInstructorAvailabilitySlots"
                :key="slot.id"
                class="vehicle-availability-window"
              >
                {{ instructorAvailabilityTimeRange(slot) }}
              </span>
              <small>To podgląd publikacji, nie gwarancja braku konfliktu; zapis jazdy nadal wymaga serwerowego sprawdzenia.</small>
            </div>
            <div
              v-else-if="mobileInstructorViewport && mobileInstructorId && !mobileInstructorAvailabilityLoading && !instructorAvailabilityError"
              class="instructor-mobile-day-empty"
              role="status"
            >
              Brak opublikowanych dostępnych okien dla tego instruktora w wybranym dniu.
            </div>
            <div
              v-if="!mobileInstructorId"
              class="calendar-state"
            >
              Wybierz instruktora, aby zobaczyć jego plan dnia.
            </div>
            <div
              v-else-if="mobileInstructorDayItems.length"
              class="instructor-mobile-day-list"
            >
              <article
                v-for="item in mobileInstructorDayItems"
                :key="`${item.source_kind}-${item.source_id}`"
                class="instructor-mobile-day-item"
                :class="typeClass(item)"
                :aria-label="eventAccessibleLabel(item)"
              >
                <button
                  v-if="isFormalLesson(item) || isIndividualTheorySession(item)"
                  type="button"
                  class="instructor-mobile-day-open"
                  @click="openLesson(item)"
                >
                  <span>{{ eventMeta(item) }}</span>
                  <strong>{{ eventLabel(item) }} · {{ lessonStatus(item) }}</strong>
                  <small>{{ eventDetails(item) }}</small>
                </button>
                <div
                  v-else
                  class="instructor-mobile-day-open"
                >
                  <span>{{ eventMeta(item) }}</span>
                  <strong>{{ eventLabel(item) }}</strong>
                  <small>{{ eventDetails(item) }}</small>
                </div>
                <button
                  v-if="isFormalLesson(item) && item.status === 'planned'"
                  type="button"
                  class="instructor-mobile-day-edit"
                  :aria-label="'Edytuj jazdę: ' + eventLabel(item)"
                  @click="openLessonEditor(item)"
                >
                  Edytuj jazdę
                </button>
              </article>
            </div>
            <div
              v-else
              class="instructor-mobile-day-empty"
              data-testid="instructor-mobile-day-empty"
              role="status"
            >
              <strong>Brak jazd w tym dniu.</strong>
              <p>Możesz przejść do kolejnego dnia albo dodać jazdę w grafiku tygodniowym.</p>
            </div>
          </section>
          <section
            v-for="person in instructorWeekColumns"
            :key="person.id"
            class="instructor-week-column"
            data-testid="instructor-week-column"
          >
            <header class="instructor-week-heading">
              <strong>{{ person.first_name }} {{ person.last_name }}</strong>
              <span>Grafik tygodniowy</span>
              <small
                class="resource-week-workload"
                data-testid="instructor-week-workload"
              >
                Jazdy: {{ person.workload.total }} · zaplanowane: {{ person.workload.planned }} · zakończone: {{ person.workload.completed }} · {{ formatResourceWorkloadMinutes(person.workload.minutes) }}
              </small>
              <small
                v-if="person.documentWarnings.length"
                class="resource-document-warning"
                data-testid="staff-document-warning"
              >
                {{ person.documentWarnings.map(formatStaffDocumentWarning).join(' · ') }}
              </small>
            </header>
            <InstructorAvailabilityOverlay
              :instructor-id="person.id"
              :days="weekDays"
              :organization-timezone="organizationTimezone"
              @edit-weekly="openInstructorAvailability(person.id, 'weekly')"
              @edit-absences="openInstructorAvailability(person.id, 'absence')"
            />
            <section
              v-for="day in person.days"
              :key="day.key"
              class="instructor-week-day"
              :class="{ today: day.today }"
              @dragenter.prevent
              @dragover.capture="allowLessonDrop"
              @drop.capture="dropLesson($event, day.key, person.id)"
            >
              <div class="instructor-week-day-heading">
                <strong>{{ WEEKDAY_LABELS[(day.date.getUTCDay() + 6) % 7] }} · {{ formatDayNumber(day.date) }}</strong>
                <button
                  type="button"
                  class="quick-lesson"
                  :disabled="!instructorStartTime(day.date, person.id)"
                  :aria-label="'Dodaj jazdę: ' + person.first_name + ' ' + person.last_name + ' · ' + day.key"
                  @click="openInstructorLesson(day.date, person.id)"
                >
                  {{ instructorStartTime(day.date, person.id) ? '＋ Dodaj jazdę ' + instructorStartTime(day.date, person.id) : 'Brak wolnego okna' }}
                </button>
              </div>
              <article
                v-for="item in day.items"
                :key="`${item.source_kind}-${item.source_id}`"
                class="instructor-week-item"
                :class="typeClass(item)"
                :aria-label="eventAccessibleLabel(item)"
              >
                <button
                  v-if="isFormalLesson(item) || isIndividualTheorySession(item)"
                  type="button"
                  class="instructor-week-item-trigger"
                  :draggable="isFormalLesson(item) && item.status === 'planned'"
                  @dragstart="startLessonDrag($event, item)"
                  @dragend="finishLessonDrag($event)"
                  @click="openLesson(item)"
                >
                  <span>{{ eventMeta(item) }}</span>
                  <strong>{{ eventLabel(item) }} · {{ lessonStatus(item) }}</strong>
                  <small>{{ eventDetails(item) }}</small>
                </button>
                <div v-else>
                  <span>{{ eventMeta(item) }}</span>
                  <strong>{{ eventLabel(item) }}</strong>
                  <small>{{ eventDetails(item) }}</small>
                </div>
                <button
                  v-if="isFormalLesson(item) && item.status === 'planned'"
                  type="button"
                  class="instructor-week-edit"
                  :aria-label="'Edytuj / przesuń jazdę: ' + eventLabel(item)"
                  @click.stop="openLessonEditor(item)"
                >
                  Edytuj / przesuń
                </button>
              </article>
              <p
                v-if="day.items.length === 0"
                class="instructor-week-empty"
              >
                Brak jazd
              </p>
            </section>
          </section>
          <div
            v-if="instructorWeekColumns.length === 0"
            class="calendar-state"
          >
            Wybierz co najmniej jednego instruktora w filtrach, aby zobaczyć jego grafik.
          </div>
          <section class="instructor-week-column unassigned-week-column">
            <header class="instructor-week-heading">
              <strong>Bez instruktora</strong>
              <span>Wpisy nieprzypisane</span>
            </header>
            <section
              v-for="day in unassignedWeekDays"
              :key="day.key"
              class="instructor-week-day"
            >
              <div class="instructor-week-day-heading">
                <strong>{{ WEEKDAY_LABELS[(day.date.getUTCDay() + 6) % 7] }} · {{ formatDayNumber(day.date) }}</strong>
              </div>
              <article
                v-for="item in day.items"
                :key="`${item.source_kind}-${item.source_id}`"
                class="instructor-week-item"
                :class="typeClass(item)"
                :aria-label="eventAccessibleLabel(item)"
              >
                <span>{{ eventMeta(item) }}</span>
                <strong>{{ eventLabel(item) }}</strong>
                <small>{{ eventDetails(item) }}</small>
              </article>
              <p
                v-if="day.items.length === 0"
                class="instructor-week-empty"
              >
                Brak wpisów
              </p>
            </section>
          </section>
        </div>

        <section
          v-else
          class="day-view"
          data-testid="calendar-day-timeline"
        >
          <header class="day-timeline-header">
            <div>
              <strong>{{ periodLabel }}</strong>
              <span>{{ organizationTimezone }} · {{ Math.round(dayTimeline.durationMinutes / 60) }} h</span>
            </div>
            <button
              class="button primary"
              type="button"
              @click="openCreate(cursor)"
            >
              + Dodaj wpis
            </button>
          </header>
          <section
            v-if="dayTimeline.allDay.length > 0"
            class="day-timeline-all-day"
            aria-label="Wpisy całodniowe"
          >
            <strong>Cały dzień</strong>
            <span
              v-for="item in dayTimeline.allDay"
              :key="`${item.source_kind}-${item.source_id}`"
              class="calendar-chip"
              :class="typeClass(item)"
            >{{ eventLabel(item) }}</span>
          </section>
          <div class="day-timeline-scroll">
            <div
              class="day-timeline-canvas"
              :style="{ height: dayTimelineCanvasHeight + 'px' }"
            >
              <div
                v-for="tick in dayTimeline.ticks"
                :key="tick.key"
                class="day-timeline-row"
                :style="{ top: (tick.elapsedMinutes / dayTimeline.durationMinutes * 100) + '%' }"
              >
                <span class="day-timeline-time">{{ tick.label }}</span>
                <button
                  class="day-timeline-slot"
                  type="button"
                  :disabled="tick.ambiguous"
                  :aria-label="tick.ambiguous ? 'Godzina niejednoznaczna: ' + tick.label : 'Dodaj wpis od ' + tick.label"
                  :title="tick.ambiguous ? 'Wybierz inną godzinę — ta godzina występuje dwukrotnie.' : 'Dodaj wpis od ' + tick.label"
                  @click="openTimelineSlot(tick)"
                />
              </div>
              <div class="day-timeline-events">
                <article
                  v-for="position in dayTimeline.timed"
                  :key="`${position.event.source_kind}-${position.event.source_id}`"
                  class="day-timeline-event"
                  :class="typeClass(position.event)"
                  :style="{
                    top: position.top + '%',
                    height: position.height + '%',
                    left: position.left + '%',
                    width: position.width + '%',
                  }"
                >
                  <button
                    v-if="isFormalLesson(position.event) || isIndividualTheorySession(position.event)"
                    type="button"
                    class="day-timeline-event-trigger"
                    @click="openLesson(position.event)"
                  >
                    <strong>{{ eventLabel(position.event) }}</strong>
                    <span>{{ eventMeta(position.event) }} · {{ lessonStatus(position.event) }}</span>
                    <small>{{ eventDetails(position.event) }}</small>
                  </button>
                  <div
                    v-else
                    class="day-timeline-event-content"
                  >
                    <strong>{{ eventLabel(position.event) }}</strong>
                    <span>{{ eventMeta(position.event) }}</span>
                    <small>{{ eventDetails(position.event) }}</small>
                  </div>
                </article>
              </div>
            </div>
          </div>
          <p
            v-if="dayTimeline.timed.length === 0 && dayTimeline.allDay.length === 0"
            class="day-timeline-empty"
          >
            Brak wpisów w tym dniu. Wybierz godzinę na osi, aby dodać wydarzenie lub jazdę.
          </p>
        </section>
      </section>
    </div>

    <section
      v-if="dailyPlanOpen"
      class="daily-plan-print"
      role="dialog"
      aria-modal="true"
      aria-labelledby="daily-plan-title"
      tabindex="-1"
      data-testid="daily-plan-print"
    >
      <header class="daily-plan-header">
        <div>
          <p>OSK · plan pracy</p>
          <h2 id="daily-plan-title">
            Plan dnia · {{ dailyPlanDateLabel }}
          </h2>
          <small>Strefa czasowa: {{ organizationTimezone }} · {{ dailyPlanEvents.length }} wpisów</small>
        </div>
        <div class="daily-plan-actions">
          <button
            type="button"
            class="button ghost"
            @click="dailyPlanOpen = false"
          >
            Zamknij
          </button>
          <a
            class="button ghost"
            data-testid="download-daily-plan-pdf"
            :href="`/api/v1/calendar/day-plan.pdf?date=${encodeURIComponent(dailyPlanDate)}`"
            :download="`plan-dnia-${dailyPlanDate}.pdf`"
          >
            Pobierz PDF
          </a>
          <button
            type="button"
            class="button primary"
            data-testid="print-daily-plan"
            @click="printDailyPlan"
          >
            Drukuj / Zapisz PDF
          </button>
        </div>
      </header>
      <table
        class="daily-plan-table"
        aria-label="Wpisy kalendarza w wybranym dniu"
      >
        <thead>
          <tr>
            <th scope="col">
              Godzina
            </th>
            <th scope="col">
              Typ
            </th>
            <th scope="col">
              Wpis
            </th>
            <th scope="col">
              Kursant
            </th>
            <th scope="col">
              Instruktor
            </th>
            <th scope="col">
              Pojazd
            </th>
            <th scope="col">
              Miejsce
            </th>
            <th scope="col">
              Status
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="item in dailyPlanEvents"
            :key="item.id"
            data-testid="daily-plan-row"
          >
            <td>{{ eventMeta(item) }}</td>
            <td>{{ item.event_type === 'driving_lesson' ? 'Jazda' : item.event_type === 'important_date' ? 'Ważna data' : 'Wydarzenie' }}</td>
            <td>{{ eventLabel(item) }}</td>
            <td>{{ item.student_id ? studentMap.get(item.student_id) ?? 'Nieznany kursant' : '—' }}</td>
            <td>{{ item.instructor_id ? staffMap.get(item.instructor_id) ?? 'Nieznany instruktor' : '—' }}</td>
            <td>{{ item.vehicle_id ? vehicleMap.get(item.vehicle_id) ?? 'Nieznany pojazd' : '—' }}</td>
            <td>{{ item.location_id ? locationMap.get(item.location_id) ?? 'Nieznana lokalizacja' : item.custom_meeting_place ?? '—' }}</td>
            <td>{{ dailyPlanStatus(item) }}</td>
          </tr>
          <tr v-if="dailyPlanEvents.length === 0">
            <td
              colspan="8"
              class="daily-plan-empty"
            >
              Brak wpisów w wybranym dniu.
            </td>
          </tr>
        </tbody>
      </table>
      <footer class="daily-plan-footer">
        Wygenerowano z bieżącego kalendarza OSK. Plan obejmuje wpisy dnia niezależnie od filtrów widoku.
      </footer>
    </section>

    <DrivingScheduleProposalPanel
      :organization-timezone="organizationTimezone"
      :students="students"
      :instructors="staff"
      :vehicles="vehicles"
      :locations="locations"
      :initial-student-id="initialStudentId"
      @accepted="loadEvents"
    />

    <BulkDrivingLessonReassignPanel
      v-if="bulkReassignOpen"
      :events="events"
      :initial-selected-ids="dispatchBulkSelectionScope ?? undefined"
      :selection-scope-ids="dispatchBulkSelectionScope ?? undefined"
      :instructors="staff"
      :vehicles="vehicles"
      :locations="locations"
      :organization-timezone="organizationTimezone"
      @close="closeWorkspacePanel('bulk-reassign')"
      @saved="onBulkReassignSaved"
    />

    <BulkDrivingLessonCancelPanel
      v-if="bulkCancelOpen"
      :events="events"
      :initial-selected-ids="dispatchBulkSelectionScope ?? undefined"
      :selection-scope-ids="dispatchBulkSelectionScope ?? undefined"
      :organization-timezone="organizationTimezone"
      @close="closeWorkspacePanel('bulk-cancel')"
      @saved="onBulkCancelSaved"
    />

    <BulkDrivingLessonReschedulePanel
      v-if="bulkRescheduleOpen"
      :events="events"
      :initial-selected-ids="dispatchBulkSelectionScope ?? undefined"
      :selection-scope-ids="dispatchBulkSelectionScope ?? undefined"
      :students="students"
      :instructors="staff"
      :vehicles="vehicles"
      :locations="locations"
      :organization-timezone="organizationTimezone"
      @close="closeWorkspacePanel('bulk-reschedule')"
      @saved="onBulkRescheduleSaved"
    />

    <RecurringDrivingLessonSeriesEditor
      :organization-timezone="organizationTimezone"
      :students="students"
      :instructors="staff"
      :vehicles="vehicles"
      :locations="locations"
      @created="loadEvents"
    />

    <RecurringDrivingLessonSeriesManager
      :organization-timezone="organizationTimezone"
      :instructors="staff"
      :vehicles="vehicles"
      :locations="locations"
      @updated="loadEvents"
    />

    <CalendarLessonEditor
      v-if="editingLesson"
      :key="editingLesson.source_id"
      :organization-timezone="organizationTimezone"
      :lesson="editingLesson"
      :students="students"
      :staff="staff"
      :vehicles="vehicles"
      :locations="locations"
      :drop-target="lessonDropTarget"
      @close="editingLesson = null; lessonDropTarget = null"
      @saved="loadEvents"
    />

    <QuickNextLessonPanel
      v-if="quickNextStudentId"
      :student-id="quickNextStudentId"
      :initial-course-id="quickNextCourseId ?? undefined"
      :students="students"
      :instructors="staff"
      :vehicles="vehicles"
      :organization-timezone="organizationTimezone"
      @close="quickNextStudentId = null"
      @choose="chooseQuickNextLesson"
    />

    <CalendarGeneralEventDrawer
      v-if="selectedGeneralEvent"
      :event-id="selectedGeneralEvent.source_id"
      :organization-timezone="organizationTimezone"
      :students="students"
      :staff="staff"
      :vehicles="vehicles"
      :locations="locations"
      @close="selectedGeneralEvent = null"
      @edit="editGeneralEvent"
      @changed="loadEvents"
    />

    <TrainingSessionDrawer
      v-if="selectedLesson"
      :key="selectedLesson.source_id"
      :organization-timezone="organizationTimezone"
      :session-id="selectedLesson.source_id"
      :title="eventLabel(selectedLesson)"
      :details="eventDetails(selectedLesson)"
      :editable="selectedLesson.status === 'planned'"
      @close="selectedLesson = null"
      @edit="openLessonEditor(selectedLesson)"
      @schedule-next="openQuickNextLesson(selectedLesson.student_id)"
      @fill-waitlist="fillCancelledSlotFromWaitlist"
      @changed="loadEvents"
    />

    <div
      v-if="drawerOpen"
      class="drawer-backdrop"
      @click.self="closeDrawer"
    >
      <section
        class="event-drawer"
        role="dialog"
        aria-modal="true"
        aria-labelledby="calendar-create-title"
        tabindex="-1"
      >
        <header class="drawer-header">
          <div>
            <span class="section-kicker">Kalendarz</span>
            <h2 id="calendar-create-title">
              {{ editingGeneralEvent ? 'Edytuj wydarzenie' : 'Dodaj wydarzenie' }}
            </h2>
          </div>
          <button
            class="close-button"
            type="button"
            aria-label="Zamknij"
            @click="closeDrawer"
          >
            ×
          </button>
        </header>

        <form
          class="event-form"
          @submit.prevent="saveEvent"
        >
          <p
            v-if="notice"
            class="form-note full"
            role="status"
            data-testid="calendar-form-notice"
          >
            {{ notice }}
          </p>
          <p
            v-if="error"
            class="form-note full calendar-form-error"
            role="alert"
            data-testid="calendar-form-error"
          >
            {{ error }}
          </p>
          <label class="full">
            Rodzaj wydarzenia *
            <select
              v-model="form.event_type"
              :disabled="Boolean(editingGeneralEvent)"
              required
            >
              <option value="general_event">Wydarzenie</option>
              <option value="driving_lesson">Jazda</option>
            </select>
          </label>

          <label class="full">
            Nazwa wydarzenia (opcjonalnie)
            <input
              v-model="form.name"
              maxlength="255"
            >
          </label>

          <label>
            Data rozpoczęcia *
            <input
              v-model="form.start_date"
              type="date"
              required
            >
          </label>

          <label>
            Godzina *
            <input
              v-model="form.start_time"
              type="time"
              required
            >
          </label>

          <label class="full">
            Ilość godzin
            <input
              v-model="form.duration"
              inputmode="numeric"
              placeholder="01:00"
              pattern="\d{1,2}:\d{2}"
            >
            <small>{{ form.event_type === 'driving_lesson' ? 'Format GG:MM. Jazda: od 00:15 do 04:00.' : 'Format GG:MM.' }}</small>
          </label>

          <label class="full">
            Kursant (opcjonalnie)
            <select v-model="form.student_id">
              <option value="">Nie przypisuj</option>
              <option
                v-for="item in activeStudents"
                :key="item.id"
                :value="item.id"
              >
                {{ item.first_name }} {{ item.last_name }}
              </option>
            </select>
          </label>

          <label
            v-if="form.event_type === 'driving_lesson' && form.student_id"
            class="full"
          >
            Kurs *
            <select
              v-model="form.course_enrollment_id"
              :disabled="courseLoading || studentCourses.length === 0"
              required
            >
              <option
                value=""
                disabled
              >
                Wybierz aktywny kurs
              </option>
              <option
                v-for="course in studentCourses"
                :key="course.id"
                :value="course.id"
              >
                {{ course.driving_category_code }} · {{ course.training_type === 'basic' ? 'Podstawowe' : 'Uzupełniające' }} · od {{ formatCalendarDateKey(course.started_at.slice(0, 10)) }}
              </option>
            </select>
          </label>
          <p
            v-if="courseLoading"
            class="form-note full"
            role="status"
          >
            Wczytywanie aktywnych kursów kursanta…
          </p>
          <p
            v-else-if="courseLoadError"
            class="form-note full"
            role="alert"
          >
            {{ courseLoadError }}
          </p>
          <p
            v-else-if="form.event_type === 'driving_lesson' && form.student_id && studentCourses.length === 0"
            class="form-note full"
            role="status"
          >
            Kursant nie ma aktywnego kursu, do którego można przypisać jazdę.
          </p>
          <p
            v-else-if="form.event_type === 'driving_lesson' && studentCourses.length > 1 && !form.course_enrollment_id"
            class="form-note full"
            role="status"
          >
            Wybierz kategorię kursu. System nie wybiera automatycznie pierwszego ani najnowszego kursu.
          </p>

          <label class="full">
            Instruktor (opcjonalnie)
            <select v-model="form.instructor_id">
              <option value="">Nie przypisuj</option>
              <option
                v-for="item in activeStaff"
                :key="item.id"
                :value="item.id"
              >
                {{ item.first_name }} {{ item.last_name }} · {{ item.email }}
              </option>
            </select>
          </label>

          <label class="full">
            Pojazd (opcjonalnie)
            <select v-model="form.vehicle_id">
              <option value="">Nie przypisuj</option>
              <option
                v-for="item in activeVehicles"
                :key="item.id"
                :value="item.id"
              >
                {{ item.make }} {{ item.model }} · {{ item.registration_number }}
              </option>
            </select>
          </label>

          <div class="full meeting-field">
            <label>
              Miejsce spotkania (opcjonalnie)
              <select
                v-if="!customMeetingPlaceMode"
                v-model="form.location_id"
              >
                <option value="">Nie przypisuj</option>
                <option
                  v-for="item in activeLocations"
                  :key="item.id"
                  :value="item.id"
                >
                  {{ item.name }} · {{ item.street_and_number }}
                </option>
              </select>
              <input
                v-else
                v-model="form.custom_meeting_place"
                maxlength="255"
                placeholder="Wpisz miejsce spotkania"
              >
            </label>
            <button
              class="meeting-toggle"
              type="button"
              @click="setMeetingPlaceMode(!customMeetingPlaceMode)"
            >
              {{ customMeetingPlaceMode ? 'Wróć' : 'Inne?' }}
            </button>
          </div>

          <p
            v-if="form.event_type === 'driving_lesson'"
            class="form-note full"
          >
            Jazda jest zapisywana jako formalna sesja praktyczna. System sprawdzi kurs, instruktora i konflikty zasobów przy zapisie.
          </p>

          <section
            v-if="form.event_type === 'driving_lesson'"
            class="resource-preflight full"
            data-testid="calendar-resource-preflight"
            aria-live="polite"
          >
            <strong>Podgląd dostępności zasobów</strong>
            <p v-if="resourceAvailabilityPreview.state === 'incomplete'">
              Wybierz aktywny kurs, instruktora, datę, godzinę i poprawny czas trwania, aby sprawdzić dostępność.
            </p>
            <p
              v-else-if="resourceAvailabilityPreview.state === 'loading'"
              role="status"
            >
              Sprawdzanie dostępności kursanta i zasobów na serwerze…
            </p>
            <p
              v-else-if="resourceAvailabilityPreview.state === 'unavailable'"
              role="alert"
            >
              {{ resourceAvailabilityPreview.error }} Zapis nadal wykona własną atomową kontrolę konfliktów.
            </p>
            <template v-else-if="resourceAvailabilityPreview.state === 'conflict'">
              <p class="resource-preflight-warning">
                Serwer wykrył {{ resourceAvailabilityPreview.conflicts.length }} nakładających się zajętości:
              </p>
              <ul>
                <li
                  v-for="(conflict, index) in resourceAvailabilityPreview.conflicts"
                  :key="conflict.resource + '-' + conflict.source_kind + '-' + index"
                >
                  {{ resourceLabel(conflict.resource) }} · {{ formatTime(conflict.starts_at) }}–{{ formatTime(conflict.ends_at) }} ({{ conflictSourceLabel(conflict.source_kind) }})
                </li>
              </ul>
            </template>
            <p
              v-else-if="resourceAvailabilityPreview.state === 'available'"
              role="status"
            >
              Serwer nie wykrył obecnie konfliktu dla wybranego kursanta i zasobów.
            </p>
            <div
              v-if="resourceAvailabilityPreview.blockers.length"
              class="resource-preflight-warning"
              role="alert"
              data-testid="resource-document-blockers"
            >
              <strong>Blokada zapisu — wymagane dokumenty są nieważne:</strong>
              <ul>
                <li
                  v-for="item in resourceAvailabilityPreview.blockers"
                  :key="item.resource + '-' + item.document_type"
                >
                  {{ item.message }}
                </li>
              </ul>
            </div>
            <div
              v-if="resourceAvailabilityPreview.warnings.length"
              class="resource-preflight-notice"
              role="status"
              data-testid="resource-document-warnings"
            >
              <strong>Ostrzeżenie — dokumenty wkrótce wygasną:</strong>
              <ul>
                <li
                  v-for="item in resourceAvailabilityPreview.warnings"
                  :key="item.resource + '-' + item.document_type"
                >
                  {{ item.message }}
                </li>
              </ul>
            </div>
            <small>
              Podgląd serwerowy sprawdza konflikty oraz ważność zapisanych dokumentów. Wygasły wymagany dokument blokuje zapis również po stronie serwera; ostrzeżenie nie blokuje. Nie rezerwuje zasobów ani nie gwarantuje dostępności. Preflight jest tylko podglądem — zapis ponownie waliduje warunki atomowo.
            </small>
          </section>

          <div class="drawer-actions full">
            <button
              class="button ghost"
              type="button"
              @click="closeDrawer"
            >
              Anuluj
            </button>
            <button
              class="button primary"
              type="submit"
              :disabled="saving || courseLoading || (form.event_type === 'driving_lesson' && (Boolean(form.student_id) && !form.course_enrollment_id || (resourceAvailabilityPreview.blocked || resourceAvailabilityPreview.state === 'loading')))"
            >
              {{ saving ? 'Zapisywanie…' : editingGeneralEvent ? 'Zapisz zmiany' : 'Zapisz' }}
            </button>
          </div>
        </form>
      </section>
    </div>
  </main>
</template>

<style scoped>
.calendar-event-legend ul { display: grid; gap: 8px; margin: 10px 0; padding: 0; list-style: none; }
.calendar-event-legend li { display: flex; align-items: center; gap: 9px; font-size: 12px; color: #374151; }
.calendar-event-legend small { display: block; color: #6b7280; font-size: 11px; line-height: 1.45; }
.availability-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.resource-preflight{display:grid;gap:6px;padding:12px;border:1px solid #d1d5db;border-radius:8px;background:#f9fafb;font-size:13px;line-height:1.45}
.resource-preflight p{margin:0}.resource-preflight ul{margin:0;padding-left:20px}.resource-preflight-warning{color:#991b1b;font-weight:700}.resource-preflight-notice{padding:10px;border:1px solid #f59e0b;border-radius:8px;background:#fffbeb;color:#92400e}.resource-preflight small{color:#6b7280}

.calendar-search,.calendar-status-filter,.calendar-date-jump{display:grid;gap:4px;font-size:12px;color:#6b7280}.calendar-search input,.calendar-status-filter select,.calendar-date-jump input{min-height:36px;border:1px solid #d1d5db;border-radius:6px;padding:6px 9px}.calendar-date-jump-button{align-self:end;min-height:36px}
.calendar-workspace {
  max-width: 1560px;
  margin: 0 auto;
  padding: 28px;
  color: #1f2937;
}

.page-header,
.calendar-toolbar,
.filter-heading,
.select-actions,
.drawer-header,
.drawer-actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.page-header {
  margin-bottom: 20px;
}

.page-header h1,
.drawer-header h2,
.filter-section h2 {
  margin: 0;
}

.page-header h1 {
  font-size: clamp(28px, 3vw, 42px);
  letter-spacing: -0.04em;
}

.page-header p {
  margin: 6px 0 0;
  color: #6b7280;
}

.section-kicker {
  display: block;
  margin-bottom: 4px;
  color: #8a6a11;
  font-size: 12px;
  font-weight: 800;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}

.calendar-layout--single { grid-template-columns: minmax(0, 1fr); }

.calendar-layout {
  display: grid;
  grid-template-columns: 250px minmax(0, 1fr);
  gap: 18px;
  align-items: start;
}

.calendar-sidebar,
.calendar-card,
.event-drawer {
  border: 1px solid #e5e7eb;
  background: #fff;
  border-radius: 16px;
  box-shadow: 0 8px 28px rgb(15 23 42 / 5%);
}

.calendar-sidebar {
  overflow: hidden;
}

.filter-section {
  padding: 16px;
  border-bottom: 1px solid #eef0f2;
}

.filter-section:last-child {
  border-bottom: 0;
}

.filter-section h2 {
  font-size: 14px;
}

.filter-heading a {
  color: #78600f;
  font-size: 12px;
  font-weight: 700;
  text-decoration: none;
}

.select-actions {
  justify-content: flex-start;
  margin: 9px 0;
}

.select-actions button,
.period-nav button,
.view-switch button,
.week-day-heading,
.day-create,
.meeting-toggle,
.close-button {
  border: 0;
  background: transparent;
  color: #4b5563;
  cursor: pointer;
  font: inherit;
}

.select-actions button {
  padding: 0;
  color: #6b7280;
  font-size: 11px;
}

.check-row {
  display: grid;
  grid-template-columns: auto auto 1fr;
  gap: 8px;
  align-items: center;
  min-height: 30px;
  font-size: 13px;
}

.check-row.resource {
  grid-template-columns: auto 1fr;
}

.check-row.resource small {
  grid-column: 2;
  margin-top: -5px;
  color: #9ca3af;
}

.filter-dot {
  width: 8px;
  height: 8px;
  border-radius: 999px;
  background: #d1d5db;
}

.filter-dot.general,
.calendar-chip.general {
  border-left-color: #8b8f97;
}

.filter-dot.drive,
.calendar-chip.drive {
  border-left-color: #d3a51f;
}

 .filter-dot.important,
.calendar-chip.important {
  border-left-color: #b7791f;
}

.filter-dot.theory,
.calendar-chip.theory {
  border-left-color: #0f766e;
}

.filter-dot.general { background: #8b8f97; }
.filter-dot.drive { background: #d3a51f; }
.filter-dot.important { background: #b7791f; }
.filter-dot.theory { background: #0f766e; }

.empty-filter {
  margin: 8px 0 0;
  color: #9ca3af;
  font-size: 12px;
}

.calendar-card {
  min-width: 0;
  overflow: hidden;
}

.calendar-toolbar {
  min-height: 68px;
  padding: 12px 16px;
  border-bottom: 1px solid #e5e7eb;
}

.period-nav,
.view-switch {
  display: flex;
  gap: 6px;
}

.period-nav button,
.view-switch button {
  min-height: 36px;
  padding: 0 12px;
  border: 1px solid #e5e7eb;
  border-radius: 9px;
  background: #fff;
}

.view-switch button.active {
  border-color: #d7b23b;
  background: #fff9e8;
  color: #6c550b;
  font-weight: 700;
}

.period-label {
  text-transform: capitalize;
}

.weekday-row,
.month-grid,
.week-grid {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
}

.weekday-row {
  border-bottom: 1px solid #e5e7eb;
  background: #fafafa;
}

.weekday-row span {
  padding: 9px;
  color: #6b7280;
  font-size: 12px;
  font-weight: 700;
  text-align: center;
}

.month-day {
  min-height: 136px;
  padding: 8px;
  overflow: hidden;
  border: 0;
  border-right: 1px solid #eef0f2;
  border-bottom: 1px solid #eef0f2;
  background: #fff;
  color: inherit;
  cursor: default;
  text-align: left;
}

.month-day.muted {
  background: #fafafa;
  color: #a3a3a3;
}

.month-day.today,
.week-day.today {
  background: #fffdf5;
}

.day-number {
  display: inline-flex;
  width: 25px;
  height: 25px;
  margin-bottom: 6px;
  align-items: center;
  justify-content: center;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
}

.today .day-number {
  background: #efc54f;
  color: #2b2515;
}

.calendar-chip {
  display: block;
  margin: 3px 0;
  padding: 4px 6px;
  overflow: hidden;
  border-left: 3px solid #9ca3af;
  border-radius: 6px;
  background: #f7f7f6;
  font-size: 11px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.day-number {
  border: 0;
  background: transparent;
  cursor: pointer;
}

.lesson-trigger {
  width: 100%;
  border-top: 0;
  border-right: 0;
  border-bottom: 0;
  cursor: pointer;
  text-align: left;
}

.lesson-action {
  border: 0;
  padding: 4px 0;
  background: transparent;
  color: #78600f;
  cursor: pointer;
  text-align: left;
  font-weight: 600;
}

.calendar-chip b {
  margin-right: 4px;
  font-weight: 700;
}

.more-items {
  color: #6b7280;
  font-size: 11px;
}

.week-grid {
  min-height: 620px;
}

.week-timeline-board { display:grid; grid-template-columns:repeat(7,minmax(210px,1fr)); gap:8px; width:100%; min-width:0; padding:14px; overflow-x:auto; overscroll-behavior-inline:contain; }
.week-timeline-day { min-width:210px; overflow:hidden; border:1px solid #e5e7eb; border-radius:10px; background:#fff; }
.week-timeline-day.today { background:#fffdf5; }
.week-timeline-day-heading { position:sticky; top:0; z-index:3; display:flex; align-items:center; justify-content:space-between; gap:6px; padding:9px; border-bottom:1px solid #e5e7eb; background:#fafafa; }
.week-timeline-day-heading button { display:flex; align-items:center; gap:8px; border:0; padding:0; background:transparent; color:inherit; cursor:pointer; font:inherit; }
.week-timeline-day-heading span,.week-timeline-day-heading small { color:#6b7280; font-size:11px; }
.week-timeline-scroll { max-height:72vh; overflow:auto; overscroll-behavior:contain; }
.week-timeline-canvas { position:relative; min-width:210px; background:#fff; user-select:none; }
.week-timeline-canvas .day-timeline-time { left:5px; width:48px; font-size:10px; }
.week-timeline-canvas .day-timeline-slot { left:58px; width:calc(100% - 58px); }
.week-timeline-canvas .day-timeline-events { left:58px; right:4px; }
.week-timeline-canvas .day-timeline-event { padding:4px; font-size:10px; }
.week-timeline-canvas .day-timeline-event span,.week-timeline-canvas .day-timeline-event small { font-size:9px; }
.week-timeline-all-day { display:grid; gap:3px; padding:6px; border-bottom:1px solid #e5e7eb; font-size:10px; }
.week-timeline-empty { padding:8px; color:#9ca3af; font-size:10px; text-align:center; }

.student-week-workspace { padding: 18px; }
.student-week-summary { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:flex-start; gap:18px; margin-bottom:16px; }
.student-week-summary h2 { margin:0 0 5px; font-size:22px; }
.student-week-summary p { margin:0; color:#6b7280; font-size:12px; }
.student-week-metrics { display:flex; flex-wrap:wrap; gap:8px; }
.student-week-metrics div { display:grid; gap:3px; min-width:90px; padding:9px 12px; border:1px solid #e5e7eb; border-radius:9px; background:#fafafa; }
.student-week-metrics strong { font-size:18px; }
.student-week-metrics span { color:#6b7280; font-size:11px; }
.student-week-board { display:grid; grid-template-columns:repeat(7,minmax(150px,1fr)); gap:8px; overflow-x:auto; }
.student-week-day { min-width:150px; min-height:240px; padding:10px; border:1px solid #e5e7eb; border-radius:10px; background:#fff; }
.student-week-day.today { background:#fffdf5; }
.student-week-day > header { display:flex; justify-content:space-between; gap:6px; margin-bottom:10px; font-size:12px; }
.student-week-day > header span { color:#6b7280; white-space:nowrap; }
.student-week-item { margin:6px 0; padding:8px; border-left:3px solid #d3a51f; border-radius:7px; background:#faf8ef; font-size:12px; }
.student-week-item > button,.student-week-item > div { display:grid; gap:4px; width:100%; border:0; padding:0; background:transparent; color:inherit; text-align:left; }
.student-week-item > button { cursor:pointer; font:inherit; }
.student-week-item span,.student-week-item small { color:#6b7280; font-size:11px; }
.instructor-week-board {
  display: grid;
  grid-auto-columns: minmax(250px, 1fr);
  grid-auto-flow: column;
  gap: 12px;
  min-height: 620px;
  padding: 14px;
  overflow-x: auto;
  overscroll-behavior-inline: contain;
}


.instructor-mobile-day { display: none; }
.instructor-mobile-day-header { display: grid; gap: 10px; padding: 12px; border: 1px solid #dfe3e8; border-radius: 12px; background: #fff; }
.instructor-mobile-day-header > label { display: grid; gap: 5px; font-size: 12px; font-weight: 700; }
.instructor-mobile-day-header select { min-height: 44px; width: 100%; padding: 0 10px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; font: inherit; }
.instructor-mobile-day-navigation { display: flex; align-items: center; justify-content: space-between; gap: 7px; }
.instructor-mobile-day-navigation strong { flex: 1; text-align: center; text-transform: capitalize; font-size: 13px; }
.instructor-mobile-day-navigation button { min-width: 44px; min-height: 44px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; font: inherit; font-size: 18px; }
.instructor-mobile-day-navigation .instructor-mobile-today { padding: 0 10px; font-size: 12px; }
.instructor-mobile-day-metrics { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; }
.instructor-mobile-day-metrics > div { display: grid; gap: 3px; min-width: 0; padding: 9px 7px; border: 1px solid #e2e8f0; border-radius: 8px; background: #fff; text-align: center; }
.instructor-mobile-day-metrics strong { font-size: 16px; font-variant-numeric: tabular-nums; }
.instructor-mobile-day-metrics span { color: #64748b; font-size: 10px; }
.instructor-mobile-day-list { display: grid; gap: 8px; }
.instructor-mobile-day-item { display: grid; gap: 8px; padding: 12px; border: 1px solid #dfe3e8; border-left: 4px solid #d3a51f; border-radius: 10px; background: #fff; }
.instructor-mobile-day-open { display: grid; gap: 5px; width: 100%; border: 0; padding: 0; background: transparent; color: inherit; text-align: left; font: inherit; }
button.instructor-mobile-day-open { cursor: pointer; }
.instructor-mobile-day-open span, .instructor-mobile-day-open small { color: #64748b; font-size: 12px; }
.instructor-mobile-day-open strong { font-size: 14px; }
.instructor-mobile-day-edit { min-height: 44px; padding: 0 12px; border: 1px solid #cbd5e1; border-radius: 8px; background: #f8fafc; font: inherit; font-weight: 700; }
.instructor-mobile-day-empty { padding: 24px 12px; border: 1px dashed #cbd5e1; border-radius: 10px; background: #fff; text-align: center; }
.instructor-mobile-day-empty p { margin: 6px 0 0; color: #64748b; font-size: 12px; }


.calendar-dispatch-board {
  display: grid;
  gap: 16px;
  padding: 16px;
  min-width: 0;
}

.dispatch-drag-hint {
  margin: 0;
  color: #64748b;
  font-size: 12px;
}

.dispatch-resource-lane {
  transition: border-color 120ms ease, background-color 120ms ease;
}

.dispatch-resource-lane:hover {
  border-color: #94a3b8;
}

.dispatch-lesson-open[draggable="true"] {
  cursor: grab;
}

.dispatch-lesson-open[draggable="true"]:active {
  cursor: grabbing;
}

.dispatch-summary {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 8px;
}

.dispatch-summary > div {
  display: grid;
  gap: 4px;
  padding: 12px;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #fff;
}

.dispatch-summary strong {
  font-size: 22px;
  font-variant-numeric: tabular-nums;
}

.dispatch-summary span,
.dispatch-resource header span {
  color: #64748b;
  font-size: 12px;
}

.dispatch-unassigned,
.dispatch-resource-group,
.dispatch-bulk-completion {
  display: grid;
  gap: 10px;
  min-width: 0;
}

.dispatch-unassigned > header,
.dispatch-resource-group > h3,
.dispatch-bulk-completion > header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin: 0;
  font-size: 15px;
}

.dispatch-unassigned > header span {
  color: #a16207;
  font-size: 12px;
  font-weight: 700;
}

.dispatch-unassigned-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.dispatch-unassigned-filters button {
  min-height: 36px;
  padding: 6px 10px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #fff;
  color: #334155;
  font: inherit;
  font-size: 12px;
  cursor: pointer;
}

.dispatch-unassigned-filters button[aria-pressed="true"] {
  border-color: #9a7a18;
  background: #fff8df;
  color: #59470d;
  font-weight: 700;
}

.dispatch-unassigned-filters button:focus-visible {
  outline: 3px solid #2563eb;
  outline-offset: 2px;
}

.dispatch-bulk-completion {
  padding: 12px;
  border: 1px solid #dbe3ec;
  border-radius: 12px;
  background: #fff;
}

.dispatch-bulk-completion > p,
.dispatch-bulk-completion-confirm p {
  margin: 0;
  color: #475569;
  font-size: 13px;
}

.dispatch-bulk-completion-list { display: grid; gap: 8px; }
.dispatch-bulk-completion-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(140px, 190px);
  gap: 12px;
  align-items: center;
  padding: 8px 0;
  border-bottom: 1px solid #e2e8f0;
}
.dispatch-bulk-completion-row > label:first-child { display: flex; align-items: flex-start; gap: 8px; min-width: 0; }
.dispatch-bulk-completion-row small { display: block; color: #64748b; }
.dispatch-bulk-completion-row > label:last-child { display: grid; gap: 4px; font-size: 12px; }
.dispatch-bulk-completion-actions,
.dispatch-bulk-completion-confirm { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-top: 12px; }
.dispatch-bulk-completion-confirm { width: 100%; padding: 12px; border: 1px solid #dbe3ec; border-radius: 10px; background: #f8fafc; }
.dispatch-bulk-completion-confirm p { flex-basis: 100%; }
.dispatch-bulk-completion-row input,
.dispatch-bulk-completion-row select { min-width: 0; }

.dispatch-resource-columns {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
  align-items: start;
}

.dispatch-mobile-resource-switch {
  display: none;
  gap: 8px;
  margin: 0 0 10px;
}
.dispatch-mobile-resource-switch button {
  min-width: 0;
  min-height: 44px;
  flex: 1 1 0;
  padding: 8px 10px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #fff;
  color: #334155;
  font: inherit;
  font-weight: 700;
}
.dispatch-mobile-resource-switch button[aria-pressed="true"] {
  border-color: #9a7a18;
  background: #fff8df;
  color: #4a3b0b;
}
.dispatch-mobile-resource-switch button:focus-visible {
  outline: 3px solid #2563eb;
  outline-offset: 2px;
}

.dispatch-resource-group {
  padding: 12px;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  background: #f8fafc;
}

.dispatch-resource {
  display: grid;
  gap: 8px;
  min-width: 0;
  padding: 10px;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #fff;
}

.dispatch-resource > header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: 4px 8px;
  min-width: 0;
}

.dispatch-resource > header strong {
  flex: 1 1 100%;
  min-width: 0;
  overflow-wrap: anywhere;
  font-size: 13px;
}

.dispatch-resource > header span {
  min-width: 0;
  overflow-wrap: anywhere;
}

.dispatch-resource-list {
  display: grid;
  gap: 6px;
}

.dispatch-lesson {
  display: grid;
  gap: 6px;
  min-width: 0;
  padding: 9px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #fff;
}

.dispatch-lesson-warning {
  border-left: 4px solid #d3a51f;
}

.dispatch-lesson-warning[draggable="true"] {
  -webkit-user-drag: element;
  user-select: none;
  cursor: grab;
}

.dispatch-lesson-warning[draggable="true"]:active {
  cursor: grabbing;
}

.dispatch-lesson-open {
  display: grid;
  gap: 4px;
  width: 100%;
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  text-align: left;
  font: inherit;
  cursor: pointer;
}

.dispatch-lesson-open span,
.dispatch-lesson-open small {
  color: #64748b;
  font-size: 11px;
}

.dispatch-lesson-open strong {
  font-size: 13px;
}

.dispatch-missing {
  color: #92400e;
  font-size: 11px;
  font-weight: 700;
}

 .dispatch-edit {
  min-height: 44px;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 7px;
  background: #f8fafc;
  font: inherit;
  font-size: 12px;
  font-weight: 700;
}

.dispatch-resource-empty {
  margin: 0;
  padding: 12px;
  color: #64748b;
  font-size: 12px;
  text-align: center;
}

@media (max-width: 760px) {
  .dispatch-summary {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .dispatch-mobile-resource-switch {
    display: flex;
  }

  .dispatch-resource-columns {
    grid-template-columns: minmax(0, 1fr);
  }

  .dispatch-resource-group-mobile-hidden {
    display: none;
  }

  .dispatch-bulk-completion-row { grid-template-columns: minmax(0, 1fr); }
}


.weekly-dispatch-board { display:grid; gap:16px; min-width:0; padding:16px; }
.weekly-dispatch-summary { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:8px; }
.weekly-dispatch-summary > div { display:grid; gap:4px; padding:12px; border:1px solid #e2e8f0; border-radius:10px; background:#fff; }
.weekly-dispatch-bulk-actions { display:grid; gap:8px; padding:12px; border:1px solid #d6dee8; border-radius:10px; background:#fff; }
.weekly-dispatch-bulk-actions > header,.weekly-dispatch-bulk-actions-buttons { display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
.weekly-dispatch-bulk-actions h3 { margin:0; font-size:14px; }
.weekly-dispatch-bulk-actions p { margin:0; color:#475569; font-size:12px; }
.weekly-dispatch-bulk-actions-buttons button { min-height:40px; }
.weekly-dispatch-lesson-select { display:flex; align-items:center; gap:6px; min-height:32px; font-size:11px; color:#475569; }
.weekly-dispatch-lesson-select input { width:18px; height:18px; }
.weekly-dispatch-summary strong { font-size:22px; font-variant-numeric:tabular-nums; }
.weekly-dispatch-summary span,.weekly-dispatch-resource header span { color:#64748b; font-size:12px; }
.weekly-dispatch-queue,.weekly-dispatch-perspectives > section { display:grid; gap:10px; min-width:0; }
.weekly-dispatch-queue > header,.weekly-dispatch-resource > header { display:flex; justify-content:space-between; align-items:center; gap:8px; }
.weekly-dispatch-queue h3,.weekly-dispatch-perspectives h3 { margin:0; }
.weekly-dispatch-perspectives { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:14px; align-items:start; }
.weekly-dispatch-resource { display:grid; gap:8px; padding:10px; border:1px solid #e2e8f0; border-radius:10px; background:#fff; min-width:0; }
.dispatch-resource-toolbar,.weekly-dispatch-resource-toolbar { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:8px; }
.dispatch-resource-toolbar h3,.weekly-dispatch-resource-toolbar h3 { margin:0; font-size:15px; }
.dispatch-resource-toolbar label,.weekly-dispatch-resource-toolbar label { display:flex; align-items:center; gap:7px; color:#475569; font-size:12px; }
.dispatch-resource-toolbar select,.weekly-dispatch-resource-toolbar select { min-height:36px; max-width:100%; border:1px solid #cbd5e1; border-radius:7px; padding:5px 8px; background:#fff; color:#0f172a; font:inherit; }
.dispatch-resource-toolbar select:focus-visible,.weekly-dispatch-resource-toolbar select:focus-visible { outline:3px solid #2563eb; outline-offset:2px; }
.weekly-dispatch-days { display:grid; grid-template-columns:repeat(7,minmax(115px,1fr)); gap:5px; overflow-x:auto; overscroll-behavior-inline:contain; }
.weekly-dispatch-day { min-width:115px; padding:7px; border:1px solid #e2e8f0; border-radius:8px; background:#f8fafc; }
.weekly-dispatch-day h4 { margin:0 0 4px; font-size:12px; }
.weekly-dispatch-day-summary { display:block; min-height:28px; margin-bottom:6px; color:#64748b; font-size:10px; line-height:1.35; }
.weekly-dispatch-day p { margin:8px 0; color:#64748b; font-size:11px; }
.weekly-dispatch-lesson { display:grid; gap:3px; width:100%; margin:4px 0; padding:7px; border:1px solid #cbd5e1; border-radius:7px; background:#fff; text-align:left; font:inherit; font-size:11px; cursor:pointer; }
.weekly-dispatch-lesson-open[draggable='true'] { -webkit-user-drag: element; user-select: none; }
.weekly-dispatch-lesson[draggable='true'] { -webkit-user-drag: element; user-select: none; }
.weekly-dispatch-lesson-open { display:grid; gap:3px; width:100%; padding:0; border:0; background:transparent; color:inherit; text-align:left; font:inherit; cursor:pointer; }
.weekly-dispatch-lesson.weekly-dispatch-lesson-open { padding:7px; border:1px solid #cbd5e1; border-radius:7px; background:#fff; }
.weekly-dispatch-lesson span { overflow-wrap:anywhere; }
.weekly-dispatch-quick-create { min-height:36px; width:100%; margin-top:5px; padding:6px 8px; border:1px dashed #b78d19; border-radius:7px; background:#fffdf5; color:#6c550b; font:inherit; font-size:11px; font-weight:700; cursor:pointer; }
.weekly-dispatch-quick-create:focus-visible { outline:3px solid #2563eb; outline-offset:2px; }
.weekly-dispatch-slot-unavailable { color:#92400e !important; font-size:10px !important; }
.weekly-dispatch-mobile-switch { display:none; gap:8px; }
.weekly-dispatch-mobile-switch button { min-height:44px; flex:1; border:1px solid #cbd5e1; border-radius:8px; background:#fff; font:inherit; }
.weekly-dispatch-mobile-switch button[aria-pressed="true"] { background:#fff8df; border-color:#9a7a18; }
.weekly-dispatch-mobile-switch button:focus-visible { outline:3px solid #2563eb; outline-offset:2px; }
@media(max-width:760px) {
 .weekly-dispatch-summary { grid-template-columns:repeat(2,minmax(0,1fr)); }
 .weekly-dispatch-mobile-switch { display:flex; }
 .weekly-dispatch-perspectives { grid-template-columns:minmax(0,1fr); }
 .weekly-dispatch-hidden { display:none !important; }
}
.instructor-week-column {
  min-width: 250px;
  border: 1px solid #e5e7eb;
  border-radius: 12px;
  background: #fff;
  overflow: hidden;
}

.instructor-week-heading {
  position: sticky;
  top: 0;
  display: grid;
  gap: 3px;
  padding: 12px;
  border-bottom: 1px solid #e5e7eb;
  background: #fafafa;
}

.instructor-week-heading span,
.instructor-week-item small {
  color: #6b7280;
  font-size: 11px;
}

.resource-week-workload {
  display: block;
  color: #374151;
  font-size: 11px;
  font-weight: 600;
  line-height: 1.4;
  font-variant-numeric: tabular-nums;
}

.resource-document-warning {
  display: block;
  color: #92400e;
  font-size: 11px;
  font-weight: 700;
  line-height: 1.4;
  overflow-wrap: anywhere;
}

.resource-warning-indicator {
  display: inline-grid;
  width: 18px;
  height: 18px;
  flex: 0 0 18px;
  place-items: center;
  border: 1px solid currentColor;
  border-radius: 50%;
  font-size: 11px;
  font-weight: 800;
  line-height: 1;
}

.resource-warning-indicator.expired {
  color: #991b1b;
  background: #fef2f2;
}

.resource-warning-indicator.expiring {
  color: #92400e;
  background: #fffbeb;
}

.resource-warning-indicator.unknown {
  color: #475569;
  background: #f1f5f9;
}

.resource-document-legend p,
.resource-document-legend small {
  display: block;
  margin: 7px 0;
  color: #64748b;
  font-size: 11px;
  line-height: 1.4;
}

.resource-document-legend ul {
  display: grid;
  gap: 6px;
  margin: 8px 0;
  padding: 0;
  list-style: none;
}

.resource-document-legend li {
  display: flex;
  align-items: center;
  gap: 8px;
  color: #475569;
  font-size: 11px;
}

.instructor-week-day {
  padding: 10px;
  border-bottom: 1px solid #eef0f2;
}

.instructor-week-day.today {
  background: #fffdf5;
}

.instructor-week-day-heading {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 6px;
  margin-bottom: 8px;
  font-size: 12px;
}

.quick-lesson {
  min-height: 30px;
  border: 1px solid #e7d28b;
  border-radius: 7px;
  padding: 3px 7px;
  background: #fff9e8;
  color: #6c550b;
  cursor: pointer;
  font: inherit;
  font-size: 11px;
  font-weight: 700;
}

.quick-lesson:disabled {
  cursor: not-allowed;
  opacity: .5;
}

.instructor-week-item {
  margin: 6px 0;
  padding: 7px 8px;
  border-left: 3px solid #d3a51f;
  border-radius: 6px;
  background: #faf8ef;
  font-size: 12px;
}

.instructor-week-item > div,
.instructor-week-item-trigger {
  display: grid;
  gap: 3px;
  width: 100%;
  border: 0;
  padding: 0;
  background: transparent;
  color: inherit;
  text-align: left;
}

.instructor-week-item-trigger {
  position: relative;
  z-index: 1;
  pointer-events: auto;
  cursor: grab;
  font: inherit;
}

.instructor-week-item-trigger:active {
  cursor: grabbing;
}


.instructor-week-edit {
  min-height: 44px;
  margin-top: 6px;
  padding: 8px 10px;
  border: 1px solid #d1d5db;
  border-radius: 7px;
  background: #fff;
  color: #374151;
  font: inherit;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
}
.instructor-week-edit:focus-visible {
  outline: 3px solid #2563eb;
  outline-offset: 2px;
}


.instructor-week-item span {
  font-size: 11px;
  font-weight: 700;
}

.instructor-week-empty {
  margin: 6px 0;
  color: #9ca3af;
  font-size: 11px;
}

.unassigned-week-column {
  border-style: dashed;
}

.week-day {
  min-width: 0;
  padding: 8px;
  border-right: 1px solid #eef0f2;
}

.week-day-heading {
  display: flex;
  width: 100%;
  padding: 8px 4px 12px;
  align-items: center;
  justify-content: center;
  gap: 7px;
}

.week-day-heading strong {
  font-size: 20px;
}

.agenda-item,
.day-agenda-item {
  margin-bottom: 8px;
  border-left: 3px solid #9ca3af;
  border-radius: 8px;
  background: #f8f8f7;
}

.agenda-item {
  display: flex;
  padding: 8px;
  flex-direction: column;
  gap: 3px;
}

.agenda-item.drive,
.day-agenda-item.drive { border-left-color: #d3a51f; }
.agenda-item.important,
.day-agenda-item.important { border-left-color: #b7791f; }

.agenda-item span,
.day-agenda-item p {
  color: #6b7280;
  font-size: 11px;
}

.empty-day,
 .calendar-state {
  color: #9ca3af;
  font-size: 12px;
}

/* The panel is conditionally rendered with v-if; keep it visible while mounted. */
.daily-plan-header { display:flex; align-items:flex-start; justify-content:space-between; gap:20px; margin-bottom:22px; }
.daily-plan-header p { margin:0 0 5px; color:#6b7280; font-size:12px; text-transform:uppercase; letter-spacing:.08em; }
.daily-plan-header h2 { margin:0 0 6px; font-size:24px; }
.daily-plan-header small,.daily-plan-footer { color:#6b7280; font-size:11px; }
.daily-plan-actions { display:flex; gap:8px; }
.daily-plan-table { width:100%; border-collapse:collapse; font-size:11px; }
.daily-plan-table th,.daily-plan-table td { border:1px solid #d1d5db; padding:8px; text-align:left; vertical-align:top; }
.daily-plan-table th { background:#f3f4f6; font-weight:700; }
.daily-plan-empty { padding:24px !important; text-align:center !important; color:#6b7280; }
.daily-plan-footer { margin-top:18px; }

.calendar-state {
  padding: 48px;
  text-align: center;
}
.mobile-month-agenda {
  display: none;
}

.mobile-agenda-day {
  margin: 8px 0;
  padding: 10px;
  border: 1px solid #e5e7eb;
  border-radius: 10px;
}

.mobile-agenda-day > header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}

.mobile-agenda-day > header button {
  min-height: 40px;
  padding: 6px 10px;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  background: #fff;
}

.mobile-agenda-item {
  display: grid;
  gap: 4px;
  width: 100%;
  min-height: 48px;
  margin-top: 6px;
  padding: 9px;
  border: 0;
  border-left: 3px solid #d3a51f;
  border-radius: 7px;
  background: #faf8ef;
  color: inherit;
  text-align: left;
}

.mobile-agenda-item span,
.mobile-agenda-item small {
  color: #6b7280;
  font-size: 12px;
}

.calendar-empty { display:grid; justify-items:center; gap:8px; color:#4b5563; }
.calendar-empty p { margin:0 0 8px; color:#6b7280; }
.calendar-reference-error { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px; }
.calendar-workspace button:focus-visible, .calendar-workspace a:focus-visible, .calendar-workspace input:focus-visible, .calendar-workspace select:focus-visible, .calendar-workspace textarea:focus-visible { outline:3px solid #2563eb; outline-offset:2px; }

.day-view { padding: 18px; }
.day-timeline-header { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:14px; }
.day-timeline-header > div { display:grid; gap:4px; }
.day-timeline-header span { color:#6b7280; font-size:12px; }
.day-timeline-all-day { display:flex; flex-wrap:wrap; align-items:center; gap:8px; padding:10px 12px; margin-bottom:12px; border:1px solid #e5e7eb; border-radius:9px; background:#fafafa; font-size:12px; }
.day-timeline-all-day .calendar-chip { margin:0; }
.day-timeline-scroll { max-height:72vh; overflow:auto; border:1px solid #e5e7eb; border-radius:10px; overscroll-behavior:contain; }
.day-timeline-canvas { position:relative; min-width:540px; background:#fff; }
.day-timeline-row { position:absolute; left:0; right:0; height:0; z-index:1; border-top:1px solid #e5e7eb; pointer-events:none; }
.day-timeline-time { position:absolute; top:-10px; left:8px; width:58px; color:#6b7280; font-size:11px; font-variant-numeric:tabular-nums; white-space:nowrap; }
.day-timeline-slot { position:absolute; top:0; left:72px; right:0; width:calc(100% - 72px); height:30px; border:0; border-radius:0; background:transparent; cursor:pointer; pointer-events:auto; }
.day-timeline-slot:hover:not(:disabled) { background:#fff9e8; }
.day-timeline-slot { user-select:none; }
.day-timeline-slot:disabled { cursor:not-allowed; background:repeating-linear-gradient(135deg,transparent,transparent 5px,#f3f4f6 5px,#f3f4f6 9px); }
.day-timeline-events { position:absolute; top:0; bottom:0; left:72px; right:8px; z-index:2; pointer-events:none; }
.day-timeline-event { position:absolute; min-height:34px; box-sizing:border-box; overflow:hidden; padding:5px 7px; border-left:3px solid #9ca3af; border-radius:6px; background:#f3f4f6; pointer-events:auto; font-size:11px; }
.day-timeline-event.drive { border-left-color:#d3a51f; background:#fff9e8; }
.day-timeline-event.important { border-left-color:#b7791f; background:#fff7ed; }
.day-timeline-event-trigger,.day-timeline-event-content { display:grid; gap:3px; width:100%; border:0; padding:0; background:transparent; color:inherit; text-align:left; font:inherit; }
.day-timeline-event-trigger { cursor:pointer; }
.day-timeline-event span,.day-timeline-event small { color:#6b7280; font-size:10px; }
.day-timeline-empty { padding:14px; color:#6b7280; font-size:12px; text-align:center; }

.day-create {
  margin-bottom: 14px;
  color: #78600f;
  font-weight: 700;
}

.day-agenda-item {
  display: grid;
  grid-template-columns: 120px 1fr;
  gap: 18px;
  padding: 14px 16px;
}

.day-agenda-item p {
  margin: 4px 0 0;
}

.day-time {
  font-size: 13px;
  font-weight: 700;
}

.flash {
  margin: 0 0 14px;
  padding: 10px 14px;
  border-radius: 10px;
  font-size: 13px;
}

.flash.error {
  background: #fff1f1;
  color: #9b2c2c;
}

.flash.success {
  background: #f5f5ef;
  color: #50622a;
}

.drawer-backdrop {
  position: fixed;
  z-index: 100;
  inset: 0;
  display: flex;
  justify-content: flex-end;
  background: rgb(15 23 42 / 34%);
}

.event-drawer {
  width: min(520px, 100%);
  height: 100%;
  overflow: auto;
  border-radius: 0;
  padding: 22px;
}

.drawer-header {
  padding-bottom: 16px;
  border-bottom: 1px solid #e5e7eb;
}

.close-button {
  width: 38px;
  height: 38px;
  font-size: 26px;
}

.event-form {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 14px;
  padding-top: 18px;
}

.event-form label {
  display: grid;
  gap: 6px;
  color: #4b5563;
  font-size: 12px;
  font-weight: 700;
}

.event-form input,
.event-form select {
  width: 100%;
  min-height: 42px;
  box-sizing: border-box;
  border: 1px solid #dfe2e6;
  border-radius: 9px;
  background: #fff;
  padding: 0 11px;
  color: #1f2937;
  font: inherit;
}

.event-form small,
.form-note {
  color: #7b8190;
  font-size: 11px;
  font-weight: 400;
}

.full {
  grid-column: 1 / -1;
}

.meeting-field {
  display: grid;
  grid-template-columns: 1fr auto;
  gap: 10px;
  align-items: end;
}

.meeting-toggle {
  min-height: 42px;
  color: #78600f;
  font-weight: 700;
}

.form-note {
  margin: 0;
  padding: 10px 12px;
  border-radius: 8px;
  background: #faf8ef;
}

.calendar-form-error {
  background: #fff1f1;
  color: #9b2c2c;
}

.drawer-actions {
  justify-content: flex-end;
  padding-top: 8px;
}

.button {
  min-height: 40px;
  border: 1px solid #dfe2e6;
  border-radius: 9px;
  padding: 0 15px;
  cursor: pointer;
  font: inherit;
  font-weight: 700;
}

.button.primary {
  border-color: #efc54f;
  background: #efc54f;
  color: #2b2515;
}

.button.ghost {
  background: #fff;
  color: #374151;
}

.button:disabled {
  cursor: wait;
  opacity: 0.55;
}

.vehicle-availability-state {
  margin: 0 0 10px;
  padding: 9px 11px;
  border-radius: 8px;
  background: #f5f7fa;
  color: #475569;
  font-size: 12px;
}

.vehicle-availability-summary {
  color: #536477;
  font-size: 11px;
}

.vehicle-availability-windows {
  display: grid;
  gap: 4px;
  margin: 4px 0 8px;
}

.vehicle-availability-window {
  display: block;
  border-left: 3px solid #00a878;
  border-radius: 4px;
  background: #eaf7f1;
  padding: 5px 7px;
  color: #145a42;
  font-size: 11px;
  line-height: 1.35;
}

.dispatch-availability-drop-target,
.weekly-dispatch-availability-drop-target {
  cursor: copy;
}

@media (max-width: 1000px) {
  .calendar-layout {
    grid-template-columns: 1fr;
  }

  .calendar-sidebar {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
  }

  .filter-section {
    border-right: 1px solid #eef0f2;
  }
}

@media (max-width: 760px) {
  .calendar-workspace {
    padding: 12px;
    min-width: 0;
    overflow-x: clip;
  }
  .calendar-toolbar { min-width:0; gap:10px; }
  .view-switch { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:6px; }
  .view-switch button { min-height:44px; padding:8px 6px; }
  .period-nav button { min-width:44px; min-height:44px; }
  .calendar-sidebar, .calendar-card, .calendar-layout { min-width:0; }

  .page-header,
  .calendar-toolbar {
    align-items: stretch;
    flex-direction: column;
  }

  .calendar-sidebar {
    grid-template-columns: 1fr;
  }

  .month-grid,
  .weekday-row {
    display: none;
  }

  .mobile-month-agenda {
    display: block;
    padding: 8px 12px 16px;
  }

  .month-day {
    min-height: 96px;
    padding: 4px;
  }

  .calendar-chip b {
    display: none;
  }

  .week-grid {
    grid-template-columns: 1fr;
    min-height: auto;
  }

  .instructor-week-board {
    grid-auto-columns: minmax(240px, 82vw);
    min-height: auto;
    margin-right: -4px;
    padding: 8px;
  }

  .week-day {
    border-bottom: 1px solid #eef0f2;
  }

  .event-form {
    grid-template-columns: 1fr;
  }

  .event-form > *,
  .full {
    grid-column: 1;
  }
}
@media print { .calendar-sidebar,.page-header .availability-actions,.calendar-toolbar .period-nav,.calendar-toolbar .view-switch,.calendar-search,.calendar-status-filter,.quick-lesson { display:none !important; } .calendar-workspace{max-width:none;padding:0}.calendar-layout{display:block}.calendar-card{border:0;box-shadow:none}.calendar-workspace *{break-inside:avoid} }
@media print { .calendar-workspace > :not(.daily-plan-print) { display:none !important; } .calendar-workspace > .daily-plan-print { display:block !important; position:static; width:100%; padding:0; background:#fff; color:#111827; } .daily-plan-actions { display:none !important; } .daily-plan-table { font-size:9px; } .daily-plan-table th,.daily-plan-table td { padding:5px; } @page { size:A4 landscape; margin:12mm; } }

@media (max-width: 760px) {
  .instructor-mobile-day { display: grid; gap: 10px; }
  .mobile-day-quick-create { min-height: 44px; width: 100%; }
  .instructor-week-board {
    grid-auto-columns: initial;
    grid-auto-flow: row;
    min-height: 0;
    overflow: visible;
    padding: 0;
  }
  .instructor-week-board > .instructor-week-column { display: none; }
}

@media (max-width: 380px) {
  .instructor-mobile-day-metrics {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
  }

  .instructor-mobile-day-metrics span {
    font-size: 11px;
  }

  .instructor-mobile-day-edit {
    width: 100%;
  }
}
</style>
