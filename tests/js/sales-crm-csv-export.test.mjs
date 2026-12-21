import assert from 'node:assert/strict'
import test from 'node:test'
import { serializeSalesLeadCsv } from '../../resources/js/modules/SalesCrm/sales-crm-csv-export.js'

test('CSV export quotes every cell, preserves UTF-8 BOM and CRLF rows', () => {
  const csv = serializeSalesLeadCsv([{
    first_name: 'Łukasz',
    last_name: 'Test "CRM"',
    status: 'Nowy',
    source_code: 'web,formularz',
    preferred_contact_channel: null,
    requested_category_id: null,
    preferred_location_id: null,
    assigned_membership_id: null,
    next_follow_up_at: null,
    created_at: '2026-12-21T10:00:00Z',
    updated_at: '2026-12-21T10:00:00Z',
  }])
  assert.ok(csv.startsWith('\\uFEFF'))
  assert.match(csv, /"Łukasz","Test ""CRM""","Nowy","web,formularz"/)
  assert.ok(csv.endsWith('\\r\\n'))
  assert.equal(csv.split('\\r\\n').length, 3)
})

test('CSV export neutralizes spreadsheet formulas in untrusted text fields', () => {
  const csv = serializeSalesLeadCsv([{
    first_name: '=HYPERLINK("https://example.test")',
    last_name: '+SUM(1,1)',
    status: '-2+3',
    source_code: '@command',
    preferred_contact_channel: 'phone',
    requested_category_id: null,
    preferred_location_id: null,
    assigned_membership_id: null,
    next_follow_up_at: null,
    created_at: '2026-12-21T10:00:00Z',
    updated_at: '2026-12-21T10:00:00Z',
  }])
  assert.match(csv, /"'=HYPERLINK(""https:\/\/example\.test"")"/)
  assert.match(csv, /"'+SUM\(1,1\)"/)
  assert.match(csv, /"'-2\+3"/)
  assert.match(csv, /"'@command"/)
})
