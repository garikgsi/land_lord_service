import type { Colorable } from './Colorable';
import type { NamedRecord } from './NamedRecord';
import type { Meter } from './Meter';

export interface UnityProviderContract {
  isDeleted?: boolean;
  id: number;
  object: NamedRecord & Colorable;
  unityProvider: NamedRecord;
  contractNum: string | null;
  contractDate: string | null;
  expiryDate: string | null;
  isSuspended: boolean;
  status: 'active' | 'suspended' | 'finished';
  unities: NamedRecord[];
  meterId: number | null;
  meters: Meter[];
}
