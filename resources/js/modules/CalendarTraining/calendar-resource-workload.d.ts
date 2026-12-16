export type ResourceWorkloadItem = {
  event_type?: string
  source_kind?: string
  status?: string
  starts_at: string
  ends_at: string
}

export type ResourceWeekWorkload = {
  total: number
  planned: number
  completed: number
  minutes: number
}

export function summarizeResourceWeek(items: ResourceWorkloadItem[]): ResourceWeekWorkload
export function formatResourceWorkloadMinutes(minutes: number): string
