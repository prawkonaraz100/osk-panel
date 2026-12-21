const COLUMNS = [
  ['first_name', 'first_name'],
  ['last_name', 'last_name'],
  ['status', 'status'],
  ['source_code', 'source_code'],
  ['preferred_contact_channel', 'preferred_contact_channel'],
  ['requested_category_id', 'requested_category_id'],
  ['preferred_location_id', 'preferred_location_id'],
  ['assigned_membership_id', 'assigned_membership_id'],
  ['next_follow_up_at', 'next_follow_up_at'],
  ['created_at', 'created_at'],
  ['updated_at', 'updated_at'],
]

function csvCell(value) {
  let text = value === null || value === undefined ? '' : String(value)
  if (/^[\\t\\r ]*[=+\\-@]/.test(text)) text = "'" + text
  return '"' + text.replace(/"/g, '""') + '"'
}

export function serializeSalesLeadCsv(rows) {
  const lines = [
    COLUMNS.map(([, label]) => csvCell(label)).join(','),
    ...rows.map(row => COLUMNS.map(([key]) => csvCell(row[key])).join(',')),
  ]
  return '\uFEFF' + lines.join('\\r\\n') + '\\r\\n'
}
