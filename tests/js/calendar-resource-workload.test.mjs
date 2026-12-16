import assert from 'node:assert/strict'
import test from 'node:test'
import { formatResourceWorkloadMinutes, summarizeResourceWeek } from '../../resources/js/modules/CalendarTraining/calendar-resource-workload.js'

test('resource workload counts only non-cancelled formal driving lessons', () => {
  const summary = summarizeResourceWeek([
    { event_type: 'driving_lesson', source_kind: 'training_session', status: 'planned', starts_at: '2026-12-14T08:00:00Z', ends_at: '2026-12-14T09:00:00Z' },
    { event_type: 'driving_lesson', source_kind: 'training_session', status: 'completed', starts_at: '2026-12-15T08:00:00Z', ends_at: '2026-12-15T09:30:00Z' },
    { event_type: 'driving_lesson', source_kind: 'training_session', status: 'cancelled', starts_at: '2026-12-16T08:00:00Z', ends_at: '2026-12-16T10:00:00Z' },
    { event_type: 'general_event', source_kind: 'calendar_event', status: 'planned', starts_at: '2026-12-17T08:00:00Z', ends_at: '2026-12-17T12:00:00Z' },
    { event_type: 'driving_lesson', source_kind: 'calendar_event', status: 'planned', starts_at: '2026-12-18T08:00:00Z', ends_at: '2026-12-18T09:00:00Z' },
  ])

  assert.deepEqual(summary, { total: 2, planned: 1, completed: 1, minutes: 150 })
})

test('resource workload ignores invalid and negative durations', () => {
  const summary = summarizeResourceWeek([
    { event_type: 'driving_lesson', source_kind: 'training_session', status: 'planned', starts_at: 'invalid', ends_at: '2026-12-14T09:00:00Z' },
    { event_type: 'driving_lesson', source_kind: 'training_session', status: 'planned', starts_at: '2026-12-14T10:00:00Z', ends_at: '2026-12-14T09:00:00Z' },
  ])

  assert.deepEqual(summary, { total: 2, planned: 2, completed: 0, minutes: 0 })
})

test('resource workload duration formatting is compact and stable', () => {
  assert.equal(formatResourceWorkloadMinutes(0), '0 min')
  assert.equal(formatResourceWorkloadMinutes(60), '1 h')
  assert.equal(formatResourceWorkloadMinutes(95), '1 h 35 min')
  assert.equal(formatResourceWorkloadMinutes(-10), '0 min')
})
