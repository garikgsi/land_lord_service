import type { NamedRecord } from './NamedRecord';

export interface Renter extends NamedRecord {
  isDeleted?: boolean;
  inn: string | null;
  ownership: NamedRecord;
}
