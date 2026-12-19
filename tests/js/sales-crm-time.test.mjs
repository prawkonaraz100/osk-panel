import assert from 'node:assert/strict'
import test from 'node:test'
import {
  formatOrganizationDateTime,
  organizationLocalDateTimeToInstant,
  organizationLocalDateTimeValue,
} from '../../resources/js/modules/SalesCrm/sales-crm-time.js'

test('contact history wall times use the OSK timezone, not the browser timezone', () => {
  const instant = organizationLocalDateTimeToInstant('2030-01-15T12:30:45', 'Europe/Warsaw')
  assert.equal(instant, '2030-01-15T11:30:45.000Z')
  assert.equal(organizationLocalDateTimeValue(instant, 'Europe/Warsaw'), '2030-01-15T12:30:45')
  assert.equal(organizationLocalDateTimeValue('2030-01-15T11:00:00.000Z', 'Europe/Warsaw'), '2030-01-15T12:00')
  assert.match(formatOrganizationDateTime(instant, 'Europe/Warsaw'), /12:30/)
  assert.match(formatOrganizationDateTime(instant, 'Europe/Warsaw'), /GMT\+1/)
})

test('contact history rejects nonexistent and repeated OSK wall times', () => {
  assert.equal(organizationLocalDateTimeToInstant('2030-03-31T02:30:00', 'Europe/Warsaw'), null)
  assert.equal(organizationLocalDateTimeToInstant('2030-10-27T02:30:00', 'Europe/Warsaw'), null)
})

test('contact history disambiguates the two instants in a repeated OSK hour', () => {
  const summer = formatOrganizationDateTime('2030-10-27T00:30:00.000Z', 'Europe/Warsaw')
  const winter = formatOrganizationDateTime('2030-10-27T01:30:00.000Z', 'Europe/Warsaw')
  assert.notEqual(summer, winter)
  assert.match(summer, /GMT\+2/)
  assert.match(winter, /GMT\+1/)
})

test('contact history conversion fails closed for invalid zones and malformed values', () => {
  assert.equal(organizationLocalDateTimeToInstant('2030-01-15T12:30', 'Not/A_Timezone'), null)
  assert.equal(organizationLocalDateTimeToInstant('2030-02-30T12:30:00', 'Europe/Warsaw'), null)
  assert.equal(organizationLocalDateTimeValue('not-an-instant', 'Europe/Warsaw'), '')
})
