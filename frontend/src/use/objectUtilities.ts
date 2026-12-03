import { providerContractExpiry } from './providerContractExpiry.ts';
import type { ObjectUtilityData, ObjectUtilityRow } from '../types/components/ObjectUtilities';
import {
  unityProviderContractStatusLabels,
  unityProviderContractStatusColors,
} from '../store/unityProviderContracts.ts';

export function presentObjectUtilityRow(row: ObjectUtilityData, meterReadingsEnabled = true): ObjectUtilityRow {
  const { contract } = row;

  return {
    ...row,
    meters: row.meters.map((meter) => ({
      ...meter,
      badgeColor:
        meter.verificationExpired || (meterReadingsEnabled && meter.readingAttention)
          ? 'orange'
          : meterReadingsEnabled && meter.readingSubmitted
            ? 'green'
            : 'secondary',
    })),
    contractNumLabel: contract?.contractNum ?? '—',
    expiryLabel: contract ? providerContractExpiry(contract.expiryDate) : '—',
    statusLabel: contract ? unityProviderContractStatusLabels[contract.status] : '—',
    statusColor: contract ? unityProviderContractStatusColors[contract.status] : 'secondary',
  };
}
