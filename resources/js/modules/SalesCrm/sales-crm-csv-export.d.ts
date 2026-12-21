export type SalesLeadCsvRow = {
  first_name: string
  last_name: string
  status: string
  source_code: string | null
  preferred_contact_channel: string | null
  requested_category_id: string | null
  preferred_location_id: string | null
  assigned_membership_id: string | null
  next_follow_up_at: string | null
  created_at: string
  updated_at: string
}
export function serializeSalesLeadCsv(rows: SalesLeadCsvRow[]): string
