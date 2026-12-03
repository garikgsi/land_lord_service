import type { ContractUtilityPayment } from '../models/Contract';

export interface ContractDraft {
  objectId: number | null;
  renterId: number | null;
  contractTypeId: number | null;
  isSigned: boolean;
  contractNum: string;
  contractDate: string;
  expiryDate: string;
  monthlyPayment: string;
  utilityPayment: ContractUtilityPayment;
  hasHoliday: boolean;
  holidayUntil: string;
  indexationOnRenewal: boolean;
  securityPayment: string;
  square: string;
  spaceName: string;
  increaseDate: string;
  increasePercent: string;
}
