import type { CalendarEvent } from '../types/api/ContractCalendar';

export function isCalendarEventCompleted(status: CalendarEvent['status']): boolean {
  return status === 'completed' || status === 'submitted' || status === 'submitted-late';
}
