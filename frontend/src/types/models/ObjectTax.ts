import type { ObjectTaxPeriod } from './ObjectTaxAccrual';
import type { Tax } from './Tax';

export interface ObjectTax extends Omit<Tax, 'periodLocked'> {
  taxId: number;
  objectId: number;
  objectName: string;
  contractorId: number;
  counterparty: string;
  linked: boolean;
  active: boolean;
  validFrom: string;
  validUntil: string | null;
  periods: ObjectTaxPeriod[];
}

export interface ObjectTaxList {
  items: ObjectTax[];
  canLink: boolean;
  canEditLink: boolean;
  canUnlink: boolean;
  canCreateTypes: boolean;
  canPost: boolean;
  today: string;
}

export interface ObjectTaxAccrualRow extends ObjectTaxPeriod {
  paidAmount: string | null;
  objectTax: ObjectTax;
  objectName: string;
  taxName: string;
}
