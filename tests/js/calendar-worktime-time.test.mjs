import assert from 'node:assert/strict'
import test from 'node:test'
import { localMinute, zonedInstant } from '../../resources/js/modules/CalendarTraining/calendar-worktime-time.js'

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
