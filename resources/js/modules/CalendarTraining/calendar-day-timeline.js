/**
 * Build a DST-safe day timeline from organization-local day boundaries.
 * Geometry is based on elapsed instants, never on browser-local Date fields.
 */
export function buildCalendarDayTimeline(events, dayStart, dayEnd, timezone) {
  const start = new Date(dayStart).getTime()
  const end = new Date(dayEnd).getTime()
  const duration = end - start
  if (!Number.isFinite(start) || !Number.isFinite(end) || duration <= 0) {
    return { durationMinutes: 0, ticks: [], allDay: [], timed: [] }
  }

  const clockFormatter = new Intl.DateTimeFormat('en-GB', {
    timeZone: timezone,
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  })
  const offsetFormatter = new Intl.DateTimeFormat('en', {
    timeZone: timezone,
    timeZoneName: 'shortOffset',
  })
  const partsValue = (parts, type) => parts.find((part) => part.type === type)?.value ?? ''

  const rawTicks = []
  for (let instant = start; instant < end; instant += 30 * 60_000) {
    const date = new Date(instant)
    const clockParts = clockFormatter.formatToParts(date)
    const time = partsValue(clockParts, 'hour') + ':' + partsValue(clockParts, 'minute')
    const offset = partsValue(offsetFormatter.formatToParts(date), 'timeZoneName')
    rawTicks.push({
      key: String(instant),
      instant: date.toISOString(),
      elapsedMinutes: (instant - start) / 60_000,
      time,
      offset,
    })
  }
  const clockCounts = new Map()
  for (const tick of rawTicks) clockCounts.set(tick.time, (clockCounts.get(tick.time) ?? 0) + 1)
  const ticks = rawTicks.map((tick) => ({
    ...tick,
    ambiguous: clockCounts.get(tick.time) > 1,
    label: clockCounts.get(tick.time) > 1 ? tick.time + ' ' + tick.offset : tick.time,
  }))

  const allDay = []
  const timedEvents = []
  for (const event of events) {
    if (event.all_day || event.source_date) {
      allDay.push(event)
      continue
    }
    const eventStart = Date.parse(event.starts_at)
    const eventEnd = Date.parse(event.ends_at)
    if (!Number.isFinite(eventStart) || !Number.isFinite(eventEnd) || eventEnd <= start || eventStart >= end || eventEnd <= eventStart) continue
    timedEvents.push({
      event,
      start: Math.max(start, eventStart),
      end: Math.min(end, eventEnd),
    })
  }

  timedEvents.sort((left, right) =>
    left.start - right.start || left.end - right.end || String(left.event.id).localeCompare(String(right.event.id)),
  )

  const clusters = []
  let cluster = null
  for (const item of timedEvents) {
    if (!cluster || item.start >= cluster.end) {
      cluster = { end: item.end, items: [] }
      clusters.push(cluster)
    } else {
      cluster.end = Math.max(cluster.end, item.end)
    }
    cluster.items.push(item)
  }

  const timed = []
  for (const group of clusters) {
    const laneEnds = []
    const positioned = group.items.map((item) => {
      let lane = laneEnds.findIndex((laneEnd) => laneEnd <= item.start)
      if (lane === -1) lane = laneEnds.length
      laneEnds[lane] = item.end
      return { ...item, lane }
    })
    const laneCount = Math.max(1, laneEnds.length)
    for (const item of positioned) {
      timed.push({
        event: item.event,
        top: ((item.start - start) / duration) * 100,
        height: ((item.end - item.start) / duration) * 100,
        left: (item.lane / laneCount) * 100,
        width: 100 / laneCount,
        startLabel: clockFormatter.format(new Date(item.start)),
        endLabel: clockFormatter.format(new Date(item.end)),
        lane: item.lane,
        laneCount,
      })
    }
  }

  allDay.sort((left, right) =>
    String(left.name ?? '').localeCompare(String(right.name ?? ''), 'pl-PL') || String(left.id).localeCompare(String(right.id)),
  )
  return { durationMinutes: duration / 60_000, ticks, allDay, timed }
}
