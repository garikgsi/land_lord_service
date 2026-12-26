import type { Contractor } from '../models/Contractor';
import type { Unity } from '../models/Unity';
import type { Meter } from '../models/Meter';
import type { UnityProviderContract } from '../models/UnityProviderContract';

export interface ObjectUtilityData {
  id: string;
  objectUnityProviderId: number | null;
  unity: Unity | null;
  unityProvider: Contractor;
  meters: Meter[];
  contract: UnityProviderContract | null;
  expiryAttention: boolean;
}

export interface ObjectUtilityRow extends ObjectUtilityData {
  meters: (Meter & { badgeColor: string })[];
  contractNumLabel: string;
  expiryLabel: string;
  statusLabel: string;
  statusColor: string;
}
