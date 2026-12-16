export type VehicleDocumentWarning = {
  field: string
  label: string
  date: string
  status: 'expired' | 'expiring' | 'unknown'
  daysRemaining: number | null
}

export function summarizeVehicleDocumentReadiness(
  vehicle: { next_inspection_at?: string | null; oc_valid_until?: string | null; ac_valid_until?: string | null },
  organizationLocalDate: string,
): VehicleDocumentWarning[]

export function formatVehicleDocumentWarning(warning: VehicleDocumentWarning): string
