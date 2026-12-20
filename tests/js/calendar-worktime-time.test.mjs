import assert from 'node:assert/strict'
import test from 'node:test'
import { addCalendarDays, groupEntriesByLocalDate, localMinute, mondayOfWeek, organizationLocalDate, zonedInstant } from '../../resources/js/modules/CalendarTraining/calendar-worktime-time.js'

test('worktime instants display as OSK civil time regardless of browser timezone', () => {
  const instant = '2026-12-19T08:00:00.000Z'
  assert.equal(localMinute(instant, 'Europe/Warsaw'), '2026-12-19T09:00')
  assert.equal(localMinute(instant, 'America/Los_Angeles'), '2026-12-19T00:00')
})

test('worktime form converts OSK-local wall time to the correct UTC instant', () => {
  assert.equal(zonedInstant('2026-12-19T09:00', 'Europe/Warsaw'), '2026-12-19T08:00:00.000Z')
  assert.equal(zonedInstant('2026-07-19T09:00', 'Europe/Warsaw'), '2026-07-19T07:00:00.000Z')
})

test('worktime form rejects nonexistent and repeated local times at DST boundaries', () => {
  assert.equal(zonedInstant('2026-03-29T02:30', 'Europe/Warsaw'), null)
  assert.equal(zonedInstant('2026-10-25T02:30', 'Europe/Warsaw'), null)
})

test('worktime conversion fails closed for invalid zones and malformed local values', () => {
  assert.equal(zonedInstant('2026-12-19T09:00', 'Not/A_Timezone'), null)
  assert.equal(zonedInstant('2026-02-30T09:00', 'Europe/Warsaw'), null)
  assert.equal(zonedInstant('not-a-date', 'Europe/Warsaw'), null)
})

test('worktime week navigation uses OSK civil dates and DST-safe calendar arithmetic', () => {
  assert.equal(organizationLocalDate('2026-12-20T23:30:00.000Z', 'Europe/Warsaw'), '2026-12-21')
  assert.equal(mondayOfWeek('2026-12-20'), '2026-12-14')
  assert.equal(addCalendarDays('2026-03-29', 1), '2026-03-30')
  assert.equal(addCalendarDays('2026-10-25', 7), '2026-11-01')
})

test('worktime entries group by OSK-local start date and exclude voided rows from daily totals', () => {
  const groups = groupEntriesByLocalDate([
    { starts_at: '2026-12-18T23:30:00.000Z', status: 'recorded', elapsed_minutes: 60, break_minutes: 10, net_minutes: 50 },
    { starts_at: '2026-12-19T08:00:00.000Z', status: 'recorded', elapsed_minutes: 120, break_minutes: 20, net_minutes: 100 },
    { starts_at: '2026-12-19T10:00:00.000Z', status: 'voided', elapsed_minutes: 30, break_minutes: 0, net_minutes: 30 },
  ], 'Europe/Warsaw')
  assert.deepEqual(groups.map(group => group.date), ['2026-12-19'])
  assert.equal(groups[0].elapsed_minutes, 180)
  assert.equal(groups[0].break_minutes, 30)
  assert.equal(groups[0].net_minutes, 150)
  assert.equal(groups[0].recorded_count, 2)
  assert.equal(groups[0].voided_count, 1)
})
