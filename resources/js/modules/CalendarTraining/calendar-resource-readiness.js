const VEHICLE_DOCUMENTS = [
  { field: 'next_inspection_at', label: 'Badanie techniczne' },
  { field: 'oc_valid_until', label: 'OC' },
  { field: 'ac_valid_until', label: 'AC' },
]
const STAFF_DOCUMENTS = [
  { field: 'card_valid_until', label: 'Uprawnienia instruktora' },
  { field: 'medical_exam_valid_until', label: 'Badania lekarskie' },
  { field: 'psychological_exam_valid_until', label: 'Badania psychologiczne' },
]

function dayNumber(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return null
  const date = new Date(value + 'T00:00:00Z')
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value
    ? Math.floor(date.getTime() / 86400000)
    : null
}

/**
 * Project source-backed document expiry dates as informational warnings.
 * All comparisons use civil dates in the active OSK timezone; this projection
 * never grants or denies scheduling eligibility.
 *
 * @param {Record<string, string|null|undefined>} resource
 * @param {Array<{field:string,label:string}>} documents
 * @param {string} organizationLocalDate YYYY-MM-DD in the active OSK timezone
 */
function summarizeDocumentReadiness(resource, documents, organizationLocalDate) {
  const today = dayNumber(organizationLocalDate)
  if (today === null) return []

  return documents.flatMap(({ field, label }) => {
    const value = resource[field]
    if (value === null || value === undefined || value === '') return []
    const expiry = dayNumber(value)
    if (expiry === null) return [{ field, label, date: String(value), status: 'unknown', daysRemaining: null }]
    const daysRemaining = expiry - today
    if (daysRemaining < 0) return [{ field, label, date: value, status: 'expired', daysRemaining }]
    if (daysRemaining <= 30) return [{ field, label, date: value, status: 'expiring', daysRemaining }]
    return []
  })
}

/** @param {Record<string, string|null|undefined>} vehicle @param {string} organizationLocalDate */
export function summarizeVehicleDocumentReadiness(vehicle, organizationLocalDate) {
  return summarizeDocumentReadiness(vehicle, VEHICLE_DOCUMENTS, organizationLocalDate)
}

/** @param {Record<string, string|null|undefined>} staff @param {string} organizationLocalDate */
export function summarizeStaffDocumentReadiness(staff, organizationLocalDate) {
  return summarizeDocumentReadiness(staff, STAFF_DOCUMENTS, organizationLocalDate)
}

/** @param {{label:string,date:string,status:string,daysRemaining:number|null}} warning */
export function formatResourceDocumentWarning(warning) {
  if (warning.status === 'expired') return warning.label + ': wygasło ' + warning.date
  if (warning.status === 'unknown') return warning.label + ': nieprawidłowa data (' + warning.date + ')'
  if (warning.daysRemaining === 0) return warning.label + ': wygasa dziś'
  return warning.label + ': wygasa za ' + warning.daysRemaining + ' dni (' + warning.date + ')'
}

export function formatVehicleDocumentWarning(warning) {
  return formatResourceDocumentWarning(warning)
}

export function formatStaffDocumentWarning(warning) {
  return formatResourceDocumentWarning(warning)
}
