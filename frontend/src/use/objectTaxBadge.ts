import type { ObjectTaxPeriod } from '../types/models/ObjectTaxAccrual';

export const latePaymentBadge = { label: 'Оплачено с просрочкой', color: 'orange' };

export function objectTaxBadge(
  periods: readonly Pick<ObjectTaxPeriod, 'status'>[],
): { label: string; color: string; title?: string } | undefined {
  const statuses = new Set(periods.map((period) => period.status));

  if (statuses.has('overdue'))
    return { label: 'Не оплачено', color: 'red', title: 'Обязательство не погашено в установленный срок' };

  if (statuses.has('missing')) return { label: 'Не начислено', color: 'red' };

  if (statuses.has('awaitingPayment')) return { label: 'Начислено', color: 'green' };

  if (statuses.has('paidLate')) return latePaymentBadge;

  if (statuses.has('paid')) return { label: 'Оплачено', color: 'green' };
}
