import {
  IconAlertTriangle,
  IconCashPlus,
  IconCircleX,
  IconTransfer,
  IconCircleCheck,
  IconDiscount,
  IconReceipt,
  IconRestore,
  IconTrash,
} from '@tabler/icons-vue';
import { compareDecimal } from './decimal.ts';
import type { ContractAccrualAction } from '../types/components/ContractAccrualAction';
import type { ActionMenuItem } from '../types/components/ui/ActionMenu';
import type { ContractAccrual } from '../types/models/ContractAccrual';

export function contractAccrualMenuItems(
  row: ContractAccrual,
  canRecordPayment: boolean,
  canCorrect: boolean,
  deletablePaymentCount: number,
): ActionMenuItem<ContractAccrualAction>[] {
  const items: ActionMenuItem<ContractAccrualAction>[] = [];

  if (row.utility) {
    const { status, canRecordPayment, canCancel } = row.utility;

    if (canRecordPayment) {
      items.push(
        {
          value: 'utilityFull',
          label: 'Оплачено полностью',
          icon: IconCircleCheck,
          iconColor: 'success',
          disabled: status !== 'unpaid' && status !== 'partial',
        },
        {
          value: 'utilityPartial',
          label: 'Оплачено частично',
          icon: IconAlertTriangle,
          iconColor: 'orange',
          disabled: status !== 'unpaid',
        },
      );
    }

    if (canCancel) {
      items.push({
        value: 'utilityCancel',
        label: 'Отменить начисление',
        icon: IconCircleX,
        iconColor: 'danger',
        disabled: status !== 'unpaid',
      });
    }

    return items;
  }

  const fullyPaid = row.payment?.fullyPaid ?? false;
  const onHoliday = row.adjustment === 'holiday';
  const disablePaymentAndCorrections = fullyPaid || onHoliday;

  if (canRecordPayment) {
    if (fullyPaid || compareDecimal(row.amount, '0') > 0) {
      items.push({
        value: 'full',
        label: 'Оплачено полностью',
        icon: IconCircleCheck,
        iconColor: 'success',
        disabled: fullyPaid,
      });
    }

    if (!row.isSecurityDeposit) {
      let description: string | undefined;

      if (fullyPaid) description = 'Начисление полностью оплачено.';
      else if (onHoliday || compareDecimal(row.remainingAmount, '0') <= 0)
        description = 'Нет суммы к оплате.';
      else if (compareDecimal(row.depositCreditAmount ?? '0', '0') <= 0)
        description = 'Нет доступного остатка обеспечения.';

      items.push({
        value: 'credit',
        label: 'Зачесть обеспечительный платёж',
        icon: IconTransfer,
        iconColor: 'success',
        disabled: !!description,
        description,
      });
    }

    items.push(
      {
        value: 'payment',
        label: 'Внести оплату',
        icon: IconCashPlus,
        iconColor: 'success',
        disabled: disablePaymentAndCorrections,
      },
      {
        value: 'payments',
        label: 'Платежи',
        icon: IconReceipt,
        iconColor: 'primary',
        disabled: row.payments.length === 0,
      },
    );
  }

  if (canCorrect) {
    items.push({
      value: 'discount',
      label: 'Скидка',
      icon: IconDiscount,
      iconColor: 'orange',
      disabled: disablePaymentAndCorrections,
    });
  }

  if (row.fullAccrual)
    items.push({
      value: 'restore',
      label: 'Полное начисление',
      icon: IconRestore,
      iconColor: 'success',
      disabled: fullyPaid,
    });

  if (deletablePaymentCount > 0) {
    items.push({
      value: 'delete',
      label: 'Удалить оплату',
      icon: IconTrash,
      iconColor: 'secondary',
      disabled: deletablePaymentCount !== row.payments.length,
    });
  }

  return items;
}
