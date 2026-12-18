export type ResourceDocumentWarning = {
  field: string
  label: string
  date: string
  status: 'expired' | 'expiring' | 'unknown'
  daysRemaining: number | null
}

export type VehicleDocumentWarning = ResourceDocumentWarning
export type StaffDocumentWarning = ResourceDocumentWarning

export function summarizeVehicleDocumentReadiness(
  vehicle: { next_inspection_at?: string | null; oc_valid_until?: string | null; ac_valid_until?: string | null },
  organizationLocalDate: string,
): VehicleDocumentWarning[]

export function summarizeStaffDocumentReadiness(
  staff: { card_valid_until?: string | null; medical_exam_valid_until?: string | null; psychological_exam_valid_until?: string | null },
  organizationLocalDate: string,
): StaffDocumentWarning[]

export function formatResourceDocumentWarning(warning: ResourceDocumentWarning): string
export function formatVehicleDocumentWarning(warning: VehicleDocumentWarning): string
export function formatStaffDocumentWarning(warning: StaffDocumentWarning): string
