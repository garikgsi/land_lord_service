import type { ContractInterventionReason } from './ContractIntervention';

type Decimal = `${number}`;

interface SummaryWeek {
  start: string;
  end: string;
}

export interface DashboardDebtSummary {
  periodMonth: string | null;
  paymentMonth: string;
  rentDue: Decimal;
  depositDue: Decimal;
  remaining: Decimal;
  charged: Decimal;
  paid: Decimal;
  utilityDebt: number;
  utilityUnpaid: number;
  utilityPartial: number;
  utilityPaid: number;
  received: Decimal;
  previousReceived: Decimal;
  receivedChangePercent: Decimal | null;
  days: { date: string; amount: Decimal }[];
  objectDebts: { id: number; name: string; color: string | null; amount: Decimal }[];
}

export interface DashboardAccrualSummary {
  periodMonth: string;
  contractAmount: Decimal;
  rent: Decimal;
  difference: Decimal;
  rentPosted: number;
  rentMissing: number;
  depositMissing: number;
  utilityPosted: number;
  utilityMissing: number;
  previousRent: Decimal;
  rentChangePercent: Decimal | null;
  tenantAccruals: { id: number; name: string; amount: Decimal }[];
}

export interface DashboardObjectTaxSummary {
  accrued: Decimal;
  paid: Decimal;
  outstanding: Decimal;
  overdue: Decimal;
  notOverdue: Decimal;
  missing: number | null;
  months: { month: string; accrued: Decimal; paid: Decimal }[];
  objectDebts: { id: number | null; name: string; amount: Decimal }[];
  objectAccruals: { id: number | null; name: string; amount: Decimal }[];
}

type ActionCounts = Record<ContractInterventionReason, number>;

export interface DashboardContractSummary {
  from: string;
  through: string;
  upcoming: ActionCounts;
  overdue: ActionCounts;
  next: Record<ContractInterventionReason, string | null>;
  weeks: (SummaryWeek & ActionCounts)[];
}

export interface DashboardMeterVerificationSummary {
  installed: number;
  overdue: number;
  nextDate: string | null;
  nextObjectName: string | null;
  nextUtilityName: string | null;
  installedByUtility: { id: number; name: string; count: number; monthlyCounts: number[] }[];
  months: { month: string; count: number }[];
}

export type DashboardReportData =
  | { name: 'debt-report'; values: DashboardDebtSummary }
  | { name: 'accrual-report'; values: DashboardAccrualSummary }
  | { name: 'object-tax-accruals'; values: DashboardObjectTaxSummary }
  | { name: 'contracts'; values: DashboardContractSummary }
  | { name: 'meter-verifications'; values: DashboardMeterVerificationSummary };
