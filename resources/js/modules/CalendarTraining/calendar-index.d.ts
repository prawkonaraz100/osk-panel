export type CalendarIndexedEvent = {
  id: string
  starts_at: string
  instructor_id: string | null
}

export type CalendarIndexes<T extends CalendarIndexedEvent> = {
  byDate: Map<string, T[]>
  byInstructorDate: Map<string, T[]>
}

export function buildCalendarIndexes<T extends CalendarIndexedEvent>(
  events: T[],
  getDateKey: (event: T) => string,
): CalendarIndexes<T>

export function calendarInstructorDateKey(instructorId: string, date: string): string
