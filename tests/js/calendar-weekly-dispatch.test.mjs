import assert from 'node:assert/strict'
import test from 'node:test'
import { buildWeeklyDispatchDays } from '../../resources/js/modules/CalendarTraining/calendar-weekly-dispatch.js'

const lesson = (id, starts_at, instructor_id = 'i1', vehicle_id = 'v1', status = 'planned') => ({
  id, source_id: id, event_type: 'driving_lesson', source_kind: 'training_session',
  starts_at, ends_at: new Date(Date.parse(starts_at) + 60 * 60_000).toISOString(),
  instructor_id, vehicle_id, status,
})

test('weekly dispatch returns seven Monday-to-Sunday OSK days and stable summaries', () => {
  const days = buildWeeklyDispatchDays([
    lesson('b', '2026-12-14T09:00:00+01:00'),
    lesson('a', '2026-12-14T08:00:00+01:00', null, 'v1'),
    lesson('c', '2026-12-20T10:00:00+01:00', 'i1', null),
    lesson('cancelled', '2026-12-15T10:00:00+01:00', 'i1', 'v1', 'cancelled'),
    { ...lesson('other', '2026-12-16T10:00:00+01:00'), event_type: 'general_event' },
  ], '2026-12-14', 'Europe/Warsaw')

  assert.equal(days.length, 7)
  assert.deepEqual(days.map(day => day.key), [
    '2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17',
    '2026-12-18', '2026-12-19', '2026-12-20',
  ])
  assert.deepEqual(days[0].items.map(item => item.id), ['a', 'b'])
  assert.deepEqual(
    [days[0].total, days[0].assigned, days[0].missingInstructor, days[0].missingVehicle],
    [2, 1, 1, 0],
  )
  assert.deepEqual(
    [days[6].total, days[6].assigned, days[6].missingInstructor, days[6].missingVehicle],
    [1, 0, 0, 1],
  )
})

test('weekly dispatch assigns instants to the correct OSK day across both DST changes', () => {
  const spring = buildWeeklyDispatchDays([
    lesson('before', '2026-03-29T00:30:00Z'),
    lesson('after', '2026-03-29T01:30:00Z'),
  ], '2026-03-23', 'Europe/Warsaw')
  assert.deepEqual(spring[6].items.map(item => item.id), ['before', 'after'])

  const autumn = buildWeeklyDispatchDays([
    lesson('first-0230', '2026-10-25T00:30:00Z'),
    lesson('second-0230', '2026-10-25T01:30:00Z'),
  ], '2026-10-19', 'Europe/Warsaw')
  assert.deepEqual(autumn[6].items.map(item => item.id), ['first-0230', 'second-0230'])
})

test('weekly dispatch excludes events outside the week and avoids duplicate projection rows', () => {
  const days = buildWeeklyDispatchDays([
    lesson('previous', '2026-12-13T22:30:00Z'),
    lesson('inside', '2026-12-14T08:00:00Z'),
    { ...lesson('inside-projection-copy', '2026-12-14T08:00:00Z'), source_id: 'inside' },
    lesson('next', '2026-12-21T00:30:00Z'),
  ], '2026-12-14', 'Europe/Warsaw')
  assert.equal(days.reduce((count, day) => count + day.items.length, 0), 1)
  assert.equal(days[0].items[0].id, 'inside')
})
