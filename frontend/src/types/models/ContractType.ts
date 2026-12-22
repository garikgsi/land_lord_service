import type { NamedRecord } from './NamedRecord';

export interface ContractType extends NamedRecord {
  usesArea: boolean;
  areaLocked?: boolean;
}
