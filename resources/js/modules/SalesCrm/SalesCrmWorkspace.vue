<script setup lang="ts">
import ContactHistory from './ContactHistory.vue'
import CrmRecordNotesAttachments from './CrmRecordNotesAttachments.vue'
import PrivateViews from '../ResourcesCore/PrivateViews.vue'
import { computed, defineAsyncComponent, nextTick, onMounted, onUnmounted, ref, shallowRef, watch } from 'vue'
import { api, ApiError } from '../ResourcesCore/api'
import SalesContactQueue from './SalesContactQueue.vue'
import StudentAttentionQueue from './StudentAttentionQueue.vue'
import SalesReportPanel from './SalesReportPanel.vue'
import OfficeTasksToday from './OfficeTasksToday.vue'
import { salesCrmReadFailure, type SalesCrmReadFailure } from './salesCrmErrors'
import { serializeSalesLeadCsv } from './sales-crm-csv-export.js'

type Lead = { id: string; first_name: string; last_name: string; phone: string | null; email: string | null; preferred_contact_channel: string | null; requested_category_id: string | null; source_code: string | null; preferred_location_id: string | null; next_follow_up_at: string | null; created_at: string; updated_at: string; status: string; version: number; assigned_membership_id: string | null; converted_student_id: string | null; converted_category_id?: string | null; activity?: Activity[]; activity_meta?: { page: number; per_page: number; total: number; last_page: number } }
type LeadSelection = Pick<Lead, 'id' | 'first_name' | 'last_name'>
type Activity = { id: string; event_type: string; from_status: string | null; to_status: string | null; reason_code?: string | null; occurred_at: string }
type Task = { id: string; title: string; status: string; due_at: string; priority: number; assigned_membership_id: string; version: number }
type Candidate = { id: string; first_name: string; last_name: string; archived: boolean }
type Member = { id: string; label: string }
type Location = { id: string; name: string; archived_at: string | null }
type DrivingCategory = { id: string; code: string; label: string; active: boolean }
type ConsentChannel = 'phone' | 'email' | 'sms'
type ConsentEvent = { id: string; channel: ConsentChannel; status: 'granted' | 'revoked'; wording_version: string; source: string; recorded_at: string; revoked_at: string | null; actor_membership_id: string | null }
type ConsentProjection = { current: Partial<Record<ConsentChannel, { granted: boolean; wording_version: string; evidence_recorded_at: string }>>; history: ConsentEvent[] }
type PrivacyPolicy = { retention_months: number | null; policy_reference: string | null; policy_version: number; effective_at: string | null; enabled: boolean }
type RetentionPreview = { enabled: boolean; policy_version: number; retention_months?: number; cutoff_at?: string; eligible_count: number; eligible: Array<{ lead_id: string; archived_at: string; converted_student: boolean; version: number }> }
type ArchivedLead = { id: string; first_name: string; last_name: string; status: string; archived_at: string; version: number; anonymized: boolean; converted_student: boolean }
type PrivacyHold = { id: string; hold_code: string; reason: string; created_at: string }
type PrivacyHoldEvent = { id: string; hold_id: string; hold_code: string; event_type: 'created' | 'released'; reason_code: string; occurred_at: string }
type PrivacyHoldProjection = { active: PrivacyHold | null; history: PrivacyHoldEvent[] }
const permissions = new Set((document.querySelector<HTMLMetaElement>('meta[name="sales-permissions"]')?.content ?? '').split(','))
const templatesOpen = ref(false)
const CommunicationTemplatesPanel = defineAsyncComponent(() => import('./CommunicationTemplatesPanel.vue'))
const segmentsOpen = ref(false)
const SalesCrmSegmentsPanel = defineAsyncComponent(() => import('./SalesCrmSegmentsPanel.vue'))
const OfficeStudentSegmentsPanel = defineAsyncComponent(() => import('./OfficeStudentSegmentsPanel.vue'))
const OfficeBulkActionsPanel = defineAsyncComponent(() => import('./OfficeBulkActionsPanel.vue'))
const can = (permission: string) => permissions.has(permission)
const labels: Record<string, string> = { new: 'Nowy', contacted: 'Kontakt', qualified: 'Zakwalifikowany', offer_sent: 'Oferta wysłana', enrolled: 'Zapisany', lost: 'Utracony', withdrawn: 'Wycofany' }
const graph: Record<string, string[]> = { new: ['contacted', 'qualified', 'lost', 'withdrawn'], contacted: ['qualified', 'offer_sent', 'lost', 'withdrawn'], qualified: ['contacted', 'offer_sent', 'lost', 'withdrawn'], offer_sent: ['qualified', 'lost', 'withdrawn'], lost: ['new'], withdrawn: ['new'], enrolled: [] }
const reasons: Record<string, string[]> = { lost: ['competitor', 'not_interested', 'price', 'schedule', 'unreachable', 'other'], withdrawn: ['duplicate_enquiry', 'other', 'requested_no_contact'], new: ['new_information', 'operator_reopened', 'other'] }
const contactChannelLabels: Record<string, string> = { phone: 'Telefon', email: 'E-mail', sms: 'SMS' }
const taskStatusLabels: Record<string, string> = { open: 'Otwarte', snoozed: 'Odłożone', completed: 'Wykonane', cancelled: 'Anulowane' }
const consentChannels: ConsentChannel[] = ['phone', 'email', 'sms']
const reasonLabels: Record<string, string> = { competitor: 'Konkurencja', not_interested: 'Brak zainteresowania', price: 'Cena', schedule: 'Termin', unreachable: 'Brak kontaktu', other: 'Inny', duplicate_enquiry: 'Powtórne zapytanie', requested_no_contact: 'Prośba o brak kontaktu', new_information: 'Nowe informacje', operator_reopened: 'Wznowienie przez pracownika' }
const pageSizes = [10, 25, 50]
const leadsPerPage = ref(25)
const now = ref(Date.now())
let serverAsOfEpoch = now.value
let serverAsOfMonotonic = performance.now()
const organizationTimezone = ref('')
const lastListRefresh = ref('')
const listRefreshFailed = ref(false)
let initialQuery: URLSearchParams | undefined
const resultOffset = ref(0)
const leads = ref<Lead[]>([]), selected = ref<Lead | null>(null), tasks = ref<Task[]>([]), candidates = ref<Candidate[]>([]), members = ref<Member[]>([]), locations = ref<Location[]>([]), categories = ref<DrivingCategory[]>([])
const convertedCategoryCode = computed(() => {
  const categoryId = selected.value?.converted_category_id ?? null
  return categoryId ? categories.value.find(item => item.id === categoryId)?.code ?? '' : ''
})
const selectedLeadIds = ref<string[]>([])
const bulkAssignee = ref('')
const bulkResult = ref<{ succeeded: number; failedNames: string[] } | null>(null)
const bulkTaskTitle = ref('')
const bulkTaskDue = ref('')
const bulkTaskAssignee = ref('')
const bulkTaskResult = ref<{ succeeded: number; failedNames: string[] } | null>(null)
const bulkTargetStatus = ref('')
const bulkTransitionReason = ref('')
const bulkTransitionResult = ref<{ succeeded: number; failedNames: string[] } | null>(null)
const selectedLeads = computed(() => leads.value.filter(lead => selectedLeadIds.value.includes(lead.id)))
const bulkTaskEligibleCount = computed(() => selectedLeads.value.filter(lead => ['new', 'contacted', 'qualified', 'offer_sent'].includes(lead.status)).length)
const bulkTransitionEligibleCount = computed(() => selectedLeads.value.filter(lead => bulkTargetStatus.value && (graph[lead.status] ?? []).includes(bulkTargetStatus.value)).length)
const query = ref(''), filter = ref(''), followUpFilter = ref('all'), page = ref(1), lastPage = ref(1), total = ref(0)
const sort = ref('created_at'), direction = ref('desc')
const assignedMembershipId = ref('')
const allVisibleLeadsSelected = computed(() => leads.value.length > 0 && leads.value.every(lead => selectedLeadIds.value.includes(lead.id)))
const sourceCodeFilter = ref('')
const locationsLoaded = ref(false)
const categoriesLoaded = ref(false)
const categoryFilter = ref('')
const contactChannelFilter = ref('')
const createdFromFilter = ref(''), createdToFilter = ref('')
const reportOpen = ref(false)
const queueOpen = ref(false)
const queueRevision = ref(0)
const detailPanel = ref<HTMLElement | null>(null)
const busy = ref(false), error = ref(''), notice = ref('')
const taskError = ref<SalesCrmReadFailure | null>(null), candidateError = ref<SalesCrmReadFailure | null>(null)
const projectionRefreshFailed = ref(false), projectionLeadId = ref('')
const failedSelection = ref<LeadSelection | null>(null)
const failedSelectionFailure = ref<SalesCrmReadFailure | null>(null)
type CsvImportRow = { line: number; payload: { first_name: string; last_name: string; phone: string | null; email: string | null; preferred_contact_channel: string | null; source_code: string | null }; duplicateNames: string[]; create: boolean; state: 'ready' | 'duplicate' | 'invalid' | 'imported' | 'failed'; error: string; idempotencyKey: string }
const importOpen = ref(false), importRows = ref<CsvImportRow[]>([])
const importDialog = ref<HTMLElement | null>(null)
const importTrigger = ref<HTMLButtonElement | null>(null)
watch(importOpen, async (open) => {
  await nextTick()
  if (open) {
    importDialog.value?.querySelector<HTMLInputElement>('input[type="file"]')?.focus()
  } else {
    importTrigger.value?.focus()
  }
})
function handleImportDialogKeydown(event: KeyboardEvent): void {
  if (!importOpen.value) return
  if (event.key === 'Escape') {
    if (importLoading.value || importCommitting.value) return
    event.preventDefault()
    importOpen.value = false
    return
  }
  if (event.key !== 'Tab') return
  const dialog = importDialog.value
  if (!dialog) return
  const focusable = Array.from(dialog.querySelectorAll<HTMLElement>(
    'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])',
  )).filter(element => element.getClientRects().length > 0 && element.getAttribute('aria-hidden') !== 'true')
  if (focusable.length === 0) {
    event.preventDefault()
    dialog.focus()
    return
  }
  const first = focusable[0]
  const last = focusable[focusable.length - 1]
  const active = document.activeElement
  if (event.shiftKey && (active === first || !dialog.contains(active))) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && (active === last || !dialog.contains(active))) {
    event.preventDefault()
    first.focus()
  }
}
const importFileName = ref(''), importLoading = ref(false), importCommitting = ref(false)
const importError = ref(''), importSummary = ref(''), importPreflightFailed = ref(false)
const importReadyCount = computed(() => importPreflightFailed.value ? 0 : importRows.value.filter(row => row.create && ['ready', 'duplicate', 'failed'].includes(row.state)).length)
const formOpen = ref(false), editing = ref(false)
const form = ref({ first_name: '', last_name: '', phone: '', email: '', preferred_contact_channel: '', requested_category_id: '', source_code: '', preferred_location_id: '', next_follow_up_at: '' })
const assignee = ref(''), taskTitle = ref(''), taskDue = ref(''), taskAssignee = ref(''), taskPriority = ref(2), target = ref(''), reason = ref('')
const candidateId = ref(''), confirmDuplicate = ref(false), candidatesLoaded = ref(false), confirmedCategoryId = ref('')
watch(() => selected.value?.id, () => { confirmedCategoryId.value = selected.value?.requested_category_id ?? '' })
const base = '/api/v1/sales/leads'
const consentProjection = ref<ConsentProjection>({ current: {}, history: [] })
const consentError = ref<SalesCrmReadFailure | null>(null)
const consentLoading = ref(false)
const tasksLoading = ref(false)
const candidatesLoading = ref(false)
let consentRequestSequence = 0
let taskRequestSequence = 0
let candidateRequestSequence = 0
const consentWordingVersion = ref('marketing-pl-2026-01')
const consentSourceCode = ref('signed_form')
const privacyPolicy = ref<PrivacyPolicy>({ retention_months: null, policy_reference: null, policy_version: 0, effective_at: null, enabled: false })
const privacyPolicyEtag = ref('"v0"')
const policyRetentionMonths = ref('')
const policyReference = ref('')
const policyEffectiveAt = ref('')
const policyError = ref('')
const retentionPreview = ref<RetentionPreview | null>(null)
const retentionPreviewError = ref('')
const archivedLeads = ref<ArchivedLead[]>([])
const archivedLeadsTotal = ref(0)
const archivedLeadsPage = ref(1)
const archivedLeadsLastPage = ref(1)
const archivedLeadsPerPage = ref(25)
const archivedLeadsQuery = ref('')
const archivedLeadsLoading = ref(false)
const archivedLeadsError = ref('')
let archivedLeadsRequestSequence = 0
const privacyHolds = ref<PrivacyHoldProjection>({ active: null, history: [] })
const privacyHoldLoading = ref(false)
const privacyHoldError = ref('')
const privacyHoldCode = ref('legal_hold')
const privacyHoldReason = ref('')
let privacyHoldRequestSequence = 0
const eligible = computed(() => selected.value !== null && ['new', 'contacted', 'qualified', 'offer_sent'].includes(selected.value.status))
const canConvert = computed(() => can('sales_leads.convert') && eligible.value)
let command: { signature: string; key: string } | null = null

function fail(caught: unknown): string {
  return caught instanceof Error ? caught.message : 'Operacja nie powiodła się.'
}
function dateTimeParts(value: string, timeZone: string): Record<string, string> {
  return Object.fromEntries(new Intl.DateTimeFormat('en-CA', {
    timeZone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).formatToParts(new Date(value)).filter(part => part.type !== 'literal').map(part => [part.type, part.value]))
}
function localDateTimeValue(value: string | null | undefined): string {
  if (!value || !organizationTimezone.value) return ''
  const parts = dateTimeParts(value, organizationTimezone.value)
  if (!parts.year || !parts.month || !parts.day || !parts.hour || !parts.minute) return ''
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`
}
function dateKey(value: string | number, timeZone: string): string {
  const parts = dateTimeParts(new Date(value).toISOString(), timeZone)
  return `${parts.year}-${parts.month}-${parts.day}`
}
function shiftDateKey(value: string, days: number): string {
  const [year, month, day] = value.split('-').map(Number)
  const date = new Date(Date.UTC(year, month - 1, day + days))
  return [date.getUTCFullYear(), String(date.getUTCMonth() + 1).padStart(2, '0'), String(date.getUTCDate()).padStart(2, '0')].join('-')
}
function phoneHref(value: string): string {
  const trimmed = value.trim()
  const digits = trimmed.replace(/\D/g, '')
  if (!digits) return ''
  return `tel:${trimmed.startsWith('+') ? '+' : ''}${digits}`
}
function formatDateTime(value: string): string {
  const date = new Date(value)
  if (Number.isNaN(date.getTime()) || !organizationTimezone.value) return value
  return new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: organizationTimezone.value }).format(date)
}

function exportVisibleLeadsCsv(): void {
  if (leads.value.length === 0 || listRefreshFailed.value || !appliedParams.value.has('page')) return

  const csv = serializeSalesLeadCsv(leads.value.map(lead => ({
    first_name: lead.first_name,
    last_name: lead.last_name,
    status: labels[lead.status] ?? lead.status,
    source_code: lead.source_code,
    preferred_contact_channel: lead.preferred_contact_channel ? contactChannelLabels[lead.preferred_contact_channel] ?? lead.preferred_contact_channel : null,
    requested_category_id: lead.requested_category_id ? categoryLabel(lead.requested_category_id) : null,
    preferred_location_id: lead.preferred_location_id ? locationLabel(lead.preferred_location_id) : null,
    assigned_membership_id: lead.assigned_membership_id ? leadAssigneeLabel(lead) : null,
    next_follow_up_at: lead.next_follow_up_at ? formatDateTime(lead.next_follow_up_at) : null,
    created_at: formatDateTime(lead.created_at),
    updated_at: formatDateTime(lead.updated_at),
  })))
  const objectUrl = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }))
  const link = document.createElement('a')
  link.href = objectUrl
  link.download = 'osk-crm-leady-widoczna-strona.csv'
  document.body.append(link)
  link.click()
  link.remove()
  URL.revokeObjectURL(objectUrl)
}
function activityDescription(event: Activity): string {
  if (event.event_type === 'created') return 'Utworzono zapytanie'
  if (event.event_type === 'updated') return 'Zaktualizowano dane zapytania'
  if (event.event_type === 'assigned') return 'Zmieniono opiekuna'
  if (event.event_type === 'task_created') return 'Dodano zadanie kontaktowe'
  if (event.event_type === 'task_completed') return 'Zakończono zadanie kontaktowe'
  if (event.event_type === 'task_cancelled') return 'Anulowano zadanie kontaktowe'
  if (event.event_type !== 'status_transitioned') return event.event_type
  const from = event.from_status ? labels[event.from_status] ?? event.from_status : ''
  const to = event.to_status ? labels[event.to_status] ?? event.to_status : ''
  const transition = from && to ? `Zmiana etapu: ${from} → ${to}` : `Zmiana etapu: ${to || event.event_type}`
  const reason = event.reason_code ? reasonLabels[event.reason_code] ?? event.reason_code : ''
  return reason ? `${transition} — Powód: ${reason}` : transition
}
function taskAssigneeLabel(task: Task): string {
  return members.value.find(member => member.id === task.assigned_membership_id)?.label ?? 'Przypisany pracownik'
}
function leadAssigneeLabel(lead: Lead): string {
  if (!lead.assigned_membership_id) return ''
  return members.value.find(member => member.id === lead.assigned_membership_id)?.label ?? 'Przypisany pracownik'
}
function locationLabel(locationId: string): string {
  return locations.value.find(location => location.id === locationId)?.name ?? 'Niedostępna'
}
function categoryLabel(categoryId: string): string {
  return categories.value.find(category => category.id === categoryId)?.label ?? 'Nieaktywna kategoria'
}
const appliedParams = shallowRef(new URLSearchParams())
const filterFields = {
  q: query,
  status: filter,
  assigned_membership_id: assignedMembershipId,
  source_code: sourceCodeFilter,
  requested_category_id: categoryFilter,
  preferred_contact_channel: contactChannelFilter,
  created_from: createdFromFilter,
  created_to: createdToFilter,
  overdue: followUpFilter,
}
type FilterKey = keyof typeof filterFields
function filterLabel(key: FilterKey, value: string): string {
  switch (key) {
    case 'q': return 'Fraza: ' + value
    case 'status': return 'Etap: ' + (labels[value] ?? 'Nieznany')
    case 'assigned_membership_id': return 'Opiekun: ' + (members.value.find(member => member.id === value)?.label ?? 'Przypisany pracownik')
    case 'source_code': return 'Źródło: ' + value
    case 'requested_category_id': return 'Kategoria: ' + categoryLabel(value)
    case 'preferred_contact_channel': return 'Kontakt: ' + (contactChannelLabels[value] ?? 'Nieznany kanał')
    case 'created_from': return 'Dodano od: ' + value
    case 'created_to': return 'Dodano do: ' + value
    case 'overdue': return value === 'true' ? 'Zaległe kontakty' : 'Nadchodzące kontakty'
  }
}
const appliedFilters = computed(() => (Object.keys(filterFields) as FilterKey[]).flatMap(key => {
  const value = appliedParams.value.get(key)
  return value === null ? [] : [{ key, label: filterLabel(key, value) }]
}))
function removeFilter(key: FilterKey): void {
  void run(async () => {
    const params = new URLSearchParams(appliedParams.value)
    params.delete(key)
    params.set('page', '1')
    await fetchList(params)
    filterFields[key].value = key === 'overdue' ? 'all' : ''
  })
}
const showingNewLeads = computed(() => appliedParams.value.get('status') === 'new')
const activeFollowUp = computed(() => {
  const params = appliedParams.value
  if (!params.has('page')) return null
  if (!params.has('overdue')) return 'all'
  return params.get('overdue') === 'true' ? 'overdue' : 'upcoming'
})
async function load(): Promise<void> {
  const params = new URLSearchParams()
  if (query.value.trim()) params.set('q', query.value.trim())
  if (filter.value) params.set('status', filter.value)
  if (assignedMembershipId.value) params.set('assigned_membership_id', assignedMembershipId.value)
  if (sourceCodeFilter.value.trim()) params.set('source_code', sourceCodeFilter.value.trim())
  if (categoryFilter.value) params.set('requested_category_id', categoryFilter.value)
  if (contactChannelFilter.value) params.set('preferred_contact_channel', contactChannelFilter.value)
  if (createdFromFilter.value) params.set('created_from', createdFromFilter.value)
  if (createdToFilter.value) params.set('created_to', createdToFilter.value)
  if (followUpFilter.value === 'overdue') params.set('overdue', 'true')
  else if (followUpFilter.value === 'upcoming') params.set('overdue', 'false')
  params.set('page', String(page.value))
  params.set('per_page', String(leadsPerPage.value))
  params.set('sort', sort.value)
  params.set('direction', direction.value)
  await fetchList(params)
}
async function fetchList(params: URLSearchParams): Promise<void> {
  const firstLoad = !lastListRefresh.value
  if (firstLoad && !initialQuery) initialQuery = params
  const result = await api<{ data: Lead[]; meta: { page: number; per_page: number; last_page: number; total: number; timezone: string; as_of: string } }>(base + '?' + params)
    .catch((caught: unknown) => {
      const failure = salesCrmReadFailure(caught, 'listy leadów')
      listRefreshFailed.value = failure.retryable
      if (!failure.retryable) error.value = failure.message
      throw caught
    })
  const { page: resultPage, per_page: pageSize } = result.data.meta
  leadsPerPage.value = pageSize
  appliedParams.value = params
  page.value = resultPage
  resultOffset.value = (resultPage - 1) * pageSize
  organizationTimezone.value = result.data.meta.timezone
  serverAsOfEpoch = Date.parse(result.data.meta.as_of)
  serverAsOfMonotonic = performance.now()
  now.value = serverAsOfEpoch
  selectedLeadIds.value = []
  leads.value = result.data.data
  lastPage.value = result.data.meta.last_page
  total.value = result.data.meta.total
  lastListRefresh.value = new Date(now.value).toISOString()
  listRefreshFailed.value = false
  queueRevision.value++
  if (firstLoad) {
    initialQuery = undefined
    // Lookup projections are independent of lead selection. Keep the list
    // interactive once its own request has completed; a slow or denied
    // optional lookup must not hold the global selection lock.
    void loadLookups()
  }
}
async function run(action: () => Promise<void>): Promise<void> {
  if (busy.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try { await action() } catch (caught: unknown) {
    if (!failedSelectionFailure.value && !error.value) error.value = fail(caught)
  }
  finally { busy.value = false }
}
const tasksLoaded = ref(false)
const taskFilter = ref<'all' | 'open' | 'today' | 'tomorrow' | 'next7' | 'overdue' | 'completed' | 'cancelled'>('all')
function isOverdueTask(task: Task): boolean {
  return ['open', 'snoozed'].includes(task.status) && Date.parse(task.due_at) < now.value
}
const taskEmployee = ref('')
const taskEmployees = computed(() => {
  const counts = new Map<string, number>()
  for (const { assigned_membership_id: id } of tasks.value) {
    counts.set(id, (counts.get(id) ?? 0) + 1)
  }
  return members.value
    .filter(member => counts.has(member.id) || member.id === taskEmployee.value)
    .map(member => ({ ...member, count: counts.get(member.id) ?? 0 }))
})
const employeeTasks = computed(() => taskEmployee.value
  ? tasks.value.filter(task => task.assigned_membership_id === taskEmployee.value)
  : tasks.value)
const taskSearch = ref('')
const taskQuery = computed(() => taskSearch.value.trim().toLocaleLowerCase('pl-PL'))
function showAllTasks() {
  taskFilter.value = 'all'
  taskEmployee.value = ''
  taskSearch.value = ''
}
const taskOrder = ref<'urgent' | 'asc' | 'desc'>('urgent')
const datedTasks = computed(() => {
  if (!organizationTimezone.value || !Number.isFinite(now.value)) return { today: [], tomorrow: [], next7: [] }
  const today = dateKey(now.value, organizationTimezone.value)
  const tomorrow = shiftDateKey(today, 1)
  const end = shiftDateKey(today, 7)
  const next7 = employeeTasks.value.filter(task => {
    const due = dateKey(task.due_at, organizationTimezone.value)
    return task.status === 'open' && due >= today && due < end
  })
  return {
    today: next7.filter(task => dateKey(task.due_at, organizationTimezone.value) === today),
    tomorrow: next7.filter(task => dateKey(task.due_at, organizationTimezone.value) === tomorrow),
    next7,
  }
})
const tasksByState = computed(() => ({
  all: employeeTasks.value,
  open: employeeTasks.value.filter(task => ['open', 'snoozed'].includes(task.status)),
  overdue: employeeTasks.value.filter(isOverdueTask),
  completed: employeeTasks.value.filter(task => task.status === 'completed'),
  cancelled: employeeTasks.value.filter(task => task.status === 'cancelled'),
}))
const filteredTasks = computed(() => {
  const filter = taskFilter.value
  if (filter === 'today' || filter === 'tomorrow' || filter === 'next7') return datedTasks.value[filter]
  return tasksByState.value[filter]
})
const visibleTasks = computed(() => {
  const order = taskOrder.value
  const query = taskQuery.value
  const matches = query
    ? filteredTasks.value.filter(task => task.title.toLocaleLowerCase('pl-PL').includes(query))
    : [...filteredTasks.value]
  return matches.sort((a, b) => {
    if (order === 'urgent') {
      const priority = Number(b.status === 'open') - Number(a.status === 'open')
      if (priority) return priority
    }
    const difference = Date.parse(a.due_at) - Date.parse(b.due_at)
    return order === 'desc' ? -difference : difference
  })
})

async function refreshDetail(id: string): Promise<void> {
  const lead = (await api<Lead>(base + '/' + id)).data
  const previous = selected.value
  if (previous?.id !== lead.id) {
    showAllTasks()
    clearTaskDraft()
  }
  if (previous?.id !== lead.id || previous.version !== lead.version) resetCandidates()
  selected.value = lead
  assignee.value = selected.value.assigned_membership_id ?? ''
  target.value = ''
  reason.value = ''
  tasksLoaded.value = false
  tasks.value = []
  taskError.value = null
  consentProjection.value = { current: {}, history: [] }
  consentError.value = null
  privacyHoldRequestSequence += 1
  privacyHolds.value = { active: null, history: [] }
  privacyHoldError.value = ''
  await loadTasks(id)
  await loadConsentHistory(id)
  await loadPrivacyHolds(id)
}
async function loadOlderActivity(): Promise<void> {
  const lead = selected.value
  const meta = lead?.activity_meta
  if (!lead || !meta || meta.page >= meta.last_page) return
  const nextPage = meta.page + 1
  const older = (await api<Lead>(base + '/' + lead.id + '?activity_page=' + nextPage + '&activity_per_page=' + meta.per_page)).data
  if (selected.value?.id !== lead.id) return
  selected.value = {
    ...selected.value,
    activity: [...(selected.value.activity ?? []), ...(older.activity ?? [])],
    activity_meta: older.activity_meta,
  }
}
async function loadConsentHistory(id: string): Promise<void> {
  const request = ++consentRequestSequence
  consentLoading.value = true
  consentError.value = null
  try {
    const projection = (await api<ConsentProjection>(base + '/' + id + '/marketing-consents')).data
    if (request !== consentRequestSequence || selected.value?.id !== id) return
    consentProjection.value = projection
  } catch (caught: unknown) {
    if (request !== consentRequestSequence || selected.value?.id !== id) return
    consentError.value = salesCrmReadFailure(caught, 'historii zgód')
  } finally {
    if (request === consentRequestSequence && selected.value?.id === id) consentLoading.value = false
  }
}
async function loadPrivacyHolds(id: string): Promise<void> {
  if (!can('sales_leads.privacy.manage')) return
  const request = ++privacyHoldRequestSequence
  privacyHoldLoading.value = true
  privacyHoldError.value = ''
  try {
    const projection = (await api<PrivacyHoldProjection>(base + '/' + id + '/privacy-holds')).data
    if (request !== privacyHoldRequestSequence || selected.value?.id !== id) return
    privacyHolds.value = projection
  } catch (caught: unknown) {
    if (request !== privacyHoldRequestSequence || selected.value?.id !== id) return
    privacyHoldError.value = fail(caught)
  } finally {
    if (request === privacyHoldRequestSequence && selected.value?.id === id) privacyHoldLoading.value = false
  }
}
function createPrivacyHold(): void {
  const lead = selected.value
  const reasonText = privacyHoldReason.value.trim()
  if (!lead || !can('sales_leads.privacy.manage') || privacyHoldLoading.value || !reasonText || privacyHolds.value.active) return
  void run(async () => {
    await api(base + '/' + lead.id + '/privacy-holds', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({ hold_code: privacyHoldCode.value, reason: reasonText }),
    })
    privacyHoldReason.value = ''
    await loadPrivacyHolds(lead.id)
    retentionPreview.value = null
    notice.value = 'Zapisano wstrzymanie retencji dla wybranego leada.'
  })
}
function releasePrivacyHold(holdId: string): void {
  const lead = selected.value
  if (!lead || !can('sales_leads.privacy.manage')) return
  if (!window.confirm('Zwolnić wstrzymanie retencji? Operacja zostanie zapisana w historii audytowej.')) return
  void run(async () => {
    await api(base + '/' + lead.id + '/privacy-holds/' + holdId + '/release', {
      method: 'POST',
      idempotent: true,
    })
    await loadPrivacyHolds(lead.id)
    retentionPreview.value = null
    notice.value = 'Zwolniono wstrzymanie retencji.'
  })
}
async function loadTasks(id: string): Promise<void> {
  const request = ++taskRequestSequence
  if (!can('sales_lead_tasks.view')) return
  tasksLoading.value = true
  try {
    const result = (await api<{ data: Task[] }>(base + '/' + id + '/tasks')).data.data
    if (request !== taskRequestSequence || selected.value?.id !== id) return
    tasks.value = result
    tasksLoaded.value = true
    taskError.value = null
  } catch (caught: unknown) {
    if (request !== taskRequestSequence || selected.value?.id !== id) return
    taskError.value = salesCrmReadFailure(caught, 'zadań kontaktowych')
  } finally {
    if (request === taskRequestSequence && selected.value?.id === id) tasksLoading.value = false
  }
}
async function retryTasks(): Promise<void> {
  const lead = selected.value
  if (busy.value || !lead || !taskError.value?.retryable) return
  busy.value = true
  try { await loadTasks(lead.id) } finally { busy.value = false }
}
async function retryConsentHistory(): Promise<void> {
  const lead = selected.value
  if (busy.value || !lead) return
  await loadConsentHistory(lead.id)
}
function changeMarketingConsent(channel: ConsentChannel, grant: boolean): void {
  void run(async () => {
    const lead = selected.value
    if (!lead) return
    if (grant && (!consentWordingVersion.value.trim() || !consentSourceCode.value.trim())) {
      throw new Error('Wersja treści i źródło zgody są wymagane.')
    }
    await api(base + '/' + lead.id + '/marketing-consents' + (grant ? '' : '/revoke'), {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({
        purpose: 'marketing',
        channel,
        ...(grant ? { wording_version: consentWordingVersion.value.trim() } : {}),
        source_code: consentSourceCode.value.trim() || 'operator_withdrawal',
      }),
    })
    await loadConsentHistory(lead.id)
    notice.value = grant ? 'Zapisano jawną zgodę marketingową.' : 'Zapisano wycofanie zgody marketingowej.'
  })
}
async function loadPrivacyPolicy(): Promise<void> {
  if (!can('sales_leads.privacy.manage')) return
  policyError.value = ''
  try {
    const result = await api<PrivacyPolicy>('/api/v1/sales/privacy-policy')
    privacyPolicy.value = result.data
    privacyPolicyEtag.value = result.etag ?? '"v0"'
    policyRetentionMonths.value = result.data.retention_months === null ? '' : String(result.data.retention_months)
    policyReference.value = result.data.policy_reference ?? ''
    policyEffectiveAt.value = result.data.effective_at ? new Date(result.data.effective_at).toISOString().slice(0, 16) : ''
  } catch (caught: unknown) {
    policyError.value = fail(caught)
  }
}
function savePrivacyPolicy(): void {
  void run(async () => {
    const retentionInput = String(policyRetentionMonths.value).trim()
    const months = retentionInput === '' ? null : Number(retentionInput)
    const result = await api<PrivacyPolicy>('/api/v1/sales/privacy-policy', {
      method: 'PUT',
      headers: { 'If-Match': privacyPolicyEtag.value },
      body: JSON.stringify({
        retention_months: months,
        policy_reference: months === null ? null : policyReference.value.trim(),
        effective_at: months === null || !policyEffectiveAt.value ? null : new Date(policyEffectiveAt.value).toISOString(),
      }),
    })
    privacyPolicy.value = result.data
    privacyPolicyEtag.value = result.etag ?? privacyPolicyEtag.value
    retentionPreview.value = null
    notice.value = 'Zapisano politykę retencji tej szkoły.'
  })
}
async function loadRetentionPreview(): Promise<void> {
  retentionPreviewError.value = ''
  try {
    retentionPreview.value = (await api<RetentionPreview>('/api/v1/sales/retention/preview')).data
  } catch (caught: unknown) {
    retentionPreviewError.value = fail(caught)
  }
}
async function loadArchivedLeads(requestedPage = archivedLeadsPage.value): Promise<void> {
  if (!can('sales_leads.archive')) return
  const request = ++archivedLeadsRequestSequence
  archivedLeadsLoading.value = true
  archivedLeadsError.value = ''
  const params = new URLSearchParams({ page: String(requestedPage), per_page: String(archivedLeadsPerPage.value) })
  if (archivedLeadsQuery.value.trim()) params.set('q', archivedLeadsQuery.value.trim())
  try {
    const result = await api<{ data: ArchivedLead[]; total: number; page: number; per_page: number; last_page: number }>(
      '/api/v1/sales/archived-leads?' + params.toString(),
    )
    if (request !== archivedLeadsRequestSequence) return
    archivedLeads.value = result.data.data
    archivedLeadsTotal.value = result.data.total
    archivedLeadsPage.value = result.data.page
    archivedLeadsLastPage.value = result.data.last_page
  } catch (caught: unknown) {
    if (request === archivedLeadsRequestSequence) archivedLeadsError.value = fail(caught)
  } finally {
    if (request === archivedLeadsRequestSequence) archivedLeadsLoading.value = false
  }
}
function searchArchivedLeads(): void { void loadArchivedLeads(1) }
function changeArchivedLeadsPage(page: number): void {
  if (page < 1 || page > archivedLeadsLastPage.value || archivedLeadsLoading.value) return
  void loadArchivedLeads(page)
}
function changeArchivedLeadsPageSize(value: string): void {
  const size = Number(value)
  if (![10, 25, 50].includes(size)) return
  archivedLeadsPerPage.value = size
  void loadArchivedLeads(1)
}
function clearArchivedLeadsSearch(): void {
  archivedLeadsQuery.value = ''
  void loadArchivedLeads(1)
}
function anonymizeEligibleLead(leadId: string, version: number): void {
  if (!window.confirm('Anonimizacja jest nieodwracalna dla danych kontaktowych leada. Dokumenty formalne i dane kursanta pozostają bez zmian. Kontynuować?')) return
  void run(async () => {
    await api(base + '/' + leadId + '/anonymize', {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({ confirmation: 'ANONYMIZE', reason_code: 'retention_elapsed', expected_version: version }),
    })
    await loadRetentionPreview()
    await loadArchivedLeads()
    notice.value = 'Zanonimizowano dane leada; dowody i dokumentacja formalna pozostały zachowane.'
  })
}
function restoreEligibleLead(leadId: string, version: number): void {
  void run(async () => {
    await api(base + '/' + leadId + '/restore', {
      method: 'POST',
      idempotent: true,
      headers: { 'If-Match': '"v' + version + '"' },
      body: JSON.stringify({ reason_code: 'retention_review_restore' }),
    })
    await loadRetentionPreview()
    await loadArchivedLeads()
    notice.value = 'Przywrócono lead.'
  })
}
function archiveSelectedLead(): void {
  const lead = selected.value
  if (!lead || !window.confirm('Zarchiwizować ten lead? Można go później przywrócić.')) return
  void run(async () => {
    await api(base + '/' + lead.id + '/archive', {
      method: 'POST',
      idempotent: true,
      headers: { 'If-Match': '"v' + lead.version + '"' },
      body: JSON.stringify({ reason_code: 'operator_archived' }),
    })
    selected.value = null
    await load()
    await loadArchivedLeads()
    notice.value = 'Zarchiwizowano lead. Rekord i historia nie zostały usunięte.'
  })
}
function openStudentAttention(item: { studentId: string; courseId: string }): void {
  window.location.assign('/kalendarz?schedule_student=' + encodeURIComponent(item.studentId) + '&schedule_course=' + encodeURIComponent(item.courseId))
}

function openQueuedLead(lead: LeadSelection): void {
  if (busy.value) return
  showAllTasks()
  selectLead(lead, true)
}
function selectLead(lead: LeadSelection, focus = false): void {
  void run(async () => {
    failedSelection.value = null
    failedSelectionFailure.value = null
    selected.value = null
    resetCandidates()
    formOpen.value = false
    try {
      await refreshDetail(lead.id)
      if (focus) {
        await nextTick()
        detailPanel.value?.focus()
      }
    } catch (caught: unknown) {
      failedSelection.value = { id: lead.id, first_name: lead.first_name, last_name: lead.last_name }
      failedSelectionFailure.value = salesCrmReadFailure(caught, 'szczegółów leada ' + lead.first_name + ' ' + lead.last_name)
      throw caught
    }
  })
}
function search(): void { page.value = 1; void run(load) }
type SalesReportDrilldown = {
  key: 'status' | 'source_code' | 'preferred_contact_channel' | 'requested_category_id' | 'assigned_membership_id'
  value: string
}
function applyReportDrilldown(selection: SalesReportDrilldown): void {
  if (!selection.value || busy.value) return
  query.value = ''
  filter.value = ''
  assignedMembershipId.value = ''
  sourceCodeFilter.value = ''
  categoryFilter.value = ''
  contactChannelFilter.value = ''
  createdFromFilter.value = ''
  createdToFilter.value = ''
  followUpFilter.value = 'all'
  filterFields[selection.key].value = selection.value
  page.value = 1
  void run(async () => {
    await load()
    notice.value = 'Raport: pokazano leady pasujące do wybranego zestawienia.'
  })
}
function clearFilters(): void {
  query.value = ''
  filter.value = ''
  assignedMembershipId.value = ''
  sourceCodeFilter.value = ''
  categoryFilter.value = ''
  contactChannelFilter.value = ''
  createdFromFilter.value = ''
  createdToFilter.value = ''
  followUpFilter.value = 'all'
  page.value = 1
  void run(load)
}
function toggleNewLeads(): void {
  void run(async () => {
    const params = new URLSearchParams(appliedParams.value)
    if (showingNewLeads.value) params.delete('status')
    else params.set('status', 'new')
    params.set('page', '1')
    await fetchList(params)
    filter.value = params.get('status') ?? ''
  })
}
function showContacts(windowFilter: 'all' | 'overdue' | 'upcoming'): void {
  void run(async () => {
    const params = new URLSearchParams(appliedParams.value)
    if (windowFilter === 'all') params.delete('overdue')
    else params.set('overdue', String(windowFilter === 'overdue'))
    params.set('page', '1')
    await fetchList(params)
    followUpFilter.value = windowFilter
  })
}
function retryInitialList(): void {
  const params = initialQuery
  if (params) void run(() => fetchList(params))
}
function refreshList(): void {
  void run(() => fetchList(appliedParams.value))
}
function goToPage(targetPage: number): void {
  if (busy.value || targetPage < 1 || targetPage > lastPage.value || targetPage === page.value) return
  const params = new URLSearchParams(appliedParams.value)
  params.set('page', String(targetPage))
  void run(() => fetchList(params))
}
async function changePageSize(event: Event): Promise<void> {
  const select = event.target as HTMLSelectElement
  const size = Number(select.value)
  if (busy.value || !pageSizes.includes(size) || size === leadsPerPage.value) return
  const params = new URLSearchParams(appliedParams.value)
  params.set('page', '1')
  params.set('per_page', String(size))
  await run(() => fetchList(params))
  select.value = String(leadsPerPage.value)
}
type Fields = typeof form.value
type Field = keyof Fields
const fieldNames: Record<Field, string> = {
  first_name: 'Imię', last_name: 'Nazwisko', phone: 'Telefon', email: 'E-mail',
  preferred_contact_channel: 'Kanał kontaktu', requested_category_id: 'Kategoria',
  source_code: 'Źródło', preferred_location_id: 'Lokalizacja', next_follow_up_at: 'Następny kontakt',
}
let editBase: { id: string; version: number; fields: Fields } | null = null
const stale = ref(false)
const conflicts = ref<{ key: Field; mine: string; current: string }[]>([])
function displayField(key: Field, value: string): string {
  if (!value) return 'brak'
  if (key === 'preferred_location_id') return locationLabel(value)
  if (key === 'requested_category_id') return categoryLabel(value)
  if (key === 'preferred_contact_channel') return contactChannelLabels[value] ?? value
  return value
}
function resolveField(key: Field, value: string): void {
  form.value[key] = value
  conflicts.value = conflicts.value.filter(item => item.key !== key)
}
function compareDraft(): void {
  void run(async () => {
    const original = editBase
    if (!original || original.id !== selected.value?.id) return
    await refreshDetail(original.id)
    const draft = { ...form.value }
    openForm(true)
    for (const key of Object.keys(fieldNames) as Field[]) {
      const current = form.value[key]
      const mine = draft[key]
      if (mine === original.fields[key] || mine === current) continue
      if (key === 'next_follow_up_at' && selected.value?.status === 'withdrawn') continue
      if (current === original.fields[key]) form.value[key] = mine
      else conflicts.value.push({ key, mine, current })
    }
    notice.value = 'Pobrano aktualne dane. Sprawdź formularz przed zapisaniem.'
  })
}
function parseCsv(source: string): string[][] {
  const rows: string[][] = []; let row: string[] = []; let cell = ''; let quoted = false
  for (let index = 0; index < source.length; index++) {
    const char = source[index]
    if (quoted) {
      if (char === '"' && source[index + 1] === '"') { cell += '"'; index++ }
      else if (char === '"') quoted = false
      else cell += char
    } else if (char === '"' && cell.length === 0) quoted = true
    else if (char === ',') { row.push(cell); cell = '' }
    else if (char === '\n' || char === '\r') {
      if (char === '\r' && source[index + 1] === '\n') index++
      row.push(cell); cell = ''; if (row.some(value => value.trim())) rows.push(row); row = []
    } else cell += char
  }
  if (quoted) throw new Error('Plik CSV zawiera niedomknięte pole w cudzysłowie.')
  row.push(cell); if (row.some(value => value.trim())) rows.push(row)
  return rows
}
function normalizedPhone(value: string | null): string { return (value ?? '').replace(/[^0-9+]/g, '').replace(/(?!^)\+/g, '') }
function openCsvImport(): void { importRows.value = []; importFileName.value = ''; importError.value = ''; importSummary.value = ''; importPreflightFailed.value = false; importOpen.value = true }
async function readCsvImport(event: Event): Promise<void> {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) return
  importLoading.value = true; importRows.value = []; importError.value = ''; importSummary.value = ''; importPreflightFailed.value = false; importFileName.value = file.name
  try {
    const parsed = parseCsv(await file.text())
    if (parsed.length < 2) throw new Error('Plik musi zawierać nagłówek i co najmniej jeden rekord.')
    const headers = parsed[0].map(value => value.trim().toLowerCase())
    if (!headers.includes('first_name') || !headers.includes('last_name') || (!headers.includes('phone') && !headers.includes('email'))) throw new Error('Wymagane kolumny: first_name, last_name oraz co najmniej jedna z: phone, email.')
    const get = (cells: string[], key: string) => { const i = headers.indexOf(key); return i < 0 ? '' : (cells[i] ?? '').trim() }
    const sourceRows = parsed.slice(1)
    if (sourceRows.length > 50) throw new Error('Jednorazowy import jest ograniczony do 50 rekordów.')
    const seenPhones = new Set<string>(), seenEmails = new Set<string>()
    importRows.value = sourceRows.map((cells, offset) => {
      const first_name = get(cells, 'first_name'), last_name = get(cells, 'last_name')
      const phone = get(cells, 'phone') || null, email = get(cells, 'email').toLowerCase() || null
      const channel = get(cells, 'preferred_contact_channel').toLowerCase() || null, source_code = get(cells, 'source_code') || null
      let error = ''
      if (!first_name || !last_name) error = 'Brak imienia lub nazwiska.'
      else if (!phone && !email) error = 'Brak telefonu i e-maila.'
      else if (phone && !/^\+?[0-9]{6,15}$/.test(normalizedPhone(phone))) error = 'Nieprawidłowy telefon.'
      else if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) error = 'Nieprawidłowy e-mail.'
      else if (channel && !['phone', 'email', 'sms'].includes(channel)) error = 'Nieznany preferred_contact_channel.'
      else if (source_code && source_code.length > 40) error = 'source_code może mieć maksymalnie 40 znaków.'
      const normalized = normalizedPhone(phone)
      const repeated = Boolean((normalized && seenPhones.has(normalized)) || (email && seenEmails.has(email)))
      if (normalized) seenPhones.add(normalized)
      if (email) seenEmails.add(email)
      return { line: offset + 2, payload: { first_name, last_name, phone, email, preferred_contact_channel: channel, source_code }, duplicateNames: repeated ? ['Powtórzony rekord w tym pliku'] : [], create: !error && !repeated, state: error ? 'invalid' : repeated ? 'duplicate' : 'ready', error: error || (repeated ? 'Ten kontakt występuje już w pliku.' : ''), idempotencyKey: crypto.randomUUID() }
    })
    for (const row of importRows.value) {
      if (row.state === 'invalid' || row.duplicateNames.length) continue
      const matches = new Map<string, Lead>()
      for (const contact of [row.payload.email, row.payload.phone].filter((item): item is string => Boolean(item))) {
        const params = new URLSearchParams({ q: contact, page: '1', per_page: '100' })
        const result = await api<{ data: Lead[] }>(base + '?' + params)
        for (const lead of result.data.data) {
          if ((row.payload.email && lead.email?.toLowerCase() === row.payload.email) || (row.payload.phone && normalizedPhone(lead.phone) === normalizedPhone(row.payload.phone))) matches.set(lead.id, lead)
        }
      }
      if (matches.size) { row.duplicateNames = [...matches.values()].map(lead => lead.first_name + ' ' + lead.last_name); row.state = 'duplicate'; row.error = 'Znaleziono podobny kontakt. Domyślnie pominięty; zaznacz, aby mimo to utworzyć osobny lead.'; row.create = false }
    }
    importSummary.value = 'Preflight serwera zakończony. Sprawdź duplikaty i wybierz rekordy do importu.'
  } catch (caught: unknown) { importPreflightFailed.value = true; importError.value = caught instanceof Error ? caught.message : fail(caught) }
  finally { importLoading.value = false }
}
async function commitCsvImport(): Promise<void> {
  if (importCommitting.value || importLoading.value || importPreflightFailed.value) return
  importCommitting.value = true; importError.value = ''; let succeeded = 0; let failed = 0
  try {
    for (const row of importRows.value) {
      if (!row.create || !['ready', 'duplicate', 'failed'].includes(row.state)) continue
      try {
        await api<Lead>(base, { method: 'POST', headers: { 'Idempotency-Key': row.idempotencyKey }, body: JSON.stringify(row.payload) })
        row.state = 'imported'; row.error = ''; succeeded++
      } catch (caught: unknown) { row.state = 'failed'; row.error = fail(caught); failed++ }
    }
    importSummary.value = 'Utworzono: ' + succeeded + '. Błędy: ' + failed + '.'
    if (succeeded) await load()
  } finally { importCommitting.value = false }
}
function openForm(edit: boolean): void {
  failedSelection.value = null
  editing.value = edit
  form.value = edit && selected.value ? { first_name: selected.value.first_name, last_name: selected.value.last_name, phone: selected.value.phone ?? '', email: selected.value.email ?? '', preferred_contact_channel: selected.value.preferred_contact_channel ?? '', requested_category_id: selected.value.requested_category_id ?? '', source_code: selected.value.source_code ?? '', preferred_location_id: selected.value.preferred_location_id ?? '', next_follow_up_at: localDateTimeValue(selected.value.next_follow_up_at) } : { first_name: '', last_name: '', phone: '', email: '', preferred_contact_channel: '', requested_category_id: '', source_code: '', preferred_location_id: '', next_follow_up_at: '' }
  editBase = edit && selected.value ? { id: selected.value.id, version: selected.value.version, fields: { ...form.value } } : null
  stale.value = false
  conflicts.value = []
  formOpen.value = true
}
async function post(path: string, payload: Record<string, unknown>, version?: number): Promise<Lead> {
  const body = JSON.stringify(payload)
  const signature = JSON.stringify([path, body, version])
  if (command?.signature !== signature) command = { signature, key: crypto.randomUUID() }
  const headers: Record<string, string> = { 'Idempotency-Key': command.key }
  if (version !== undefined) headers['If-Match'] = '"v' + version + '"'
  const result = await api<Lead>(path, { method: 'POST', headers, body })
  command = null
  return result.data
}
function saveLead(): void {
  void run(async () => {
    const followUpUnchanged = editing.value
      && editBase !== null
      && editBase.id === selected.value?.id
      && form.value.next_follow_up_at === editBase.fields.next_follow_up_at
    const payload = { first_name: form.value.first_name.trim(), last_name: form.value.last_name.trim(), phone: form.value.phone.trim() || null, email: form.value.email.trim() || null, preferred_contact_channel: form.value.preferred_contact_channel || null, requested_category_id: form.value.requested_category_id || null, source_code: form.value.source_code.trim() || null, preferred_location_id: form.value.preferred_location_id || null, next_follow_up_at: editing.value && (selected.value?.status === 'withdrawn' || followUpUnchanged) ? undefined : (form.value.next_follow_up_at || null) }
    if (!payload.phone && !payload.email) throw new Error('Podaj telefon lub e-mail.')
    if (stale.value || conflicts.value.length) return
    let lead: Lead
    if (editing.value) {
      const original = editBase
      if (!original || selected.value?.id !== original.id) return
      const changes = Object.fromEntries(Object.entries(payload).filter(([key]) => form.value[key as Field] !== original.fields[key as Field]))
      try {
        lead = (await api<Lead>(base + '/' + original.id, { method: 'PATCH', headers: { 'If-Match': '"v' + original.version + '"' }, body: JSON.stringify(changes) })).data
      } catch (caught: unknown) {
        if (!(caught instanceof ApiError) || caught.status !== 409 || caught.code !== 'RESOURCE_VERSION_CONFLICT') throw caught
        stale.value = true
        return
      }
    } else {
      lead = await post(base, payload)
    }
    formOpen.value = false
    await refreshAfterConfirmedWrite(lead.id, 'Zapisano lead.')
  })
}
async function refreshAfterConfirmedWrite(leadId: string, successMessage: string): Promise<void> {
  projectionRefreshFailed.value = false
  projectionLeadId.value = leadId
  // Confirm the successful write immediately; projection refresh is follow-up work.
  notice.value = successMessage
  try {
    await Promise.all([load(), refreshDetail(leadId)])
    projectionLeadId.value = ''
  } catch {
    projectionRefreshFailed.value = true
  }
}
function retryProjectionRefresh(): void {
  const leadId = projectionLeadId.value
  if (busy.value || !leadId) return
  void run(async () => {
    await load()
    await refreshDetail(leadId)
    projectionRefreshFailed.value = false
    projectionLeadId.value = ''
    notice.value = 'Odświeżono widok zapisanej zmiany.'
  })
}
function toggleLeadSelection(leadId: string, checked: boolean): void {
  selectedLeadIds.value = checked
    ? [...new Set([...selectedLeadIds.value, leadId])]
    : selectedLeadIds.value.filter(id => id !== leadId)
  bulkResult.value = null
  bulkTaskResult.value = null
  bulkTransitionResult.value = null
}
function toggleVisibleLeadSelection(checked: boolean): void {
  selectedLeadIds.value = checked ? leads.value.map(lead => lead.id) : []
  bulkResult.value = null
  bulkTaskResult.value = null
  bulkTransitionResult.value = null
}
function bulkAssignSelected(): void {
  const chosen = leads.value.filter(lead => selectedLeadIds.value.includes(lead.id))
  const member = members.value.find(item => item.id === bulkAssignee.value)
  if (!chosen.length || !member || !can('sales_leads.assign')) return
  if (!window.confirm('Przypisać ' + chosen.length + ' wybranych leadów do opiekuna: ' + member.label + '? Każdy lead zostanie zapisany osobnym audytowanym poleceniem.')) return
  void run(async () => {
    let succeeded = 0
    const failedNames: string[] = []
    for (const lead of chosen) {
      try {
        await api<Lead>(base + '/' + lead.id + '/assign', {
          method: 'POST',
          headers: { 'Idempotency-Key': crypto.randomUUID(), 'If-Match': '"v' + lead.version + '"' },
          body: JSON.stringify({ assigned_membership_id: member.id }),
        })
        succeeded++
      } catch {
        failedNames.push(lead.first_name + ' ' + lead.last_name)
      }
    }
    selectedLeadIds.value = []
    bulkResult.value = { succeeded, failedNames }
    await load()
    if (selected.value && chosen.some(lead => lead.id === selected.value?.id) && succeeded > 0) {
      await refreshDetail(selected.value.id)
    }
    notice.value = 'Masowe przypisanie zakończone: ' + succeeded + ' zapisano, ' + failedNames.length + ' wymaga sprawdzenia.'
  })
}
function bulkTransitionSelected(): void {
  const chosen = selectedLeads.value.filter(lead => (graph[lead.status] ?? []).includes(bulkTargetStatus.value))
  const reasonOptions = reasons[bulkTargetStatus.value] ?? []
  if (!chosen.length || chosen.length !== selectedLeads.value.length || !can('sales_leads.transition')) return
  if (reasonOptions.length && !reasonOptions.includes(bulkTransitionReason.value)) return
  const targetLabel = labels[bulkTargetStatus.value] ?? bulkTargetStatus.value
  if (!window.confirm('Zmienić etap ' + chosen.length + ' wybranych leadów na „' + targetLabel + '”? Każda zmiana zostanie zapisana osobnym audytowanym poleceniem.')) return
  void run(async () => {
    let succeeded = 0
    const failedNames: string[] = []
    for (const lead of chosen) {
      try {
        await api<Lead>(base + '/' + lead.id + '/transitions', {
          method: 'POST',
          headers: { 'Idempotency-Key': crypto.randomUUID(), 'If-Match': '"v' + lead.version + '"' },
          body: JSON.stringify({ target_status: bulkTargetStatus.value, reason_code: reasonOptions.length ? bulkTransitionReason.value : null }),
        })
        succeeded++
      } catch {
        failedNames.push(lead.first_name + ' ' + lead.last_name)
      }
    }
    selectedLeadIds.value = []
    bulkTransitionResult.value = { succeeded, failedNames }
    await load()
    if (selected.value && chosen.some(lead => lead.id === selected.value?.id) && succeeded > 0) await refreshDetail(selected.value.id)
    notice.value = 'Masowa zmiana etapu zakończona: ' + succeeded + ' zapisano, ' + failedNames.length + ' wymaga sprawdzenia.'
  })
}
function bulkCreateFollowUpTasks(): void {
  const chosen = selectedLeads.value
  const member = members.value.find(item => item.id === bulkTaskAssignee.value)
  const title = bulkTaskTitle.value.trim()
  if (!chosen.length || !member || !title || !bulkTaskDue.value
    || bulkTaskEligibleCount.value !== chosen.length
    || !can('sales_lead_tasks.view') || !can('sales_lead_tasks.manage')) return
  if (!window.confirm('Utworzyć zadanie „' + title + '” dla ' + chosen.length + ' wybranych leadów, z terminem ' + bulkTaskDue.value + ' i wykonawcą: ' + member.label + '? Każde zadanie zostanie zapisane osobnym poleceniem audytowanym. Nie będą wysyłane wiadomości ani przypomnienia.')) return
  void run(async () => {
    let succeeded = 0
    const failedNames: string[] = []
    for (const lead of chosen) {
      try {
        await api<Task>(base + '/' + lead.id + '/tasks', {
          method: 'POST',
          headers: { 'Idempotency-Key': crypto.randomUUID() },
          body: JSON.stringify({
            title,
            due_at: bulkTaskDue.value,
            assigned_membership_id: member.id,
          }),
        })
        succeeded++
      } catch {
        failedNames.push(lead.first_name + ' ' + lead.last_name)
      }
    }
    selectedLeadIds.value = []
    bulkTaskResult.value = { succeeded, failedNames }
    bulkTaskTitle.value = ''
    bulkTaskDue.value = ''
    bulkTaskAssignee.value = ''
    await load()
    if (selected.value && chosen.some(lead => lead.id === selected.value?.id) && succeeded > 0) {
      await refreshDetail(selected.value.id)
    }
    notice.value = 'Masowe tworzenie zadań zakończone: ' + succeeded + ' zapisano, ' + failedNames.length + ' wymaga ręcznej weryfikacji.'
  })
}
function mutate(suffix: string, payload: Record<string, unknown>): void {
  void run(async () => {
    const lead = selected.value
    if (!lead) return
    await post(base + '/' + lead.id + '/' + suffix, payload, lead.version)
    if (suffix === 'tasks' && !payload.action) clearTaskDraft()
    await refreshAfterConfirmedWrite(lead.id, 'Zapisano zmianę.')
  })
}
function clearTaskDraft(): void {
  taskTitle.value = ''
  taskDue.value = ''
  taskAssignee.value = ''
  taskPriority.value = 2
}
function addTask(): void {
  mutate('tasks', { title: taskTitle.value, due_at: taskDue.value, assigned_membership_id: taskAssignee.value, priority: taskPriority.value })
}
function resetCandidates(): void {
  candidateRequestSequence++
  candidatesLoading.value = false
  candidatesLoaded.value = false
  candidateError.value = null
  candidates.value = []
  candidateId.value = ''
  confirmDuplicate.value = false
}
function findCandidates(): void {
  void run(async () => {
    const lead = selected.value
    if (!lead) return
    resetCandidates()
    const request = ++candidateRequestSequence
    candidatesLoading.value = true
    try {
      const result = (await api<{ data: Candidate[] }>(base + '/' + lead.id + '/duplicate-candidates')).data.data
      if (request !== candidateRequestSequence || selected.value?.id !== lead.id || selected.value.version !== lead.version) return
      candidates.value = result
      candidatesLoaded.value = true
    } catch (caught: unknown) {
      if (request !== candidateRequestSequence || selected.value?.id !== lead.id || selected.value.version !== lead.version) return
      candidateError.value = salesCrmReadFailure(caught, 'kandydatów na duplikaty')
    } finally {
      if (request === candidateRequestSequence && selected.value?.id === lead.id && selected.value.version === lead.version) candidatesLoading.value = false
    }
  })
}
function convert(mode: string): void {
  const requestedCategoryId = selected.value?.requested_category_id ?? ''
  const confirmed = requestedCategoryId ? confirmedCategoryId.value || requestedCategoryId : ''
  const requestedLabel = requestedCategoryId ? categoryLabel(requestedCategoryId) : 'nie wskazano'
  const confirmedLabel = confirmed ? categoryLabel(confirmed) : 'nie wskazano'
  if (requestedCategoryId && !confirmed) {
    notice.value = 'Wybierz kategorię do potwierdzenia przed konwersją.'
    return
  }
  const categoryChange = requestedCategoryId && requestedCategoryId !== confirmed
    ? ' Kategoria zapytania pozostanie zachowana w historii; potwierdzona kategoria będzie zapisana w audycie.'
    : ''
  if (!window.confirm('Kategoria wskazana w zapytaniu: ' + requestedLabel + '. Kategoria potwierdzona: ' + confirmedLabel + '.' + categoryChange + ' Potwierdź konwersję. Nie zostanie przydzielony kurs ani licencja.')) return
  const categoryPayload = confirmed ? { confirmed_category_id: confirmed } : {}
  mutate('convert', mode === 'create_student'
    ? { mode, confirm_duplicate: confirmDuplicate.value, ...categoryPayload }
    : { mode, student_id: candidateId.value, ...categoryPayload })
}
let followUpClock: number | undefined
onUnmounted(() => window.clearInterval(followUpClock))
onMounted(() => {
  if (!can('sales_leads.view')) return
  followUpClock = window.setInterval(() => {
    now.value = serverAsOfEpoch + Math.max(0, performance.now() - serverAsOfMonotonic)
  }, 60_000)
  void run(load)
  void loadPrivacyPolicy()
  void loadArchivedLeads()
})
const lookupNames = {
  categories: 'Kategorie prawa jazdy',
  members: 'Opiekunowie',
  locations: 'Lokalizacje',
}
type Lookup = keyof typeof lookupNames
const failedLookups = ref<Lookup[]>([])
const lookupErrors = ref<Record<Lookup, SalesCrmReadFailure | null>>({ categories: null, members: null, locations: null })
async function loadLookup(key: Lookup): Promise<void> {
  if (!can('sales_leads.view')) return
  try {
    if (key === 'categories') {
      categories.value = (await api<DrivingCategory[]>('/api/v1/driving-categories')).data
      categoriesLoaded.value = true
    } else if (key === 'members') {
      if (!can('sales_leads.assign') && !can('sales_lead_tasks.manage')) return
      members.value = (await api<{ data: Member[] }>('/api/v1/sales/members')).data.data
    } else {
      if (!can('locations.view')) return
      locations.value = (await api<Location[]>('/api/v1/locations')).data.filter(item => !item.archived_at)
      locationsLoaded.value = true
    }
    failedLookups.value = failedLookups.value.filter(item => item !== key)
    lookupErrors.value[key] = null
  } catch (caught: unknown) {
    lookupErrors.value[key] = salesCrmReadFailure(caught, lookupNames[key])
    if (!failedLookups.value.includes(key)) failedLookups.value.push(key)
  }
}
async function loadLookups(): Promise<void> {
  await loadLookup('categories')
  await loadLookup('members')
  await loadLookup('locations')
}
async function retryLookup(key: Lookup): Promise<void> {
  if (busy.value || !failedLookups.value.includes(key) || !lookupErrors.value[key]?.retryable) return
  busy.value = true
  try { await loadLookup(key) } finally { busy.value = false }
}

function restoreView(value: { filter: typeof filter.value; followUpFilter: typeof followUpFilter.value; assignedMembershipId: typeof assignedMembershipId.value; categoryFilter: typeof categoryFilter.value; contactChannelFilter: typeof contactChannelFilter.value; createdFromFilter: typeof createdFromFilter.value; createdToFilter: typeof createdToFilter.value; sort: typeof sort.value; direction: typeof direction.value }) {
  filter.value = value.filter
  followUpFilter.value = value.followUpFilter
  assignedMembershipId.value = value.assignedMembershipId
  categoryFilter.value = value.categoryFilter
  contactChannelFilter.value = value.contactChannelFilter
  createdFromFilter.value = value.createdFromFilter
  createdToFilter.value = value.createdToFilter
  sort.value = value.sort
  direction.value = value.direction
  query.value = ''
  sourceCodeFilter.value = ''
  search()
}
</script>

<template>
  <div class="app-shell">
    <aside class="sidebar">
      <a
        class="brand"
        href="/"
      >
        OSK
        <strong>
          Panel
        </strong>
      </a>
      <nav
        class="main-nav"
        aria-label="Główna nawigacja"
      >
        <a href="/">
          Panel główny
        </a>
        <a href="/kursanci">
          Kursanci
        </a>
        <a href="/zapytania">
          Zapytania publiczne
        </a>
        <a
          class="active"
          href="/sprzedaz"
          aria-current="page"
        >
          CRM sprzedaży
        </a>
        <a href="/kalendarz">
          Kalendarz
        </a>
        <a href="/ustawienia">
          Ustawienia
        </a>
      </nav>
    </aside>
    <main class="workspace sales-workspace">
      <header class="workspace-header">
        <h1>
          CRM sprzedaży
        </h1>
        <button
          v-if="can('crm_communication_templates.view')"
          type="button"
          class="button secondary"
          :disabled="busy"
          @click="templatesOpen = !templatesOpen"
        >
          Szablony komunikacji
        </button>
        <button
          v-if="can('sales_segments.view')"
          type="button"
          class="button secondary"
          :disabled="busy"
          @click="segmentsOpen = !segmentsOpen"
        >
          Segmentacja biura
        </button>
        <button
          v-if="can('sales_leads.view') && can('sales_leads.create')"
          type="button"
          class="button primary"
          :disabled="busy"
          @click="openForm(false)"
        >
          Dodaj lead
        </button>
        <button
          v-if="can('sales_leads.view') && can('sales_leads.create')"
          ref="importTrigger"
          type="button"
          class="button secondary"
          :disabled="busy"
          @click="openCsvImport"
        >
          Importuj CSV
        </button>
      </header>
      <CommunicationTemplatesPanel
        v-if="templatesOpen && can('crm_communication_templates.view')"
        :can-manage="can('crm_communication_templates.manage')"
      />
      <section
        v-if="(segmentsOpen && can('sales_segments.view')) || (can('crm_office_segments.view_students') && can('students.view') && can('courses.view'))"
        class="sales-card sales-office-segmentation-workspace"
        aria-label="Warsztat segmentacji biura"
      >
        <h2>Segmentacja biura — leady i kursanci</h2>
        <p>Wybierz właściwy typ segmentu. Zakres danych i dozwolone operacje są ponownie sprawdzane według uprawnień dla leadów albo kursantów.</p>
        <SalesCrmSegmentsPanel
          v-if="segmentsOpen && can('sales_segments.view')"
          :can-manage="can('sales_segments.manage') || can('sales_segments.manage_all')"
          :can-assign="can('sales_leads.assign')"
          :can-task="can('sales_lead_tasks.manage')"
          :can-tag="can('sales_lead_tags.manage')"
          :can-note="can('crm_notes.manage')"
          :can-transition="can('sales_leads.transition')"
          :show-office-bulk-actions="false"
        />
        <OfficeStudentSegmentsPanel
          v-if="can('crm_office_segments.view_students') && can('students.view') && can('courses.view')"
          :active="segmentsOpen"
          :can-view="can('crm_office_segments.view_students') && can('students.view') && can('courses.view')"
          :can-manage="can('crm_office_segments.manage_students') && can('crm_office_segments.view_students')"
          :can-finance="can('student_finance.view')"
          :can-progress="can('students.progress.view')"
          :can-calendar="can('calendar.view')"
          :can-stage="can('courses.stage.change') && can('crm_office_segment_actions.execute_students')"
          :can-assign-owner="can('courses.edit') && can('staff.view') && can('crm_office_segment_actions.execute_students')"
          :show-bulk-actions="false"
        />
        <OfficeBulkActionsPanel
          v-if="segmentsOpen || (can('crm_office_segments.view_students') && can('students.view') && can('courses.view'))"
          :active="segmentsOpen || (can('crm_office_segments.view_students') && can('students.view') && can('courses.view'))"
          :can-lead-view="segmentsOpen && can('sales_segments.view') && can('sales_leads.view')"
          :can-lead-assign="can('sales_leads.assign')"
          :can-lead-task="can('sales_lead_tasks.manage')"
          :can-lead-transition="can('sales_leads.transition')"
          :can-student-view="can('crm_office_segments.view_students') && can('students.view') && can('courses.view')"
          :can-student-task="can('sales_lead_tasks.manage') && can('crm_office_segment_actions.execute_students')"
          :can-student-stage="can('courses.stage.change') && can('crm_office_segment_actions.execute_students')"
          :can-student-owner="can('courses.edit') && can('staff.view') && can('crm_office_segment_actions.execute_students')"
          :can-student-cancel="can('courses.cancel') && can('crm_office_segment_actions.execute_students')"
          :can-student-restore="can('courses.restore') && can('crm_office_segment_actions.execute_students')"
          :can-student-interrupt="can('courses.interrupt') && can('crm_office_segment_actions.execute_students')"
          :can-student-resume="can('courses.resume') && can('crm_office_segment_actions.execute_students')"
          :can-student-record-owner="can('students.owner.assign') && can('staff.view') && can('crm_office_segment_actions.execute_students')"
        />
      </section>
      <section
        v-if="importOpen"
        ref="importDialog"
        class="sales-card"
        role="dialog"
        aria-modal="true"
        aria-labelledby="sales-crm-import-title"
        tabindex="-1"
        @keydown="handleImportDialogKeydown"
      >
        <h2 id="sales-crm-import-title">
          Import leadów z CSV
        </h2>
        <p>
          Plik UTF-8, maksymalnie 50 rekordów. Kolumny: first_name, last_name, phone, email,
          preferred_contact_channel, source_code.
        </p>
        <label>
          Plik CSV
          <input
            type="file"
            accept=".csv,text/csv"
            :disabled="importLoading || importCommitting"
            @change="readCsvImport"
          >
        </label>
        <p v-if="importFileName">
          Plik: {{ importFileName }}
        </p>
        <p
          v-if="importLoading"
          role="status"
        >
          Sprawdzanie rekordów po stronie serwera…
        </p>
        <p
          v-if="importSummary"
          role="status"
        >
          {{ importSummary }}
        </p>
        <p
          v-if="importError"
          role="alert"
        >
          {{ importError }}
        </p>
        <table v-if="importRows.length">
          <thead>
            <tr>
              <th>Wiersz</th>
              <th>Kontakt</th>
              <th>Preflight</th>
              <th>Import</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in importRows"
              :key="row.line"
            >
              <td>
                {{ row.line }}
              </td>
              <td>
                {{ row.payload.first_name }} {{ row.payload.last_name }}
                <br>
                {{ row.payload.phone || row.payload.email }}
              </td>
              <td>
                {{ row.state === 'duplicate' ? 'Duplikat / podobny kontakt' : row.state === 'invalid' ? 'Błędne dane' : row.state === 'imported' ? 'Zaimportowano' : row.state === 'failed' ? 'Błąd zapisu' : 'Gotowy' }}
                <small v-if="row.duplicateNames.length">
                  — {{ row.duplicateNames.join(', ') }}
                </small>
                <small v-if="row.error">
                  {{ row.error }}
                </small>
              </td>
              <td>
                <label>
                  <input
                    v-model="row.create"
                    type="checkbox"
                    :disabled="row.state === 'invalid' || row.state === 'imported' || importCommitting"
                  >
                  Utwórz
                </label>
              </td>
            </tr>
          </tbody>
        </table>
        <div class="sales-actions">
          <button
            type="button"
            class="button primary"
            :disabled="importLoading || importCommitting || importReadyCount === 0"
            @click="commitCsvImport"
          >
            {{ importCommitting ? 'Importowanie…' : 'Importuj wybrane (' + importReadyCount + ')' }}
          </button>
          <button
            type="button"
            class="button secondary"
            :disabled="importLoading || importCommitting"
            @click="importOpen = false"
          >
            Zamknij
          </button>
        </div>
      </section>
      <p
        v-if="!can('sales_leads.view')"
        role="alert"
      >
        Nie masz uprawnień do CRM tej szkoły.
      </p>
      <template v-else>
        <section
          v-if="can('sales_leads.privacy.manage')"
          class="sales-card"
          aria-label="Polityka retencji leadów"
        >
          <h2>Retencja i anonimizacja leadów</h2>
          <p>
            Brak ustawionego okresu oznacza wyłączenie anonimizacji z retencji. Ten proces nie usuwa
            dokumentów formalnych ani danych kursantów.
          </p>
          <form
            class="sales-fields"
            @submit.prevent="savePrivacyPolicy"
          >
            <label>
              Okres retencji (miesiące; puste = wyłączone)
              <input
                v-model="policyRetentionMonths"
                type="number"
                min="1"
                max="120"
                inputmode="numeric"
              >
            </label>
            <label>
              Referencja polityki OSK
              <input
                v-model="policyReference"
                type="text"
                maxlength="160"
                :disabled="policyRetentionMonths === ''"
              >
            </label>
            <label>
              Obowiązuje od
              <input
                v-model="policyEffectiveAt"
                type="datetime-local"
                :disabled="policyRetentionMonths === ''"
              >
            </label>
            <button
              type="submit"
              class="button primary"
              :disabled="busy"
            >
              Zapisz politykę
            </button>
            <button
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="loadPrivacyPolicy"
            >
              Odśwież politykę
            </button>
          </form>
          <p
            v-if="policyError"
            role="alert"
            class="notice error"
          >
            {{ policyError }}
          </p>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || !privacyPolicy.enabled"
            @click="loadRetentionPreview"
          >
            Podgląd rekordów do anonimizacji
          </button>
          <p
            v-if="retentionPreviewError"
            role="alert"
            class="notice error"
          >
            {{ retentionPreviewError }}
          </p>
          <template v-if="retentionPreview">
            <p aria-live="polite">
              Kwalifikujące się leady: {{ retentionPreview.eligible_count }}. Podgląd nie zawiera danych kontaktowych.
            </p>
            <ul>
              <li
                v-for="item in retentionPreview.eligible"
                :key="item.lead_id"
              >
                {{ item.lead_id }} — archiwizacja: {{ formatDateTime(item.archived_at) }}
                <span v-if="item.converted_student"> · powiązany kursant pozostaje bez zmian</span>
                <button
                  v-if="can('sales_leads.archive')"
                  type="button"
                  class="button ghost"
                  :disabled="busy"
                  @click="restoreEligibleLead(item.lead_id, item.version)"
                >
                  Przywróć lead
                </button>
                <button
                  type="button"
                  class="button danger"
                  :disabled="busy"
                  @click="anonymizeEligibleLead(item.lead_id, item.version)"
                >
                  Anonimizuj
                </button>
              </li>
            </ul>
          </template>
        </section>
        <section
          v-if="can('sales_leads.archive')"
          class="sales-card"
          aria-label="Archiwum leadów"
        >
          <h2>Archiwum leadów</h2>
          <p>
            Archiwizacja jest odwracalna. Anonimizowanych rekordów nie można przywrócić.
          </p>
          <form
            class="sales-fields"
            @submit.prevent="searchArchivedLeads"
          >
            <label>
              Szukaj w archiwum
              <input
                v-model="archivedLeadsQuery"
                type="search"
                maxlength="100"
                placeholder="Imię, nazwisko, telefon lub e-mail"
              >
            </label>
            <label>
              Liczba leadów w archiwum
              <select
                :value="archivedLeadsPerPage"
                @change="changeArchivedLeadsPageSize(($event.target as HTMLSelectElement).value)"
              >
                <option :value="10">10</option>
                <option :value="25">25</option>
                <option :value="50">50</option>
              </select>
            </label>
            <button
              type="submit"
              class="button primary"
              :disabled="archivedLeadsLoading"
            >
              Szukaj
            </button>
            <button
              type="button"
              class="button ghost"
              :disabled="archivedLeadsLoading || archivedLeadsQuery === ''"
              @click="clearArchivedLeadsSearch"
            >
              Wyczyść wyszukiwanie
            </button>
          </form>
          <button
            type="button"
            class="button ghost"
            :disabled="archivedLeadsLoading || busy"
            @click="loadArchivedLeads(archivedLeadsPage)"
          >
            Odśwież archiwum
          </button>
          <p
            v-if="archivedLeadsLoading"
            role="status"
          >
            Ładowanie archiwum leadów…
          </p>
          <p
            v-if="archivedLeadsError"
            role="alert"
            class="notice error"
          >
            {{ archivedLeadsError }}
          </p>
          <p
            v-if="!archivedLeadsLoading && !archivedLeadsError"
            aria-live="polite"
          >
            {{ archivedLeadsTotal }} zarchiwizowanych leadów · strona {{ archivedLeadsPage }} z {{ archivedLeadsLastPage }}
          </p>
          <p v-if="!archivedLeadsLoading && !archivedLeadsError && archivedLeads.length === 0">
            {{ archivedLeadsQuery.trim() ? 'Brak zarchiwizowanych leadów pasujących do wyszukiwania.' : 'Brak zarchiwizowanych leadów.' }}
          </p>
          <ul v-if="!archivedLeadsLoading && !archivedLeadsError">
            <li
              v-for="lead in archivedLeads"
              :key="lead.id"
              data-testid="archived-lead-row"
            >
              {{ lead.first_name }} {{ lead.last_name }} · {{ formatDateTime(lead.archived_at) }}
              <span v-if="lead.anonymized"> · zanonimizowany</span>
              <button
                v-if="!lead.anonymized"
                type="button"
                class="button ghost"
                :disabled="busy"
                @click="restoreEligibleLead(lead.id, lead.version)"
              >
                Przywróć
              </button>
            </li>
          </ul>
          <div
            v-if="archivedLeadsLastPage > 1"
            class="sales-actions"
          >
            <button
              type="button"
              class="button ghost"
              :disabled="archivedLeadsLoading || archivedLeadsPage <= 1"
              @click="changeArchivedLeadsPage(archivedLeadsPage - 1)"
            >
              Poprzednia strona archiwum
            </button>
            <span>Strona {{ archivedLeadsPage }} z {{ archivedLeadsLastPage }}</span>
            <button
              type="button"
              class="button ghost"
              :disabled="archivedLeadsLoading || archivedLeadsPage >= archivedLeadsLastPage"
              @click="changeArchivedLeadsPage(archivedLeadsPage + 1)"
            >
              Następna strona archiwum
            </button>
          </div>
        </section>
        <button
          v-if="can('sales_lead_tasks.view')"
          type="button"
          class="button ghost"
          @click="reportOpen = !reportOpen"
        >
          {{ reportOpen ? 'Ukryj raport sprzedaży' : 'Pokaż raport sprzedaży' }}
        </button>
        <button
          v-if="can('sales_lead_tasks.view')"
          type="button"
          class="button ghost"
          :aria-expanded="queueOpen"
          @click="queueOpen = !queueOpen"
        >
          {{ queueOpen ? 'Ukryj kolejkę kontaktów' : 'Kolejka kontaktów' }}
        </button>
        <PrivateViews
          area="leads"
          label="zapytania"
          :filters="{ filter, followUpFilter, assignedMembershipId, categoryFilter, contactChannelFilter, createdFromFilter, createdToFilter, sort, direction }"
          :busy="busy"
          :can-view-team="can('crm_saved_views.view_team')"
          :can-manage-team="can('crm_saved_views.manage_team')"
          @apply="restoreView"
        />
        <SalesContactQueue
          v-if="queueOpen && can('sales_lead_tasks.view')"
          :members="members"
          :busy="busy"
          :revision="queueRevision"
          :can-manage-tasks="can('sales_lead_tasks.manage')"
          @open="openQueuedLead"
        />
        <StudentAttentionQueue
          v-if="queueOpen"
          :revision="queueRevision"
          @open="openStudentAttention"
        />
        <SalesReportPanel
          v-if="reportOpen && can('sales_lead_tasks.view')"
          :labels="labels"
          :busy="busy"
          @drilldown="applyReportDrilldown"
        />
        <p
          v-if="error"
          role="alert"
          class="notice error"
        >
          {{ error }}
        </p>
        <div
          v-if="projectionRefreshFailed"
          class="notice error"
          data-testid="sales-projection-refresh-failed"
        >
          <p role="alert">
            Zmiana została zapisana, ale nie udało się odświeżyć widoku. Nie ponawiaj zapisu — ponów wyłącznie odświeżenie danych.
          </p>
          <button
            type="button"
            class="button ghost"
            :disabled="busy"
            @click="retryProjectionRefresh"
          >
            Odśwież widok bez ponawiania zapisu
          </button>
        </div>
        <p
          v-if="notice"
          role="status"
          class="notice success"
        >
          {{ notice }}
        </p>
        <div
          v-for="key in failedLookups"
          :key="key"
          class="notice error"
          data-testid="sales-lookup-error"
        >
          <span role="alert">{{ lookupErrors[key]?.message ?? (lookupNames[key] + ' — nie udało się pobrać danych.') }}</span>
          <button
            v-if="lookupErrors[key]?.retryable"
            type="button"
            class="button ghost"
            :disabled="busy"
            :aria-label="'Ponów pobieranie: ' + lookupNames[key]"
            @click="retryLookup(key)"
          >
            Ponów pobieranie
          </button>
        </div>
        <form
          class="sales-fields"
          data-testid="sales-lead-filters"
          @submit.prevent="search"
        >
          <label>
            Szukaj leadów
            <input
              v-model="query"
              type="search"
            >
          </label>
          <label>
            Etap
            <select
              v-model="filter"
              data-testid="sales-lead-status-filter"
            >
              <option value="">
                Wszystkie
              </option>
              <option
                v-for="(label, code) in labels"
                :key="code"
                :value="code"
              >
                {{ label }}
              </option>
            </select>
          </label>
          <label v-if="can('sales_leads.assign')">
            Przypisany opiekun
            <select v-model="assignedMembershipId">
              <option value="">Wszyscy opiekunowie</option>
              <option
                v-for="member in members"
                :key="member.id"
                :value="member.id"
              >
                {{ member.label }}
              </option>
            </select>
          </label>
          <label>
            Filtruj według źródła
            <input
              v-model="sourceCodeFilter"
              type="search"
              maxlength="40"
            >
          </label>
          <label v-if="categories.length">
            Filtruj według kategorii
            <select v-model="categoryFilter">
              <option value="">Wszystkie kategorie</option>
              <option
                v-for="category in categories"
                :key="category.id"
                :value="category.id"
              >
                {{ category.label }}
              </option>
            </select>
          </label>
          <label>
            Filtruj według kanału kontaktu
            <select v-model="contactChannelFilter">
              <option value="">Wszystkie kanały</option>
              <option value="phone">Telefon</option>
              <option value="email">E-mail</option>
              <option value="sms">SMS</option>
            </select>
          </label>
          <label>
            Dodano od
            <input
              v-model="createdFromFilter"
              type="date"
            >
          </label>
          <label>
            Dodano do
            <input
              v-model="createdToFilter"
              type="date"
            >
          </label>
          <label>
            Sortuj według
            <select v-model="sort">
              <option value="created_at">Data dodania</option>
              <option value="updated_at">Ostatnia zmiana</option>
              <option value="next_follow_up_at">Następny kontakt</option>
              <option value="status">Etap</option>
              <option value="last_name">Nazwisko</option>
            </select>
          </label>
          <label>
            Kierunek sortowania
            <select v-model="direction">
              <option value="desc">Malejąco</option>
              <option value="asc">Rosnąco</option>
            </select>
          </label>
          <label>
            Termin kontaktu
            <select v-model="followUpFilter">
              <option value="all">Wszystkie terminy</option>
              <option value="overdue">Zaległe kontakty</option>
              <option value="upcoming">Nadchodzące kontakty</option>
            </select>
          </label>
          <button
            type="submit"
            class="button ghost"
            :disabled="busy"
          >
            Szukaj
          </button>
          <button
            type="button"
            class="button ghost"
            :disabled="busy"
            @click="clearFilters"
          >
            Wyczyść filtry
          </button>
        </form>
        <form
          v-if="formOpen"
          class="sales-card sales-fields"
          @submit.prevent="saveLead"
        >
          <h2>
            {{ editing ? 'Edytuj lead' : 'Nowy lead' }}
          </h2>
          <label>
            Imię
            <input
              v-model="form.first_name"
              required
              maxlength="100"
            >
          </label>
          <label>
            Nazwisko
            <input
              v-model="form.last_name"
              required
              maxlength="100"
            >
          </label>
          <label>
            Telefon
            <input
              v-model="form.phone"
              maxlength="40"
            >
          </label>
          <label>
            E-mail
            <input
              v-model="form.email"
              type="email"
              maxlength="254"
            >
          </label>
          <label>
            Preferowany kanał kontaktu
            <select v-model="form.preferred_contact_channel">
              <option value="">Bez preferencji</option>
              <option value="phone">Telefon</option>
              <option value="email">E-mail</option>
              <option value="sms">SMS</option>
            </select>
          </label>
          <label>
            Źródło zapytania
            <input
              v-model="form.source_code"
              maxlength="40"
            >
          </label>
          <label v-if="categories.length">
            Kategoria prawa jazdy
            <select v-model="form.requested_category_id">
              <option value="">Nie określono</option>
              <option
                v-for="category in categories"
                :key="category.id"
                :value="category.id"
              >
                {{ category.label }}
              </option>
            </select>
          </label>
          <label v-if="!editing || selected?.status !== 'withdrawn'">
            Następny kontakt
            <input
              v-model="form.next_follow_up_at"
              type="datetime-local"
            >
          </label>
          <label v-if="can('locations.view')">
            Preferowana lokalizacja
            <select v-model="form.preferred_location_id">
              <option value="">Bez preferencji</option>
              <option
                v-for="location in locations"
                :key="location.id"
                :value="location.id"
              >
                {{ location.name }}
              </option>
            </select>
          </label>
          <div
            v-if="stale"
            role="alert"
          >
            Dane leada zmieniły się podczas edycji. Twój szkic nie został zapisany.
            <button
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="compareDraft"
            >
              Porównaj z aktualnymi danymi
            </button>
          </div>
          <fieldset
            v-for="item in conflicts"
            :key="item.key"
          >
            <legend>Wybierz wartość pola „{{ fieldNames[item.key] }}”</legend>
            <button
              type="button"
              class="button ghost"
              @click="resolveField(item.key, item.current)"
            >
              Zachowaj aktualną wartość ({{ displayField(item.key, item.current) }})
            </button>
            <button
              type="button"
              class="button ghost"
              @click="resolveField(item.key, item.mine)"
            >
              Użyj mojej wartości ({{ displayField(item.key, item.mine) }})
            </button>
          </fieldset>
          <button
            type="submit"
            class="button primary"
            :disabled="busy || stale || conflicts.length > 0"
          >
            Zapisz lead
          </button>
          <button
            type="button"
            class="button ghost"
            :disabled="busy"
            @click="formOpen = false"
          >
            Anuluj
          </button>
        </form>
        <section
          class="sales-card"
          aria-label="Lista leadów"
        >
          <h2>
            Leady <span v-if="lastListRefresh">({{ total }})</span>
          </h2>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || !appliedParams.has('page')"
            @click="refreshList"
          >
            Odśwież listę
          </button>
          <button
            type="button"
            class="button ghost"
            data-testid="sales-leads-export-csv"
            :disabled="busy || listRefreshFailed || leads.length === 0 || !appliedParams.has('page')"
            @click="exportVisibleLeadsCsv"
          >
            Eksportuj widoczną stronę CSV
          </button>
          <div
            v-if="listRefreshFailed && !lastListRefresh"
            class="notice error"
            data-testid="lead-list-initial-error"
          >
            <p role="alert">
              Nie udało się pobrać listy leadów.
            </p>
            <button
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="retryInitialList"
            >
              Ponów pobieranie
            </button>
          </div>
          <div
            v-if="listRefreshFailed && lastListRefresh"
            class="notice error"
            data-testid="lead-list-stale"
          >
            <p role="alert">
              Nie udało się odświeżyć listy. Wyświetlone dane mogą być nieaktualne.
            </p>
            <button
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="refreshList"
            >
              Ponów odświeżanie
            </button>
          </div>
          <span v-if="lastListRefresh">
            Ostatnie odświeżenie listy:
            <time
              data-testid="lead-list-last-refresh"
              :datetime="lastListRefresh"
            >{{ formatDateTime(lastListRefresh) }}</time>
          </span>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || !appliedParams.has('page')"
            @click="toggleNewLeads"
          >
            {{ showingNewLeads ? 'Pokaż wszystkie etapy' : 'Pokaż nowe leady' }}
          </button>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || !appliedParams.has('page')"
            :aria-pressed="activeFollowUp === 'overdue'"
            @click="showContacts('overdue')"
          >
            Pokaż zaległe kontakty
          </button>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || !appliedParams.has('page')"
            :aria-pressed="activeFollowUp === 'upcoming'"
            @click="showContacts('upcoming')"
          >
            Pokaż nadchodzące kontakty
          </button>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || !appliedParams.has('overdue')"
            :aria-pressed="activeFollowUp === 'all'"
            @click="showContacts('all')"
          >
            Wszystkie terminy
          </button>
          <p
            v-if="appliedFilters.length > 0"
            data-testid="sales-applied-filter-count"
          >
            Zastosowane filtry: {{ appliedFilters.length }}
          </p>
          <div
            v-if="appliedFilters.length"
            class="sales-filter-labels"
            role="group"
            aria-label="Aktywne filtry"
          >
            <button
              v-for="item in appliedFilters"
              :key="item.key"
              type="button"
              class="button ghost"
              :disabled="busy"
              :aria-label="'Usuń filtr: ' + item.label"
              @click="removeFilter(item.key)"
            >
              {{ item.label }} <span aria-hidden="true">×</span>
            </button>
          </div>
          <p
            v-if="busy"
            role="status"
          >
            Ładowanie…
          </p>
          <p v-if="lastListRefresh && !leads.length && !busy && !error">
            {{ appliedFilters.length > 0 && total === 0 ? 'Brak leadów spełniających kryteria. Zmień lub wyczyść filtry.' : 'Brak leadów.' }}
          </p>
          <section
            v-if="(can('sales_leads.assign') || (can('sales_lead_tasks.view') && can('sales_lead_tasks.manage'))) && leads.length"
            class="sales-card bulk-assignment"
            aria-label="Masowe działania na leadach"
            data-testid="sales-bulk-assignment"
          >
            <label>
              <input
                type="checkbox"
                :checked="allVisibleLeadsSelected"
                :disabled="busy"
                aria-label="Zaznacz wszystkie leady na tej stronie"
                @change="toggleVisibleLeadSelection(($event.target as HTMLInputElement).checked)"
              >
              Zaznacz wszystkie leady na tej stronie
            </label>
            <p>Wybrane: {{ selectedLeadIds.length }} z {{ leads.length }} widocznych leadów. Operacja obejmuje tylko bieżącą stronę.</p>
            <label v-if="can('sales_leads.assign')">
              Nowy opiekun
              <select
                v-model="bulkAssignee"
                :disabled="busy"
              >
                <option value="">Wybierz pracownika</option>
                <option
                  v-for="member in members"
                  :key="member.id"
                  :value="member.id"
                >
                  {{ member.label }}
                </option>
              </select>
            </label>
            <button
              v-if="can('sales_leads.assign')"
              type="button"
              class="button primary"
              :disabled="busy || !selectedLeadIds.length || !bulkAssignee"
              @click="bulkAssignSelected"
            >
              Przypisz wybrane leady
            </button>
            <div
              v-if="can('sales_leads.transition') && (selectedLeadIds.length > 0 || bulkTransitionResult)"
              class="bulk-lifecycle-transition"
              data-testid="sales-bulk-lifecycle"
            >
              <h3>Zmiana etapu dla wybranych leadów</h3>
              <label>
                Nowy etap
                <select
                  v-model="bulkTargetStatus"
                  :disabled="busy"
                >
                  <option value="">Wybierz etap</option>
                  <option
                    v-for="(label, status) in labels"
                    :key="status"
                    :value="status"
                  >
                    {{ label }}
                  </option>
                </select>
              </label>
              <label v-if="(reasons[bulkTargetStatus] ?? []).length">
                Powód zmiany
                <select
                  v-model="bulkTransitionReason"
                  :disabled="busy"
                >
                  <option value="">Wybierz powód</option>
                  <option
                    v-for="reasonCode in reasons[bulkTargetStatus]"
                    :key="reasonCode"
                    :value="reasonCode"
                  >
                    {{ reasonLabels[reasonCode] }}
                  </option>
                </select>
              </label>
              <p
                v-if="selectedLeadIds.length > 0 && bulkTargetStatus && bulkTransitionEligibleCount !== selectedLeadIds.length"
                role="status"
              >
                Wybrany etap jest niedostępny dla {{ selectedLeadIds.length - bulkTransitionEligibleCount }} zaznaczonych leadów. Zmień zaznaczenie lub etap.
              </p>
              <button
                type="button"
                class="button primary"
                :disabled="busy || !bulkTargetStatus || !selectedLeadIds.length || bulkTransitionEligibleCount !== selectedLeadIds.length || ((reasons[bulkTargetStatus] ?? []).length > 0 && !bulkTransitionReason)"
                @click="bulkTransitionSelected"
              >
                Zmień etap wybranych
              </button>
              <p
                v-if="bulkTransitionResult"
                role="status"
                data-testid="sales-bulk-lifecycle-result"
              >
                Zapisano: {{ bulkTransitionResult.succeeded }} · Niepowodzenia: {{ bulkTransitionResult.failedNames.length }}
                <span v-if="bulkTransitionResult.failedNames.length"> — {{ bulkTransitionResult.failedNames.join(', ') }}</span>
              </p>
            </div>
            <div
              v-if="can('sales_lead_tasks.view') && can('sales_lead_tasks.manage') && selectedLeadIds.length > 0"
              class="bulk-follow-up-task"
            >
              <h3>
                Utwórz zadanie dla wybranych leadów
              </h3>
              <label>
                Treść zadania
                <input
                  v-model="bulkTaskTitle"
                  maxlength="160"
                  :disabled="busy"
                  placeholder="Np. Oddzwonić i potwierdzić zainteresowanie"
                >
              </label>
              <label>
                Termin kontaktu
                <input
                  v-model="bulkTaskDue"
                  type="datetime-local"
                  :disabled="busy"
                >
              </label>
              <label>
                Wykonawca
                <select
                  v-model="bulkTaskAssignee"
                  :disabled="busy"
                >
                  <option value="">
                    Wybierz pracownika
                  </option>
                  <option
                    v-for="member in members"
                    :key="member.id"
                    :value="member.id"
                  >
                    {{ member.label }}
                  </option>
                </select>
              </label>
              <p
                v-if="selectedLeadIds.length && bulkTaskEligibleCount !== selectedLeadIds.length"
                role="status"
              >
                Zadanie można utworzyć tylko dla otwartych leadów. Wybrane zamknięte lub zapisane leady: {{ selectedLeadIds.length - bulkTaskEligibleCount }}.
              </p>
              <button
                type="button"
                class="button primary"
                :disabled="busy || !selectedLeadIds.length || bulkTaskEligibleCount !== selectedLeadIds.length || !bulkTaskTitle.trim() || !bulkTaskDue || !bulkTaskAssignee"
                @click="bulkCreateFollowUpTasks"
              >
                Utwórz zadania dla wybranych
              </button>
              <p class="hint">
                Każdy lead otrzymuje osobne zadanie z własnym kluczem idempotencji. Nie są wysyłane wiadomości ani przypomnienia; niepowodzenia nie są ponawiane automatycznie.
              </p>
            </div>
            <p
              v-if="bulkTaskResult"
              role="status"
              data-testid="sales-bulk-task-result"
            >
              Zapisano zadania: {{ bulkTaskResult.succeeded }} · Do ręcznej weryfikacji: {{ bulkTaskResult.failedNames.length }}
              <span v-if="bulkTaskResult.failedNames.length">
                · Sprawdź: {{ bulkTaskResult.failedNames.join(', ') }}
              </span>
            </p>
            <p
              v-if="bulkResult"
              role="status"
            >
              Zapisano: {{ bulkResult.succeeded }} · Niepowodzenia: {{ bulkResult.failedNames.length }}
              <span v-if="bulkResult.failedNames.length">
                · Sprawdź: {{ bulkResult.failedNames.join(', ') }}
              </span>
            </p>
          </section>
          <ul class="sales-list">
            <li
              v-for="lead in leads"
              :key="lead.id"
            >
              <label v-if="can('sales_leads.assign') || (can('sales_lead_tasks.view') && can('sales_lead_tasks.manage'))">
                <input
                  type="checkbox"
                  :checked="selectedLeadIds.includes(lead.id)"
                  :disabled="busy"
                  :aria-label="'Zaznacz lead: ' + lead.first_name + ' ' + lead.last_name"
                  @change="toggleLeadSelection(lead.id, ($event.target as HTMLInputElement).checked)"
                >
              </label>
              <button
                type="button"
                class="button ghost"
                :disabled="busy"
                :aria-current="selected?.id === lead.id ? 'true' : undefined"
                @click="selectLead(lead)"
              >
                {{ lead.first_name }} {{ lead.last_name }}
              </button>
              <span>
                {{ labels[lead.status] }}
              </span>
              <span data-testid="lead-list-created-at">
                Dodano do CRM:
                <time :datetime="lead.created_at">{{ formatDateTime(lead.created_at) }}</time>
              </span>
              <span data-testid="lead-list-updated-at">
                Ostatnia zmiana:
                <time :datetime="lead.updated_at">{{ formatDateTime(lead.updated_at) }}</time>
              </span>
              <span>
                {{ lead.phone || lead.email }}
              </span>
              <span
                v-if="lead.preferred_contact_channel"
                data-testid="lead-list-channel"
              >
                Preferowany kontakt:
                {{ contactChannelLabels[lead.preferred_contact_channel] ?? 'Nieznany kanał' }}
              </span>
              <span
                v-if="categoriesLoaded && lead.requested_category_id"
                data-testid="lead-list-category"
              >
                Kategoria prawa jazdy: {{ categoryLabel(lead.requested_category_id) }}
              </span>
              <span
                v-if="locationsLoaded && can('locations.view') && lead.preferred_location_id"
                data-testid="lead-list-location"
              >
                Preferowana lokalizacja: {{ locationLabel(lead.preferred_location_id) }}
              </span>
              <span
                v-if="lead.source_code"
                data-testid="lead-list-source"
              >
                Źródło zapytania: {{ lead.source_code }}
              </span>
              <span data-testid="lead-list-assignee">
                {{ lead.assigned_membership_id ? 'Opiekun: ' + leadAssigneeLabel(lead) : 'Bez opiekuna' }}
              </span>
              <span
                v-if="lead.status !== 'withdrawn' && lead.next_follow_up_at"
                data-testid="lead-list-follow-up"
              >
                Następny kontakt:
                <time :datetime="lead.next_follow_up_at">{{ formatDateTime(lead.next_follow_up_at) }}</time>
                <strong v-if="Date.parse(lead.next_follow_up_at) < now">Po terminie</strong>
              </span>
            </li>
          </ul>
          <label>
            Leadów na stronie
            <select
              :value="leadsPerPage"
              :disabled="busy || !appliedParams.has('page')"
              @change="changePageSize"
            >
              <option
                v-for="size in pageSizes"
                :key="size"
                :value="size"
              >
                {{ size }}
              </option>
            </select>
          </label>
          <p
            v-if="leads.length && !busy && !error"
            data-testid="sales-lead-range"
          >
            {{ resultOffset + 1 }}–{{ resultOffset + leads.length }} z {{ total }}
          </p>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || page <= 1"
            @click="goToPage(1)"
          >
            Pierwsza strona
          </button>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || page <= 1"
            @click="goToPage(page - 1)"
          >
            Poprzednia
          </button>
          <span v-if="lastListRefresh">
            {{ page }} / {{ lastPage }}
          </span>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || page >= lastPage"
            @click="goToPage(page + 1)"
          >
            Następna
          </button>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || page >= lastPage"
            @click="goToPage(lastPage)"
          >
            Ostatnia strona
          </button>
        </section>
        <section
          v-if="failedSelection"
          class="sales-card"
          aria-label="Błąd pobierania szczegółów leada"
        >
          <p role="alert">
            {{ failedSelectionFailure?.message ?? ('Nie udało się pobrać szczegółów leada ' + failedSelection.first_name + ' ' + failedSelection.last_name + '.') }}
          </p>
          <button
            v-if="failedSelectionFailure?.retryable"
            type="button"
            class="button ghost"
            :disabled="busy"
            @click="failedSelection && selectLead(failedSelection)"
          >
            Ponów pobieranie szczegółów
          </button>
        </section>
        <section
          v-if="selected"
          ref="detailPanel"
          class="sales-card"
          tabindex="-1"
          aria-label="Szczegóły leada"
        >
          <h2>
            {{ selected.first_name }} {{ selected.last_name }}
          </h2>
          <p>
            {{ labels[selected.status] }}
            <template v-if="selected.status !== 'withdrawn' && selected.phone && phoneHref(selected.phone)">
              · <a
                :href="phoneHref(selected.phone)"
                :aria-label="'Zadzwoń: ' + selected.phone"
              >{{ selected.phone }}</a>
            </template>
            <template v-if="selected.status !== 'withdrawn' && selected.email">
              · <a
                :href="'mailto:' + selected.email"
                :aria-label="'Wyślij e-mail: ' + selected.email"
              >{{ selected.email }}</a>
            </template>
          </p>
          <p
            v-if="selected.status === 'withdrawn'"
            role="status"
          >
            Zapytanie wycofane. Nie kontaktuj się w tej sprawie, nawet jeśli pozostały otwarte zadania.
          </p>
          <p v-if="selected.source_code">
            Źródło zapytania: {{ selected.source_code }}
          </p>
          <p v-if="selected.requested_category_id">
            Kategoria prawa jazdy: {{ categoryLabel(selected.requested_category_id) }}
          </p>
          <p>
            Dodano do CRM: {{ formatDateTime(selected.created_at) }}
          </p>
          <p>
            Ostatnia zmiana: {{ formatDateTime(selected.updated_at) }}
          </p>
          <p v-if="selected.assigned_membership_id">
            Opiekun: {{ leadAssigneeLabel(selected) }}
          </p>
          <p v-if="selected.status !== 'withdrawn' && selected.next_follow_up_at">
            Następny kontakt: {{ formatDateTime(selected.next_follow_up_at) }}
          </p>
          <p v-if="selected.preferred_contact_channel">
            Preferowany kontakt:
            {{ contactChannelLabels[selected.preferred_contact_channel] ?? 'Nieznany kanał' }}
          </p>
          <p v-if="selected.preferred_location_id && can('locations.view')">
            Preferowana lokalizacja:
            {{ locationLabel(selected.preferred_location_id) }}
          </p>
          <a
            v-if="selected.converted_student_id && can('students.view')"
            :href="'/kursanci/' + selected.converted_student_id"
          >
            Otwórz profil kursanta
          </a>
          <a
            v-if="selected.converted_student_id && convertedCategoryCode && can('students.view') && can('courses.create')"
            :href="'/kursanci/' + selected.converted_student_id + '?create_course=1&driving_category_code=' + encodeURIComponent(convertedCategoryCode)"
          >
            Przejdź do formularza kursu
          </a>
          <a
            v-if="selected.converted_student_id && can('training_sessions.create')"
            :href="'/kalendarz?student=' + encodeURIComponent(selected.converted_student_id) + '#driving-schedule-proposals'"
          >
            Zaplanuj jazdy
          </a>
          <button
            v-if="can('sales_leads.edit')"
            type="button"
            class="button ghost"
            :disabled="busy"
            @click="openForm(true)"
          >
            Edytuj dane
          </button>
          <form
            v-if="can('sales_leads.assign')"
            class="sales-fields"
            @submit.prevent="mutate('assign', { assigned_membership_id: assignee })"
          >
            <label>
              Opiekun
              <select
                v-model="assignee"
                required
              >
                <option value="">
                  Wybierz pracownika
                </option>
                <option
                  v-for="member in members"
                  :key="member.id"
                  :value="member.id"
                >
                  {{ member.label }}
                </option>
              </select>
            </label>
            <button
              type="submit"
              class="button ghost"
              :disabled="busy || !assignee"
            >
              Przypisz
            </button>
          </form>
          <form
            v-if="can('sales_leads.transition') && graph[selected.status]?.length"
            class="sales-fields"
            data-testid="lead-status-transition-form"
            @submit.prevent="mutate('transitions', { target_status: target, reason_code: reasons[target] ? reason : null })"
          >
            <label>
              Nowy etap
              <select
                v-model="target"
                required
                @change="reason = ''"
              >
                <option value="">
                  Wybierz etap
                </option>
                <option
                  v-for="code in graph[selected.status]"
                  :key="code"
                  :value="code"
                >
                  {{ labels[code] }}
                </option>
              </select>
            </label>
            <label v-if="reasons[target]">
              Powód
              <select
                v-model="reason"
                required
              >
                <option value="">
                  Wybierz powód
                </option>
                <option
                  v-for="code in reasons[target]"
                  :key="code"
                  :value="code"
                >
                  {{ reasonLabels[code] }}
                </option>
              </select>
            </label>
            <button
              type="submit"
              class="button ghost"
              :disabled="busy || !target || (!!reasons[target] && !reason)"
            >
              Zmień etap
            </button>
          </form>
          <CrmRecordNotesAttachments
            :key="'crm-record-files-' + selected.id"
            entity-type="sales_lead"
            :record-id="selected.id"
          />
          <ContactHistory
            :key="selected.id"
            :lead-id="selected.id"
            :version="selected.version"
            :members="members"
            :organization-timezone="organizationTimezone"
            :busy="busy"
            :withdrawn="selected.status === 'withdrawn'"
            :editable="can('sales_leads.edit')"
            @record="mutate('contacts', $event)"
          />
          <section
            aria-label="Zgody marketingowe"
            class="sales-card"
          >
            <h3>Zgody marketingowe</h3>
            <p>
              Brak zgody oznacza brak zgody. Sam kontakt lub zapytanie o kurs nie stanowi zgody.
              Ten moduł nie wysyła wiadomości.
            </p>
            <p
              v-if="consentError"
              role="alert"
              class="notice error"
            >
              {{ consentError.message }}
            </p>
            <button
              v-if="consentError && consentError.retryable"
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="retryConsentHistory"
            >
              Ponów odczyt zgód
            </button>
            <p v-else-if="consentLoading">
              Ładowanie historii zgód…
            </p>
            <ul v-else>
              <li
                v-for="channel in consentChannels"
                :key="channel"
              >
                {{ contactChannelLabels[channel] }}:
                <strong>{{ consentProjection.current[channel]?.granted ? 'Zgoda udzielona' : 'Brak zgody' }}</strong>
                <span v-if="consentProjection.current[channel]?.wording_version">
                  · wersja {{ consentProjection.current[channel]?.wording_version }}
                </span>
                <button
                  v-if="can('sales_leads.consent.manage') && !consentProjection.current[channel]?.granted"
                  type="button"
                  class="button ghost"
                  :disabled="busy"
                  @click="changeMarketingConsent(channel, true)"
                >
                  Zapisz zgodę
                </button>
                <button
                  v-if="can('sales_leads.consent.manage') && consentProjection.current[channel]?.granted"
                  type="button"
                  class="button ghost"
                  :disabled="busy"
                  @click="changeMarketingConsent(channel, false)"
                >
                  Wycofaj zgodę
                </button>
              </li>
            </ul>
            <div
              v-if="can('sales_leads.consent.manage')"
              class="sales-fields"
            >
              <label>
                Wersja treści zgody
                <input
                  v-model="consentWordingVersion"
                  maxlength="64"
                >
              </label>
              <label>
                Źródło dowodu
                <input
                  v-model="consentSourceCode"
                  maxlength="40"
                >
              </label>
            </div>
            <ol>
              <li
                v-for="event in consentProjection.history"
                :key="event.id"
              >
                {{ contactChannelLabels[event.channel] }} — {{ event.status === 'granted' ? 'udzielona' : 'wycofana' }}
                · {{ event.wording_version }} · {{ event.source }} · {{ formatDateTime(event.recorded_at) }}
              </li>
            </ol>
          </section>
          <section
            v-if="can('sales_leads.privacy.manage')"
            aria-label="Wstrzymanie retencji"
            class="sales-card"
            data-testid="lead-privacy-hold-panel"
          >
            <h3>Wstrzymanie retencji</h3>
            <p>
              Aktywne wstrzymanie blokuje anonimizację tego leada. Powód i historia są dostępne wyłącznie
              dla uprawnionych osób w tej organizacji.
            </p>
            <p
              v-if="privacyHoldLoading"
              role="status"
            >
              Ładowanie wstrzymań…
            </p>
            <p
              v-if="privacyHoldError"
              role="alert"
              class="notice error"
            >
              {{ privacyHoldError }}
            </p>
            <button
              v-if="privacyHoldError"
              type="button"
              class="button ghost"
              :disabled="busy || privacyHoldLoading"
              @click="loadPrivacyHolds(selected.id)"
            >
              Ponów odczyt wstrzymania
            </button>
            <template v-if="privacyHolds.active">
              <p
                role="status"
                data-testid="active-privacy-hold"
              >
                Aktywne: {{ privacyHolds.active.hold_code }} · {{ privacyHolds.active.reason }} ·
                {{ formatDateTime(privacyHolds.active.created_at) }}
              </p>
              <button
                type="button"
                class="button ghost"
                :disabled="busy || privacyHoldLoading"
                @click="releasePrivacyHold(privacyHolds.active.id)"
              >
                Zwolnij wstrzymanie
              </button>
            </template>
            <form
              v-else
              class="sales-fields"
              @submit.prevent="createPrivacyHold"
            >
              <label>
                Rodzaj wstrzymania
                <select
                  v-model="privacyHoldCode"
                  :disabled="busy || privacyHoldLoading"
                >
                  <option value="legal_hold">Wstrzymanie prawne</option>
                  <option value="dispute">Spór</option>
                  <option value="investigation">Postępowanie wyjaśniające</option>
                  <option value="other">Inny powód</option>
                </select>
              </label>
              <label>
                Powód wstrzymania
                <input
                  v-model="privacyHoldReason"
                  maxlength="500"
                  required
                  :disabled="busy || privacyHoldLoading"
                >
              </label>
              <button
                type="submit"
                class="button ghost"
                :disabled="busy || privacyHoldLoading || !privacyHoldReason.trim()"
              >
                Wstrzymaj anonimizację
              </button>
            </form>
            <ol v-if="privacyHolds.history.length">
              <li
                v-for="event in privacyHolds.history"
                :key="event.id"
              >
                {{ event.event_type === 'created' ? 'Utworzono wstrzymanie' : 'Zwolniono wstrzymanie' }}
                · {{ event.hold_code }} · {{ event.reason_code }} · {{ formatDateTime(event.occurred_at) }}
              </li>
            </ol>
          </section>
          <section
            v-if="can('sales_leads.archive')"
            aria-label="Archiwizacja leadu"
            class="sales-card"
          >
            <h3>Archiwizacja</h3>
            <p>
              Archiwizacja nie usuwa rekordu ani historii. Można ją odwrócić z podglądu retencji.
            </p>
            <button
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="archiveSelectedLead"
            >
              Archiwizuj lead
            </button>
          </section>
          <section aria-label="Historia aktywności">
            <h3>
              Historia aktywności
            </h3>
            <ul>
              <li
                v-for="event in selected.activity ?? []"
                :key="event.id"
              >
                {{ formatDateTime(event.occurred_at) }} — {{ activityDescription(event) }}
              </li>
            </ul>
            <button
              v-if="selected.activity_meta && selected.activity_meta.page < selected.activity_meta.last_page"
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="void run(loadOlderActivity)"
            >
              Pokaż starsze zdarzenia ({{ Math.max(0, selected.activity_meta.total - (selected.activity?.length ?? 0)) }})
            </button>
          </section>
          <section
            v-if="can('sales_lead_tasks.view')"
            aria-label="Zadania kontaktowe"
          >
            <h3>
              Zadania kontaktowe
            </h3>
            <p
              v-if="tasksLoading"
              role="status"
            >
              Ładowanie zadań kontaktowych…
            </p>
            <p
              v-if="tasksLoaded"
              data-testid="lead-task-counts"
              aria-live="polite"
            >
              Otwarte: {{ tasksByState.open.length }} · W tym zaległe: {{ tasksByState.overdue.length }}
            </p>
            <label v-if="tasksLoaded && tasks.length">
              Szukaj w zadaniach
              <input
                v-model="taskSearch"
                type="search"
                :disabled="busy"
              >
            </label>
            <p
              v-if="tasksLoaded && tasks.length && taskQuery && !visibleTasks.length"
              role="status"
              style="overflow-wrap: anywhere"
            >
              W tym widoku nie znaleziono zadań dla frazy „{{ taskSearch.trim() }}”.
            </p>
            <button
              v-if="tasksLoaded && tasks.length && taskQuery"
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="taskSearch = ''"
            >
              Wyczyść wyszukiwanie
            </button>
            <label v-if="tasksLoaded && taskEmployees.length">
              Filtruj według pracownika
              <select
                v-model="taskEmployee"
                :disabled="busy"
              >
                <option value="">Wszyscy pracownicy</option>
                <option
                  v-for="member in taskEmployees"
                  :key="member.id"
                  :value="member.id"
                >
                  {{ member.label }} ({{ member.count }})
                </option>
              </select>
            </label>
            <button
              v-if="tasksLoaded && taskEmployee"
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="taskEmployee = ''"
            >
              Wyczyść filtr pracownika
            </button>
            <label v-if="tasksLoaded">
              Stan zadań
              <select
                v-model="taskFilter"
                :disabled="busy"
              >
                <option value="all">Wszystkie ({{ tasksByState.all.length }})</option>
                <option value="open">Otwarte ({{ tasksByState.open.length }})</option>
                <option value="today">Na dziś ({{ datedTasks.today.length }})</option>
                <option value="tomorrow">Na jutro ({{ datedTasks.tomorrow.length }})</option>
                <option value="next7">Najbliższe 7 dni ({{ datedTasks.next7.length }})</option>
                <option value="overdue">Zaległe ({{ tasksByState.overdue.length }})</option>
                <option value="completed">Wykonane ({{ tasksByState.completed.length }})</option>
                <option value="cancelled">Anulowane ({{ tasksByState.cancelled.length }})</option>
              </select>
            </label>
            <button
              v-if="tasksLoaded && taskFilter !== 'all'"
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="taskFilter = 'all'"
            >
              Wyczyść filtr stanu lub terminu
            </button>
            <label v-if="tasksLoaded">
              Kolejność zadań
              <select
                v-model="taskOrder"
                :disabled="busy"
              >
                <option value="urgent">Najpilniejsze najpierw</option>
                <option value="asc">Od najwcześniejszego terminu</option>
                <option value="desc">Od najpóźniejszego terminu</option>
              </select>
            </label>
            <p
              v-if="tasksLoaded && tasks.length"
              data-testid="lead-task-results"
              role="status"
            >
              Wyświetlono {{ visibleTasks.length }} z {{ tasks.length }} {{ tasks.length === 1 ? 'zadania' : 'zadań' }}
            </p>
            <p v-if="tasksLoaded && !visibleTasks.length && (!tasks.length || !taskQuery)">
              {{ !tasks.length ? 'Brak zadań kontaktowych.' : 'Brak zadań w wybranym widoku.' }}
            </p>
            <button
              v-if="tasksLoaded && (taskQuery || taskEmployee || taskFilter !== 'all')"
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="showAllTasks"
            >
              Wyczyść wszystkie filtry zadań
            </button>
            <div v-if="taskError">
              <p role="alert">
                {{ taskError.message }}
              </p>
              <button
                v-if="taskError.retryable"
                type="button"
                class="button ghost"
                :disabled="busy"
                @click="retryTasks"
              >
                Ponów pobieranie zadań
              </button>
            </div>
            <ul>
              <li
                v-for="task in visibleTasks"
                :key="task.id"
              >
                {{ task.title }} — Priorytet: {{ task.priority }} —
                <time :datetime="task.due_at">{{ formatDateTime(task.due_at) }}</time>
                <strong v-if="isOverdueTask(task)">Po terminie</strong>
                — {{ taskStatusLabels[task.status] ?? task.status }} — Opiekun: {{ taskAssigneeLabel(task) }}
                <template v-if="can('sales_lead_tasks.manage') && task.status === 'open'">
                  <button
                    type="button"
                    :disabled="busy"
                    @click="mutate('tasks', { action: 'complete', task_id: task.id, expected_version: task.version })"
                  >
                    Zakończ
                  </button>
                  <button
                    type="button"
                    :disabled="busy"
                    @click="mutate('tasks', { action: 'cancel', task_id: task.id, expected_version: task.version })"
                  >
                    Anuluj zadanie
                  </button>
                </template>
              </li>
            </ul>
          </section>
          <form
            v-if="can('sales_lead_tasks.manage') && eligible"
            class="sales-fields"
            @submit.prevent="addTask"
          >
            <label>
              Zadanie
              <input
                v-model="taskTitle"
                required
                maxlength="160"
              >
            </label>
            <label>
              Termin
              <input
                v-model="taskDue"
                type="datetime-local"
                required
              >
            </label>
            <label>
              Priorytet
              <select v-model.number="taskPriority">
                <option :value="1">Niski</option>
                <option :value="2">Normalny</option>
                <option :value="3">Wysoki</option>
              </select>
            </label>
            <label>
              Wykonawca
              <select
                v-model="taskAssignee"
                required
              >
                <option value="">
                  Wybierz pracownika
                </option>
                <option
                  v-for="member in members"
                  :key="member.id"
                  :value="member.id"
                >
                  {{ member.label }}
                </option>
              </select>
            </label>
            <button
              type="submit"
              class="button ghost"
              :disabled="busy"
            >
              Dodaj zadanie
            </button>
          </form>
          <section
            v-if="canConvert"
            class="sales-card"
          >
            <h3>
              Konwersja na kursanta
            </h3>
            <p>
              Bez automatycznego kursu, licencji i zgód marketingowych.
            </p>
            <div
              v-if="selected.requested_category_id"
              class="sales-fields"
            >
              <p>
                Kategoria zgłoszona: <strong>{{ categoryLabel(selected.requested_category_id) }}</strong>.
                Oryginalna wartość zapytania pozostanie niezmieniona.
              </p>
              <label>
                Potwierdź kategorię przy konwersji
                <select
                  v-model="confirmedCategoryId"
                  required
                >
                  <option value="">Wybierz kategorię</option>
                  <option
                    v-for="category in categories.filter(item => item.active)"
                    :key="category.id"
                    :value="category.id"
                  >
                    {{ category.label }} ({{ category.code }})
                  </option>
                </select>
              </label>
              <p
                v-if="confirmedCategoryId && confirmedCategoryId !== selected.requested_category_id"
                role="status"
              >
                Zmieniasz kategorię względem zapytania. Oryginał zostanie zachowany; wybór będzie zapisany w audycie konwersji.
              </p>
            </div>
            <button
              v-if="can('students.view')"
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="findCandidates"
            >
              Sprawdź duplikaty
            </button>
            <p
              v-if="candidatesLoading"
              role="status"
            >
              Sprawdzanie kandydatów na duplikaty…
            </p>
            <p
              v-if="candidateError"
              role="alert"
            >
              {{ candidateError.message }}
            </p>
            <button
              v-if="candidateError && candidateError.retryable"
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="findCandidates"
            >
              Ponów sprawdzanie duplikatów
            </button>
            <p v-if="candidatesLoaded && !candidates.length">
              Brak pasujących kursantów.
            </p>
            <ul>
              <li
                v-for="candidate in candidates"
                :key="candidate.id"
              >
                {{ candidate.first_name }} {{ candidate.last_name }} {{ candidate.archived ? '(archiwalny)' : '' }}
              </li>
            </ul>
            <template v-if="can('students.view') && can('students.edit') && candidatesLoaded">
              <label>
                Istniejący kursant
                <select v-model="candidateId">
                  <option value="">
                    Wybierz kursanta
                  </option>
                  <option
                    v-for="candidate in candidates.filter(item => !item.archived)"
                    :key="candidate.id"
                    :value="candidate.id"
                  >
                    {{ candidate.first_name }} {{ candidate.last_name }}
                  </option>
                </select>
              </label>
              <button
                type="button"
                class="button ghost"
                :disabled="busy || !candidateId"
                @click="convert('attach_existing_student')"
              >
                Powiąż kursanta
              </button>
            </template>
            <template v-if="can('students.create')">
              <label v-if="candidatesLoaded && candidates.length">
                <input
                  v-model="confirmDuplicate"
                  type="checkbox"
                >
                Potwierdzam, że to inna osoba
              </label>
              <button
                type="button"
                class="button primary"
                :disabled="busy || (candidates.length > 0 && !confirmDuplicate)"
                @click="convert('create_student')"
              >
                Utwórz kursanta
              </button>
            </template>
          </section>
        </section>
      </template>
      <OfficeTasksToday
        v-if="can('sales_lead_tasks.view')"
        :members="members"
        :can-manage="can('sales_lead_tasks.manage')"
        :revision="queueRevision"
      />
    </main>
  </div>
</template>

<style scoped>
.sales-workspace { display: grid; gap: 16px; align-content: start; width: 100%; min-width: 0; }
.sales-workspace > * { max-width: 100%; min-width: 0; }
.sales-card { min-width: 0; border: 1px solid #d5d9de; background: white; padding: 18px; border-radius: 8px; }
.sales-fields { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; margin-block: 12px; min-width: 0; }
.sales-fields > label { flex: 1 1 220px; min-width: 0; max-width: 100%; }
.sales-workspace label { display: flex; flex-direction: column; gap: 5px; min-width: 0; }
.sales-workspace input, .sales-workspace select { box-sizing: border-box; width: 100%; max-width: 100%; min-width: 0; min-height: 36px; padding: 6px; border: 1px solid #b6bec7; border-radius: 4px; }
.sales-workspace input[type=checkbox] { width: auto; min-height: auto; }
.sales-card .button[aria-pressed="true"] { background: #e6f4ee; color: #134c38; box-shadow: inset 0 0 0 2px currentColor; font-weight: 700; opacity: 1; }
.sales-filter-labels { display: flex; flex-wrap: wrap; gap: 8px; margin-block: 12px; }
.sales-filter-labels .button { max-width: 100%; white-space: normal; overflow-wrap: anywhere; border: 1px solid #b6bec7; }
.sales-list { list-style: none; padding: 0; }
.sales-list button[aria-current="true"] { font-weight: 700; text-decoration: underline; text-underline-offset: 3px; }
.sales-list li { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 8px 0; border-bottom: 1px solid #e6e8eb; }
</style>
