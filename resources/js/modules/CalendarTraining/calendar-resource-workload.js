/**
 * Summarize formal driving lessons assigned to one calendar resource in the
 * visible week. This is a workload projection, not an availability decision.
 *
 * @param {Array<{event_type?:string,source_kind?:string,status?:string,starts_at:string,ends_at:string}>} items
 */
export function summarizeResourceWeek(items) {
  const lessons = items.filter((item) =>
    item.event_type === 'driving_lesson'
    && item.source_kind === 'training_session'
    && item.status !== 'cancelled',
  )
  const planned = lessons.filter((item) => ['planned', 'scheduled', 'booked', 'booked_unformalized'].includes(item.status))
  const completed = lessons.filter((item) => item.status === 'completed')
  const minutes = lessons.reduce((total, item) => {
    const duration = (new Date(item.ends_at).getTime() - new Date(item.starts_at).getTime()) / 60_000
    return total + (Number.isFinite(duration) ? Math.max(0, duration) : 0)
  }, 0)

  return { total: lessons.length, planned: planned.length, completed: completed.length, minutes }
}

/** @param {number} minutes */
export function formatResourceWorkloadMinutes(minutes) {
  const safeMinutes = Math.max(0, Math.floor(Number.isFinite(minutes) ? minutes : 0))
  const hours = Math.floor(safeMinutes / 60)
  const remainder = safeMinutes % 60
  if (hours === 0) return `${remainder} min`
  if (remainder === 0) return `${hours} h`
  return `${hours} h ${remainder} min`
}
