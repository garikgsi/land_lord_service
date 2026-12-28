export type CalendarEventCategory =
  | 'contract-renewal'
  | 'contract-indexation'
  | 'contract-termination'
  | 'contract-signing'
  | 'meter-verification'
  | 'meter-reading'
  | 'object-tax-accrual'
  | 'object-tax-payment'
  | 'other'
  | 'personal';

export type RoleCalendarScope = 'lawyer' | 'technician' | 'accountant';
export type CalendarScopeId = 'all' | RoleCalendarScope | 'personal';

export interface CalendarScope {
  id: CalendarScopeId;
  label: string;
}

export interface CalendarScopes {
  items: CalendarScope[];
  canAssign: boolean;
}

export interface CalendarEmployee {
  id: number;
  name: string;
}

export interface CalendarEmployees {
  items: CalendarEmployee[];
}

export interface CalendarCompletion {
  kind: string;
  subjectType: string;
  subjectId: number;
  userId: number;
  userName: string | null;
  completedAt: string;
}

export interface PersonalCalendarInput {
  title: string;
  date: string;
  description: string;
  color: string | null;
  responsibleId: number | null;
}

export interface PersonalCalendarForm extends PersonalCalendarInput {
  id?: number;
}

export interface CalendarEventLabel {
  text: string;
  communication?: string;
  objectName?: string;
}

export interface CalendarEvent {
  id: string;
  title: string;
  summary?: string;
  calendarLabel?: CalendarEventLabel;
  start: string;
  allDay: boolean;
  category: CalendarEventCategory;
  description: string;
  links: Array<{ path: string; label: string }>;
  scope?: Exclude<CalendarScopeId, 'all'>;
  roleEventId?: number;
  personalEventId?: number;
  color?: string | null;
  canEdit?: boolean;
  canComplete?: boolean;
  responsible?: CalendarEmployee | null;
  createdByName?: string;
  createdAt?: string;
  completion?: CalendarCompletion | null;
  status?: 'pending' | 'completed' | 'submitted' | 'submitted-late';
}

export interface OverdueCalendarTask {
  id: string;
  title: string;
  date: string;
}

export interface CalendarTaskSummary {
  pendingCount: number;
  overdueTasks: OverdueCalendarTask[];
}

export interface ContractCalendar {
  items: CalendarEvent[];
}
