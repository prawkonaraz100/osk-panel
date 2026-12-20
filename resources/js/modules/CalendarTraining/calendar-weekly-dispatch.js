/**
 * Build the seven OSK-local calendar days for a Monday-based dispatch week.
 * Event instants are converted with the organization's IANA timezone, so the
 * spring/autumn DST transition never shifts a lesson into the wrong day.
 */
export function buildWeeklyDispatchDays(events, mondayKey, timezone) {
  const formatter = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
  })
  const dayKeys = Array.from({ length: 7 }, (_, index) => {
    const date = new Date(mondayKey + 'T12:00:00Z')
    date.setUTCDate(date.getUTCDate() + index)
    return date.toISOString().slice(0, 10)
  })
  const groups = new Map(dayKeys.map(key => [key, []]))
  const seenProjectionRows = new Set()
  for (const event of events) {
    if (event.event_type !== 'driving_lesson' || event.source_kind !== 'training_session' || event.status === 'cancelled') continue
    const sourceKey = `${event.source_kind}:${event.source_id ?? event.id}`
    if (seenProjectionRows.has(sourceKey)) continue
    seenProjectionRows.add(sourceKey)
    const instant = new Date(event.starts_at)
    if (!Number.isFinite(instant.getTime())) continue
    const parts = formatter.formatToParts(instant)
    const value = type => parts.find(part => part.type === type)?.value ?? ''
    const key = value('year') + '-' + value('month') + '-' + value('day')
    if (groups.has(key)) groups.get(key).push(event)
  }
  const labelFormatter = new Intl.DateTimeFormat('pl-PL', {
    timeZone: 'UTC', weekday: 'short', day: 'numeric', month: 'short',
  })
  return dayKeys.map(key => {
    const items = groups.get(key).sort((a, b) =>
      a.starts_at.localeCompare(b.starts_at) || String(a.id).localeCompare(String(b.id)))
    const planned = items.filter(item => item.status === 'planned')
    return {
      key,
      label: labelFormatter.format(new Date(key + 'T12:00:00Z')),
      items,
      total: items.length,
      assigned: planned.filter(item => item.instructor_id && item.vehicle_id).length,
      missingInstructor: planned.filter(item => !item.instructor_id).length,
      missingVehicle: planned.filter(item => !item.vehicle_id).length,
    }
  })
}
