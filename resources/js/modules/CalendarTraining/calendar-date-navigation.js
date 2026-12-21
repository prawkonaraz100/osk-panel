/**
 * Parse an HTML date-input value as a calendar day without local-time or DST drift.
 * Invalid and impossible dates are rejected instead of being normalized by Date.
 * @param {string} value
 * @returns {Date|null}
 */
export function parseCalendarDateKey(value) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return null
  const [year, month, day] = value.split('-').map(Number)
  const parsed = new Date(Date.UTC(year, month - 1, day, 12))
  if (parsed.getUTCFullYear() !== year || parsed.getUTCMonth() !== month - 1 || parsed.getUTCDate() !== day) return null
  return parsed
}
