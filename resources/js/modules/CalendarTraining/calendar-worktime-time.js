/**
 * Format an instant as an organization-local civil minute.
 * @param {string} value
 * @param {string} timezone
 * @returns {string}
 */
export function localMinute(value, timezone) {
  return new Intl.DateTimeFormat('sv-SE', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).format(new Date(value)).replace(' ', 'T')
}

/**
 * Convert an organization-local civil minute to one UTC instant.
 * Nonexistent spring-forward minutes and repeated fall-back minutes fail closed.
 * @param {string} value
 * @param {string} timezone
 * @returns {string | null}
 */
export function zonedInstant(value, timezone) {
  try {
    const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(value)
    if (!match) return null
    const [year, month, day, hour, minute] = match.slice(1).map(Number)
    if (month < 1 || month > 12 || day < 1 || day > 31 || hour > 23 || minute > 59) return null
    const target = Date.UTC(year, month - 1, day, hour, minute)
    const formatter = new Intl.DateTimeFormat('en-CA', {
      timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    })
    const offsets = new Set()
    for (const delta of [-36, -12, 0, 12, 36]) {
      const sample = target + delta * 60 * 60_000
      const values = formatter.formatToParts(new Date(sample))
      const part = (type) => Number(values.find(item => item.type === type)?.value ?? NaN)
      offsets.add(Date.UTC(part('year'), part('month') - 1, part('day'), part('hour'), part('minute')) - sample)
    }
    const candidates = [...offsets].map(offset => target - offset)
      .filter((candidate, index, all) => all.indexOf(candidate) === index)
      .filter(candidate => {
        const values = formatter.formatToParts(new Date(candidate))
        const part = (type) => values.find(item => item.type === type)?.value ?? ''
        return part('year') === match[1] && part('month') === match[2] && part('day') === match[3]
          && part('hour') === match[4] && part('minute') === match[5]
      })
    return candidates.length === 1 ? new Date(candidates[0]).toISOString() : null
  } catch {
    return null
  }
}

/** Return an instant's civil date in the organization's IANA timezone. */
export function organizationLocalDate(value, timezone) {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date(value))
  const part = (type) => parts.find(item => item.type === type)?.value ?? ''
  return part('year') + '-' + part('month') + '-' + part('day')
}

/** Return Monday for an ISO civil date without browser-timezone arithmetic. */
export function mondayOfWeek(date) {
  const value = new Date(date + 'T12:00:00Z')
  value.setUTCDate(value.getUTCDate() - ((value.getUTCDay() + 6) % 7))
  return value.toISOString().slice(0, 10)
}

/** Add civil calendar days without elapsed-hour/DST arithmetic. */
export function addCalendarDays(date, days) {
  const value = new Date(date + 'T12:00:00Z')
  value.setUTCDate(value.getUTCDate() + days)
  return value.toISOString().slice(0, 10)
}

/**
 * Group entries by OSK-local start date. Intervals crossing midnight remain whole
 * and attributed to their start date; no artificial break allocation is made.
 */
export function groupEntriesByLocalDate(entries, timezone) {
  const groups = new Map()
  for (const entry of entries) {
    const date = organizationLocalDate(entry.starts_at, timezone)
    if (!groups.has(date)) groups.set(date, { date, entries: [], elapsed_minutes: 0, break_minutes: 0, net_minutes: 0, recorded_count: 0, voided_count: 0 })
    const group = groups.get(date)
    group.entries.push(entry)
    if (entry.status === 'recorded') {
      group.elapsed_minutes += entry.elapsed_minutes
      group.break_minutes += entry.break_minutes
      group.net_minutes += entry.net_minutes
      group.recorded_count += 1
    } else if (entry.status === 'voided') {
      group.voided_count += 1
    }
  }
  return [...groups.values()].sort((left, right) => left.date.localeCompare(right.date))
}
