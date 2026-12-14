import assert from 'node:assert/strict'
import { performance } from 'node:perf_hooks'
import test from 'node:test'
import { buildCalendarIndexes, calendarInstructorDateKey } from '../../resources/js/modules/CalendarTraining/calendar-index.js'

test('calendar indexes group by date and instructor and retain deterministic ordering', () => {
  const events = [
    { id: 'b', starts_at: '2026-12-14T10:00:00Z', instructor_id: 'i1' },
    { id: 'a', starts_at: '2026-12-14T09:00:00Z', instructor_id: 'i1' },
    { id: 'c', starts_at: '2026-12-15T09:00:00Z', instructor_id: null },
  ]
  const indexes = buildCalendarIndexes(events, (event) => event.starts_at.slice(0, 10))

  assert.deepEqual(indexes.byDate.get('2026-12-14').map((event) => event.id), ['a', 'b'])
  assert.deepEqual(indexes.byInstructorDate.get(calendarInstructorDateKey('i1', '2026-12-14')).map((event) => event.id), ['a', 'b'])
  assert.equal(indexes.byInstructorDate.has(calendarInstructorDateKey('i1', '2026-12-15')), false)
  assert.deepEqual(indexes.byDate.get('2026-12-15').map((event) => event.id), ['c'])
  assert.deepEqual(indexes.byInstructorDate.get(calendarInstructorDateKey('', '2026-12-15')).map((event) => event.id), ['c'])
})

test('calendar index benchmark groups a large lesson set in a single pass', () => {
  const events = Array.from({ length: 10000 }, (_, index) => {
    const day = String(1 + (index % 28)).padStart(2, '0')
    const instructor = `instructor-${index % 80}`
    return {
      id: `event-${String(index).padStart(5, '0')}`,
      starts_at: `2026-12-${day}T${String(index % 24).padStart(2, '0')}:00:00Z`,
      instructor_id: instructor,
    }
  })
  const started = performance.now()
  const indexes = buildCalendarIndexes(events, (event) => event.starts_at.slice(0, 10))
  const elapsedMs = performance.now() - started

  assert.equal([...indexes.byDate.values()].reduce((total, items) => total + items.length, 0), events.length)
  assert.equal([...indexes.byInstructorDate.values()].reduce((total, items) => total + items.length, 0), events.length)
  console.log(`calendar-index benchmark: ${events.length} events, ${indexes.byDate.size} days, ${indexes.byInstructorDate.size} instructor-days, ${elapsedMs.toFixed(2)} ms`)
})
