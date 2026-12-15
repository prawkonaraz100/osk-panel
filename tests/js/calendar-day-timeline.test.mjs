import assert from 'node:assert/strict'
import test from 'node:test'
import { buildCalendarDayTimeline } from '../../resources/js/modules/CalendarTraining/calendar-day-timeline.js'

test('day timeline uses 23 elapsed hours and skips nonexistent spring DST clock times', () => {
  const day = buildCalendarDayTimeline(
    [],
    '2026-03-08T05:00:00.000Z',
    '2026-03-09T04:00:00.000Z',
    'America/New_York',
  )

  assert.equal(day.durationMinutes, 23 * 60)
  assert.equal(day.ticks.length, 46)
  assert.equal(day.ticks.some((tick) => tick.time === '02:00'), false)
  assert.equal(day.ticks.some((tick) => tick.time === '03:00'), true)
})

test('day timeline disambiguates both occurrences of a repeated autumn DST hour', () => {
  const day = buildCalendarDayTimeline(
    [],
    '2026-11-01T04:00:00.000Z',
    '2026-11-02T05:00:00.000Z',
    'America/New_York',
  )
  const repeated = day.ticks.filter((tick) => tick.time === '01:00')

  assert.equal(day.durationMinutes, 25 * 60)
  assert.equal(day.ticks.length, 50)
  assert.equal(repeated.length, 2)
  assert.equal(repeated.every((tick) => tick.ambiguous), true)
  assert.notEqual(repeated[0].label, repeated[1].label)
})

test('day timeline places overlaps in deterministic parallel lanes and separates all-day entries', () => {
  const events = [
    { id: 'a', starts_at: '2026-12-15T09:00:00Z', ends_at: '2026-12-15T10:00:00Z' },
    { id: 'b', starts_at: '2026-12-15T09:30:00Z', ends_at: '2026-12-15T10:30:00Z' },
    { id: 'c', starts_at: '2026-12-15T10:30:00Z', ends_at: '2026-12-15T11:00:00Z' },
    { id: 'd', all_day: true, source_date: '2026-12-15', name: 'Ważna data' },
  ]
  const day = buildCalendarDayTimeline(events, '2026-12-15T00:00:00Z', '2026-12-16T00:00:00Z', 'UTC')
  const positions = Object.fromEntries(day.timed.map((item) => [item.event.id, item]))

  assert.equal(day.allDay.length, 1)
  assert.equal(day.allDay[0].id, 'd')
  assert.equal(positions.a.laneCount, 2)
  assert.equal(positions.b.laneCount, 2)
  assert.equal(positions.a.left, 0)
  assert.equal(positions.b.left, 50)
  assert.equal(positions.c.laneCount, 1)
  assert.equal(positions.c.left, 0)
})
