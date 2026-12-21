import type { NamedRecord } from '../models/NamedRecord';

export interface MeterSelectProps {
  id: string;
  utilityId: number | null;
  initial?: NamedRecord;
  label?: string;
  placeholder?: string;
  disabled?: boolean;
  error?: string;
  deadlineError?: string;
  useStoredDeadline?: boolean;
}
