<script setup lang="ts">
import { IconCash, IconFilePlus, IconReceipt } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import type { TableRowAction } from '../types/components/ui/DataTable';
import type { ObjectTaxAccrualRow } from '../types/models/ObjectTax';
import {
  objectTaxTableColumns,
  objectTaxTableName,
  taxPaymentStatus,
  taxPaymentStatusLabels,
  taxPeriodLabel,
} from '../use/objectTaxAccrualTable';
import { formatDate } from '../use/dateFormat';
import { showNotice } from '../use/notice';
import { latePaymentBadge } from '../use/objectTaxBadge';
import { formatTableMoney } from '../use/tableMoney';
import ObjectTaxAccrualForm from './ObjectTaxAccrualForm.vue';
import ObjectTaxPaymentsModal from './ObjectTaxPaymentsModal.vue';
import Badge from './ui/Badge.vue';
import DataTable from './ui/DataTable.vue';

const props = defineProps<{
  rows: ObjectTaxAccrualRow[];
  canPost: boolean;
  today: string;
  global?: boolean;
  loading?: boolean;
}>();
const emit = defineEmits<{ saved: [] }>();
const accrualForm = ref<{ row: ObjectTaxAccrualRow; withPayment: boolean }>();
const paymentForm = ref<{ id: string; addImmediately: boolean }>();
const paymentRow = computed(() => props.rows.find((row) => row.id === paymentForm.value?.id));
const columns = computed(() => objectTaxTableColumns(!!props.global));
const preferenceName = computed(() => objectTaxTableName(!!props.global));

function endpoint(row: ObjectTaxAccrualRow) {
  return '/api/objects/' + row.objectTax.objectId + '/taxes/' + row.objectTax.id + '/accruals';
}

function paymentTitle(row: ObjectTaxAccrualRow) {
  const period = taxPeriodLabel(row);
  const yearSuffix = row.objectTax.period === 'year' ? '' : ' года';

  return `Оплата за ${row.taxName} за ${period}${yearSuffix}`;
}

function money(amount: string) {
  return formatTableMoney(amount).value;
}

const paymentStatusColors = {
  notAccrued: 'secondary',
  unpaid: 'secondary',
  partial: 'orange',
  paid: 'green',
  debt: 'red',
};

const objectPaymentStatusLabels = {
  ...taxPaymentStatusLabels,
  unpaid: 'Нет',
  paid: 'Полностью',
};

function paymentStatus(row: ObjectTaxAccrualRow) {
  if (row.status === 'paidLate') return latePaymentBadge;

  const status = taxPaymentStatus(row);
  const labels = props.global ? taxPaymentStatusLabels : objectPaymentStatusLabels;
  const color = row.status === 'overdue' ? 'red' : paymentStatusColors[status];

  return {
    label: status === 'notAccrued' ? '—' : labels[status],
    color,
  };
}

function actions(row: ObjectTaxAccrualRow): TableRowAction[] {
  if (!row.accrual) {
    return props.canPost && row.objectTax.linked
      ? [
        { value: 'accrue', label: 'Начислить', icon: IconFilePlus, run: () => { accrualForm.value = { row, withPayment: false }; } },
        { value: 'accrue-pay', label: 'Начислить и оплатить', icon: IconCash, run: () => { accrualForm.value = { row, withPayment: true }; } },
      ]
      : [];
  }

  const items: TableRowAction[] = [];

  if (props.canPost && Number(row.accrual.outstandingAmount) > 0) {
    items.push({ value: 'pay', label: 'Оплатить', icon: IconCash, run: () => { paymentForm.value = { id: row.id, addImmediately: true }; } });
  }

  items.push({
    value: 'payments',
    label: 'Оплаты',
    icon: IconReceipt,
    disabled: row.accrual.payments.length === 0,
    run: () => { paymentForm.value = { id: row.id, addImmediately: false }; },
  });

  return items;
}

function savedAccrual() {
  showNotice(accrualForm.value?.withPayment ? 'Начисление и оплата сохранены.' : 'Начисление сохранено.');
  accrualForm.value = undefined;
  emit('saved');
}

function savedPayment() {
  paymentForm.value = undefined;
  emit('saved');
}
</script>

<template>
  <DataTable
    :preference-name="preferenceName"
    :rows="rows"
    :columns="columns"
    :loading="loading"
    :row-menu="actions"
    caption="Имущественные начисления"
    empty-text="Нет начислений за выбранные периоды."
    hide-heading
    hide-column-picker
    mobile-list
    client-pagination
    :mobile-title="taxPeriodLabel"
  >
    <template #cell="{ row, column }">
      <template v-if="column.key === 'accrual'">
        <span v-if="row.accrual">
          {{ money(row.accrual.amount) }}
        </span>
        <Badge
          v-else
          :color="row.status === 'missing' && 'red' || 'secondary'"
        >
          Нет
        </Badge>
      </template>
      <template v-else-if="column.key === 'status'">
        <Badge
          v-if="row.accrual"
          :color="paymentStatus(row).color"
        >
          {{ paymentStatus(row).label }}
        </Badge>
        <span v-else>
          —
        </span>
      </template>
      <template v-else>
        {{ column.value?.(row) ?? row[column.key as keyof ObjectTaxAccrualRow] }}
      </template>
    </template>
    <template #mobileMeta="{ row }">
      <Badge :color="paymentStatus(row).color">
        {{ paymentStatus(row).label }}
      </Badge>
    </template>
    <template #mobileDetails="{ row }">
      <div v-if="global">
        {{ row.objectName }} · {{ row.taxName }}
      </div>
      <div v-if="row.accrual">
        {{ money(row.accrual.amount) }} руб. · до {{ formatDate(row.paymentDueDate) }}
        <div>
          Оплачено {{ money(row.accrual.paidAmount) }} руб.
        </div>
      </div>
      <div v-else>
        Начислено — нет · с {{ formatDate(row.expectedOn) }}
      </div>
    </template>
  </DataTable>
  <ObjectTaxAccrualForm
    v-if="accrualForm"
    :endpoint="endpoint(accrualForm.row)"
    :object-name="accrualForm.row.objectName"
    :tax-name="accrualForm.row.taxName"
    :today="today"
    :period="accrualForm.row"
    :period-label="taxPeriodLabel(accrualForm.row)"
    :with-payment="accrualForm.withPayment"
    @close="accrualForm = undefined"
    @saved="savedAccrual"
  />
  <ObjectTaxPaymentsModal
    v-if="paymentRow?.accrual && paymentForm"
    :endpoint="endpoint(paymentRow) + '/' + paymentRow.accrual.id + '/payments'"
    :accrual="paymentRow.accrual"
    :object-name="paymentRow.objectName"
    :period="taxPeriodLabel(paymentRow)"
    :payment-title="paymentTitle(paymentRow)"
    :can-post="canPost"
    :today="today"
    :add-immediately="paymentForm.addImmediately"
    @close="paymentForm = undefined"
    @saved="savedPayment"
    @deleted="emit('saved')"
  />
</template>
