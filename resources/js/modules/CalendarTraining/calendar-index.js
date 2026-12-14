/**
 * Build stable calendar indexes in one pass so calendar views do not repeatedly
 * scan and sort the complete event collection for each instructor and date.
 *
 * @typedef {{id:string, starts_at:string, instructor_id:string|null}} IndexedCalendarEvent
 * @param {IndexedCalendarEvent[]} events
 * @param {(event: IndexedCalendarEvent) => string} getDateKey
 */
export function buildCalendarIndexes(events, getDateKey) {
  /** @type {Map<string, IndexedCalendarEvent[]>} */
  const byDate = new Map()
  /** @type {Map<string, IndexedCalendarEvent[]>} */
  const byInstructorDate = new Map()

  for (const event of events) {
    const date = getDateKey(event)
    const dayItems = byDate.get(date) ?? []
    dayItems.push(event)
    byDate.set(date, dayItems)

    if (event.instructor_id !== null) {
      const key = calendarInstructorDateKey(event.instructor_id, date)
      const instructorItems = byInstructorDate.get(key) ?? []
      instructorItems.push(event)
      byInstructorDate.set(key, instructorItems)
    }
  }

  const sortByStartAndId = (left, right) =>
    left.starts_at.localeCompare(right.starts_at) || left.id.localeCompare(right.id)

  for (const items of byDate.values()) items.sort(sortByStartAndId)
  for (const items of byInstructorDate.values()) items.sort(sortByStartAndId)

  return { byDate, byInstructorDate }
}

/** @param {string} instructorId @param {string} date */
export function calendarInstructorDateKey(instructorId, date) {
  return `${instructorId}:${date}`
}
