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
