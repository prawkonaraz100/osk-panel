export declare function localMinute(value: string, timezone: string): string
export declare function zonedInstant(value: string, timezone: string): string | null

export declare function organizationLocalDate(value: string | Date, timezone: string): string
export declare function mondayOfWeek(date: string): string
export declare function addCalendarDays(date: string, days: number): string

export type WorktimeGroupEntry = {
  starts_at: string
  status: string
  elapsed_minutes: number
  break_minutes: number
  net_minutes: number
}

export type WorktimeDayGroup<T extends WorktimeGroupEntry = WorktimeGroupEntry> = {
  date: string
  entries: T[]
  elapsed_minutes: number
  break_minutes: number
  net_minutes: number
  recorded_count: number
  voided_count: number
}

export declare function groupEntriesByLocalDate<T extends WorktimeGroupEntry>(
  entries: T[],
  timezone: string,
): WorktimeDayGroup<T>[]
