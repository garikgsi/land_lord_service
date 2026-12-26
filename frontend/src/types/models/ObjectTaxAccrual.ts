import type { ObjectTaxPayment } from './ObjectTaxPayment';

export interface ObjectTaxAccrual {
  id: number;
  amount: string;
  createdOn: string;
  paidAmount: string;
  outstandingAmount: string;
  outstandingAtDeadline: string | null;
  payments: ObjectTaxPayment[];
}

export type ObjectTaxPeriodStatus =
  | 'expected'
  | 'missing'
  | 'awaitingPayment'
  | 'overdue'
  | 'paid'
  | 'paidLate';

export interface ObjectTaxPeriod {
  id: string;
  periodStart: string;
  coverageStart: string;
  periodEnd: string;
  expectedOn: string;
  paymentDueDate: string | null;
  status: ObjectTaxPeriodStatus;
  accrual: ObjectTaxAccrual | null;
}

export interface ObjectTaxPeriodList {
  items: ObjectTaxPeriod[];
  today: string;
}
