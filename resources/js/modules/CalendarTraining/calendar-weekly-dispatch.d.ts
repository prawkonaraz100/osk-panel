export interface WeeklyDispatchEvent {
  id: string
  source_id: string
  event_type: string
  source_kind: string
  status: string
  starts_at: string
  instructor_id: string | null
  vehicle_id: string | null
}

export interface WeeklyDispatchDay<T extends WeeklyDispatchEvent = WeeklyDispatchEvent> {
  key: string
  label: string
  items: T[]
  total: number
  assigned: number
  missingInstructor: number
  missingVehicle: number
}

export function buildWeeklyDispatchDays<T extends WeeklyDispatchEvent>(
  events: readonly T[],
  mondayKey: string,
  timezone: string,
): WeeklyDispatchDay<T>[]
