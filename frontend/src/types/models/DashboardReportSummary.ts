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
  utilityPosted: number;
  utilityMissing: number;
  previousRent: Decimal;
  rentChangePercent: Decimal | null;
  tenantAccruals: { id: number; name: string; amount: Decimal }[];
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

export type DashboardReportData =
  | { name: 'debt-report'; values: DashboardDebtSummary }
  | { name: 'accrual-report'; values: DashboardAccrualSummary }
  | { name: 'contracts'; values: DashboardContractSummary };
