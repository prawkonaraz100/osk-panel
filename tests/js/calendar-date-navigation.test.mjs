import assert from 'node:assert/strict'
import test from 'node:test'
import { parseCalendarDateKey } from '../../resources/js/modules/CalendarTraining/calendar-date-navigation.js'

test('calendar date navigation parses real calendar days at UTC noon', () => {
  const date = parseCalendarDateKey('2027-03-28')
  assert.ok(date instanceof Date)
  assert.equal(date.toISOString(), '2027-03-28T12:00:00.000Z')
})

test('calendar date navigation rejects malformed and impossible dates', () => {
  for (const value of ['', '2027-3-08', '2027-02-29', '2027-13-01', 'not-a-date']) {
    assert.equal(parseCalendarDateKey(value), null, value)
  }
})
