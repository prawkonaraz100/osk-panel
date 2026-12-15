export type CalendarDayTimelineEvent = {
  id: string
  starts_at?: string
  ends_at?: string
  source_kind?: string
  source_id?: string
  source_date?: string
  all_day?: boolean
  name?: string | null
}

export type CalendarDayTimelineTick = {
  key: string
  instant: string
  elapsedMinutes: number
  time: string
  offset: string
  ambiguous: boolean
  label: string
}

export type CalendarDayTimelinePosition<T extends CalendarDayTimelineEvent> = {
  event: T
  top: number
  height: number
  left: number
  width: number
  startLabel: string
  endLabel: string
  lane: number
  laneCount: number
}

export function buildCalendarDayTimeline<T extends CalendarDayTimelineEvent>(
  events: T[],
  dayStart: string | Date,
  dayEnd: string | Date,
  timezone: string,
): {
  durationMinutes: number
  ticks: CalendarDayTimelineTick[]
  allDay: T[]
  timed: CalendarDayTimelinePosition<T>[]
}
