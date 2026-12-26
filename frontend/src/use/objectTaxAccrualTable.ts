import type { TableColumn } from '../types/components/ui/DataTable';
import type { ObjectTaxAccrualRow } from '../types/models/ObjectTax';
import type { ObjectTaxPeriod } from '../types/models/ObjectTaxAccrual';
import { formatBillingPeriod } from './billingPeriodFormat';
import { formatDate } from './dateFormat';
import { formatMoney } from './moneyFormat';

export const taxBillingMonths = { month: 1, quarter: 3, year: 12 };
const registryColumns: TableColumn<ObjectTaxAccrualRow>[] = [
  { key: 'objectName', label: 'Объект' },
  { key: 'taxName', label: 'Вид начисления' },
];
const accrualColumns: TableColumn<ObjectTaxAccrualRow>[] = [
  { key: 'periodStart', label: 'Период', value: taxPeriodLabel },
  {
    key: 'accrual', label: 'Начислено', class: 'text-end',
    sortValue: (row) => row.accrual ? Number(row.accrual.amount) : null,
  },
  {
    key: 'paymentDueDate', label: 'Оплатить до',
    value: (row) => row.accrual ? formatDate(row.paymentDueDate) : '—',
    sortValue: (row) => row.accrual ? row.paymentDueDate : null,
  },
  {
    key: 'paidAmount', label: 'Оплачено', class: 'text-end',
    value: (row) => row.paidAmount === null ? '—' : formatMoney(row.paidAmount),
  },
];

const statusColumn = { key: 'status', label: 'Статус оплаты', class: 'w-1', sortable: false } as const;

export const taxPaymentStatusLabels = {
  notAccrued: 'Не начислено',
  unpaid: 'Не оплачено',
  partial: 'Частично оплачено',
  paid: 'Оплачено',
  debt: 'Долг',
} as const;

export function taxPaymentStatus({ accrual, status }: Pick<ObjectTaxPeriod, 'accrual' | 'status'>): keyof typeof taxPaymentStatusLabels {
  if (!accrual) return 'notAccrued';

  if (Number(accrual.outstandingAmount) === 0) return 'paid';

  if (Number(accrual.paidAmount) > 0) return 'partial';

  return status === 'overdue' ? 'debt' : 'unpaid';
}

export function taxPeriodLabel(row: ObjectTaxAccrualRow) {
  return formatBillingPeriod(row.periodStart, taxBillingMonths[row.objectTax.period]);
}

const objectColumns = [...accrualColumns, { ...statusColumn, hideHeaderLabel: true }];
const allColumns = [...registryColumns, ...accrualColumns, { ...statusColumn, label: 'Статус' }];

export function objectTaxTableColumns(global: boolean) {
  return global ? allColumns : objectColumns;
}

export function objectTaxTableName(global: boolean) {
  return global ? 'object-tax-accruals-registry' : 'object-tax-accruals-object';
}
