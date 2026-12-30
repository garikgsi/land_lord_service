import type { RegistryList } from '../api/Registry';
import type { SecurityDepositBalance } from './Contract';

interface ContractAccrualPayment {
  id: number;
  amount: `${number}`;
  date: string;
}

interface DeletableContractAccrualPayment extends ContractAccrualPayment {
  deleteUntil: string | null;
}

interface ContractAccrualDetails {
  id: number;
  periodMonth: string;
  periodStart: string;
  periodEnd: string;
  billingMonths: number;
  paymentDueDate: string | null;
  paymentDueReached: boolean;
  adjustment: 'discount' | 'holiday' | 'manual' | null;
  isHoliday: boolean;
  isSecurityDeposit: boolean;
  depositCreditAmount: `${number}`;
  canCorrect: boolean;
  canEditAmount: boolean;
  canDeleteAccrual: boolean;
  discount: { amount: `${number}`; percent: `${number}` } | null;
  contract: { id: number; contractNum: string; monthlyPayment: `${number}` };
  objectName: string;
  renterName: string;
  contractTypeName: string;
  fullAccrual: { amount: `${number}`; correctionId: number } | null;
  payment: {
    fullyPaid: boolean;
    amount: `${number}`;
    date: string;
  } | null;
  payments: (ContractAccrualPayment & {
    createdByName: string;
    isDepositCredit: boolean;
    isWalletCredit: boolean;
    appliedAmount: string;
  })[];
  deletablePayments: DeletableContractAccrualPayment[];
}

export type UtilityAccrualStatus = 'unpaid' | 'partial' | 'paid' | 'cancelled';

export interface UtilityContractAccrual extends ContractAccrualDetails {
  accrualType: 'utility';
  utility: { status: UtilityAccrualStatus; hasDebt: boolean; canRecordPayment: boolean; canCancel: boolean };
  amount: null;
  remainingAmount: null;
  debtAmount: null;
}

export interface MonetaryContractAccrual extends ContractAccrualDetails {
  accrualType: 'rent' | 'securityDeposit';
  utility: null;
  amount: `${number}`;
  remainingAmount: `${number}`;
  debtAmount: `${number}`;
}

export type ContractAccrual = MonetaryContractAccrual | UtilityContractAccrual;
export type ContractAccrualType = ContractAccrual['accrualType'];

export type PeriodAccrualType = 'rent' | 'utility' | 'both';

export interface ContractAccrualList extends RegistryList<ContractAccrual> {
  totals?: {
    charged: `${number}`;
    paid: `${number}`;
    remaining: `${number}`;
  };
  accruedPeriods?: string[];
  canAddAccrual: boolean;
  canChargeDeposit: boolean;
  nextAccrualPeriod: string | null;
  availableAccrualPeriods: string[];
  accrualPeriodsByType?: Record<PeriodAccrualType, string[]>;
  canRecordPayment: boolean;
  walletBalance: string | null;
  securityBalance: SecurityDepositBalance | null;
  canCorrect: boolean;
}

export interface ContractAccrualReportRow {
  id: number;
  contractNum: string;
  renterName: string;
  contractTypeName: string;
  objectName: string;
  contractAmount: `${number}`;
  rentAmount?: `${number}` | null;
  periodMonth: string;
  utilityRequired: boolean;
  rentBelowMonthlyPayment: boolean;
  rent: MonetaryContractAccrual | null;
  utility: UtilityContractAccrual | null;
  canAddAccrual: boolean;
}

export interface ContractAccrualReport extends RegistryList<ContractAccrualReportRow> {
  totals: {
    contractAmount: `${number}`;
    rent: `${number}`;
    difference: `${number}`;
  };
}
