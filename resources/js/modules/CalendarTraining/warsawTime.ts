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
  const candidates = [60, 120].map(offset => new Date(civil - offset * 60_000).toISOString())
    .filter(candidate => localMinute(candidate) === value)
  return candidates.length === 1 ? candidates[0] : null
}
