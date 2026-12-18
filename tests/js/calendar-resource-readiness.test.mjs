import assert from 'node:assert/strict'
import test from 'node:test'
import { formatStaffDocumentWarning, formatVehicleDocumentWarning, summarizeStaffDocumentReadiness, summarizeVehicleDocumentReadiness } from '../../resources/js/modules/CalendarTraining/calendar-resource-readiness.js'

test('vehicle document warnings distinguish expired, due today and expiring within 30 OSK-local days', () => {
  const warnings = summarizeVehicleDocumentReadiness({
    next_inspection_at: '2026-12-15',
    oc_valid_until: '2026-12-16',
    ac_valid_until: '2027-01-15',
  }, '2026-12-16')

  assert.deepEqual(warnings.map(item => [item.field, item.status, item.daysRemaining]), [
    ['next_inspection_at', 'expired', -1],
    ['oc_valid_until', 'expiring', 0],
    ['ac_valid_until', 'expiring', 30],
  ])
  assert.equal(formatVehicleDocumentWarning(warnings[0]), 'Badanie techniczne: wygasło 2026-12-15')
  assert.equal(formatVehicleDocumentWarning(warnings[1]), 'OC: wygasa dziś')
  assert.equal(formatVehicleDocumentWarning(warnings[2]), 'AC: wygasa za 30 dni (2027-01-15)')
})

test('vehicle document warnings omit missing and distant dates without treating missing as valid', () => {
  assert.deepEqual(summarizeVehicleDocumentReadiness({
    next_inspection_at: null,
    oc_valid_until: '2027-02-01',
    ac_valid_until: undefined,
  }, '2026-12-16'), [])
})

test('invalid local date suppresses derived warnings and malformed source dates remain visible as unknown', () => {
  assert.deepEqual(summarizeVehicleDocumentReadiness({ oc_valid_until: 'not-a-date' }, 'not-a-date'), [])
  const warnings = summarizeVehicleDocumentReadiness({ oc_valid_until: 'not-a-date' }, '2026-12-16')
  assert.equal(warnings[0].status, 'unknown')
  assert.equal(formatVehicleDocumentWarning(warnings[0]), 'OC: nieprawidłowa data (not-a-date)')
})

test('staff document warnings cover authorization, medical and psychological validity in OSK-local civil dates', () => {
  const warnings = summarizeStaffDocumentReadiness({
    card_valid_until: '2026-12-15',
    medical_exam_valid_until: '2026-12-16',
    psychological_exam_valid_until: '2027-01-15',
  }, '2026-12-16')

  assert.deepEqual(warnings.map(item => [item.field, item.status, item.daysRemaining]), [
    ['card_valid_until', 'expired', -1],
    ['medical_exam_valid_until', 'expiring', 0],
    ['psychological_exam_valid_until', 'expiring', 30],
  ])
  assert.equal(formatStaffDocumentWarning(warnings[0]), 'Uprawnienia instruktora: wygasło 2026-12-15')
  assert.equal(formatStaffDocumentWarning(warnings[1]), 'Badania lekarskie: wygasa dziś')
  assert.equal(formatStaffDocumentWarning(warnings[2]), 'Badania psychologiczne: wygasa za 30 dni (2027-01-15)')
})

test('staff warnings omit missing and distant dates and surface malformed source dates as unknown', () => {
  assert.deepEqual(summarizeStaffDocumentReadiness({
    card_valid_until: null,
    medical_exam_valid_until: '2027-02-01',
    psychological_exam_valid_until: undefined,
  }, '2026-12-16'), [])
  const warnings = summarizeStaffDocumentReadiness({ medical_exam_valid_until: 'bad-date' }, '2026-12-16')
  assert.equal(warnings[0].status, 'unknown')
  assert.equal(formatStaffDocumentWarning(warnings[0]), 'Badania lekarskie: nieprawidłowa data (bad-date)')
})
