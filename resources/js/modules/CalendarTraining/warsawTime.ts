const formatter = new Intl.DateTimeFormat('sv-SE', {
  timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
})

export function localMinute(value: string): string {
  return formatter.format(new Date(value)).replace(' ', 'T')
}
// A Warsaw civil minute may occur zero times (spring) or twice (autumn).
// Reject either case instead of silently shifting the user's chosen time.
export function warsawInstant(value: string): string | null {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(value)) return null
  const civil = new Date(value + ':00Z').getTime()
  if (!Number.isFinite(civil)) return null
  const candidates = [60, 120].map(offset => new Date(civil - offset * 60_000))
    .filter(candidate => localMinute(candidate.toISOString()) === value)
  if (candidates.length !== 1) return null

  const instant = candidates[0]
  const offsetMinutes = Math.round((civil - instant.getTime()) / 60_000)
  const sign = offsetMinutes >= 0 ? '+' : '-'
  const absoluteOffset = Math.abs(offsetMinutes)
  const offsetHours = String(Math.floor(absoluteOffset / 60)).padStart(2, '0')
  const offsetRemainder = String(absoluteOffset % 60).padStart(2, '0')

  return value + ':00' + sign + offsetHours + ':' + offsetRemainder
}
