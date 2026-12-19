export function organizationLocalDateTimeValue(value, timeZone) {
  if (!value || !timeZone) return ''
  const date = new Date(value)
  if (!Number.isFinite(date.getTime())) return ''
  try {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-CA', {
      timeZone,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hourCycle: 'h23',
    }).formatToParts(date).filter(part => part.type !== 'literal').map(part => [part.type, part.value]))
    if (!parts.year || !parts.month || !parts.day || !parts.hour || !parts.minute || !parts.second) return ''
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}${parts.second === '00' ? '' : `:${parts.second}`}`
  } catch {
    return ''
  }
}

export function organizationLocalDateTimeToInstant(value, timeZone) {
  if (!value || !timeZone) return null
  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(value)
  if (!match) return null
  const [year, month, day, hour, minute, second = '00'] = match.slice(1)
  const [y, m, d, h, min, sec] = [year, month, day, hour, minute, second].map(Number)
  if (m < 1 || m > 12 || d < 1 || d > 31 || h > 23 || min > 59 || sec > 59) return null
  const target = Date.UTC(y, m - 1, d, h, min, sec)
  const check = new Date(target)
  if (check.getUTCFullYear() !== y || check.getUTCMonth() !== m - 1 || check.getUTCDate() !== d
    || check.getUTCHours() !== h || check.getUTCMinutes() !== min || check.getUTCSeconds() !== sec) return null

  try {
    const formatter = new Intl.DateTimeFormat('en-CA', {
      timeZone,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hourCycle: 'h23',
    })
    const offsets = new Set()
    for (const delta of [-36, -12, 0, 12, 36]) {
      const sample = target + delta * 60 * 60_000
      const parts = formatter.formatToParts(new Date(sample))
      const part = type => Number(parts.find(item => item.type === type)?.value ?? NaN)
      offsets.add(Date.UTC(part('year'), part('month') - 1, part('day'), part('hour'), part('minute'), part('second')) - sample)
    }
    const candidates = [...offsets]
      .map(offset => target - offset)
      .filter((candidate, index, all) => all.indexOf(candidate) === index)
      .filter(candidate => {
        const parts = formatter.formatToParts(new Date(candidate))
        const part = type => parts.find(item => item.type === type)?.value ?? ''
        return part('year') === year && part('month') === month && part('day') === day
          && part('hour') === hour && part('minute') === minute && part('second') === second
      })
    return candidates.length === 1 ? new Date(candidates[0]).toISOString() : null
  } catch {
    return null
  }
}

export function formatOrganizationDateTime(value, timeZone) {
  const date = new Date(value)
  if (!Number.isFinite(date.getTime()) || !timeZone) return value
  try {
    return new Intl.DateTimeFormat('pl-PL', {
      year: 'numeric',
      month: 'short',
      day: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      timeZoneName: 'shortOffset',
      hourCycle: 'h23',
      timeZone,
    }).format(date)
  } catch {
    return value
  }
}
