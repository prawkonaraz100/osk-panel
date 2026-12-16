const DOCUMENTS = [
  { field: 'next_inspection_at', label: 'Badanie techniczne' },
  { field: 'oc_valid_until', label: 'OC' },
  { field: 'ac_valid_until', label: 'AC' },
]

function dayNumber(value) {
  if (typeof value !== 'string' || !/^\\d{4}-\\d{2}-\\d{2}$/.test(value)) return null
  const date = new Date(value + 'T00:00:00Z')
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value
    ? Math.floor(date.getTime() / 86400000)
    : null
}

/**
 * Report only source-backed vehicle document expiry dates. This is a warning
 * projection, never a scheduling eligibility or hard-block decision.
 *
 * @param {{next_inspection_at?:string|null,oc_valid_until?:string|null,ac_valid_until?:string|null}} vehicle
 * @param {string} organizationLocalDate YYYY-MM-DD in the active OSK timezone
 */
export function summarizeVehicleDocumentReadiness(vehicle, organizationLocalDate) {
  const today = dayNumber(organizationLocalDate)
  if (today === null) return []

  return DOCUMENTS.flatMap(({ field, label }) => {
    const value = vehicle[field]
    if (value === null || value === undefined || value === '') return []
    const expiry = dayNumber(value)
    if (expiry === null) return [{ field, label, date: String(value), status: 'unknown', daysRemaining: null }]
    const daysRemaining = expiry - today
    if (daysRemaining < 0) return [{ field, label, date: value, status: 'expired', daysRemaining }]
    if (daysRemaining <= 30) return [{ field, label, date: value, status: 'expiring', daysRemaining }]
    return []
  })
}

export function formatVehicleDocumentWarning(warning) {
  if (warning.status === 'expired') return warning.label + ': wygasło ' + warning.date
  if (warning.status === 'unknown') return warning.label + ': nieprawidłowa data (' + warning.date + ')'
  if (warning.daysRemaining === 0) return warning.label + ': wygasa dziś'
  return warning.label + ': wygasa za ' + warning.daysRemaining + ' dni (' + warning.date + ')'
}
