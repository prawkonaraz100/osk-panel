function localParts(value: Date, timezone: string): Record<string, string> {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).formatToParts(value)
  return Object.fromEntries(parts.map(part => [part.type, part.value]))
}

export function localMinute(value: string, timezone = 'Europe/Warsaw'): string {
  const parts = localParts(new Date(value), timezone)
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`
}

// Resolve a civil minute only when it maps to exactly one instant in the
// selected IANA timezone. This rejects spring gaps and autumn folds.
export function warsawInstant(value: string, timezone = 'Europe/Warsaw'): string | null {
  if (!/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}$/.test(value)) return null
  const civil = Date.parse(value + ':00Z')
  if (!Number.isFinite(civil)) return null
  const offsets = new Set<number>()
  for (let hours = -36; hours <= 36; hours += 3) {
    const instant = new Date(civil + hours * 3_600_000)
    const parts = localParts(instant, timezone)
    const represented = Date.UTC(Number(parts.year), Number(parts.month) - 1, Number(parts.day), Number(parts.hour), Number(parts.minute))
    offsets.add(Math.round((represented - instant.getTime()) / 60_000))
  }
  const candidates = [...offsets].map(offset => ({ instant: new Date(civil - offset * 60_000), offset }))
    .filter(candidate => localMinute(candidate.instant.toISOString(), timezone) === value)
  if (candidates.length !== 1) return null
  const { offset } = candidates[0]
  const sign = offset >= 0 ? '+' : '-'
  const absolute = Math.abs(offset)
  return value + ':00' + sign + String(Math.floor(absolute / 60)).padStart(2, '0') + ':' + String(absolute % 60).padStart(2, '0')
}
