<script setup lang="ts">
import { computed } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import { contractAccrualTypeLabels } from '../store/contracts';
import { compareDecimal } from '../use/decimal';
import ContractAccrualDueDate from './ContractAccrualDueDate.vue';
import type { ContractAccrual } from '../types/models/ContractAccrual';
import Badge from './ui/Badge.vue';
import EntityPreviewBadge from './ui/EntityPreviewBadge.vue';
import DataListItem from './ui/DataListItem.vue';
import TableMoney from './ui/TableMoney.vue';

const props = defineProps<{
  accrual: ContractAccrual;
  period: string;
  to?: RouteLocationRaw;
  withinContract?: boolean;
  showContractType?: boolean;
  showDueDate?: boolean;
}>();
const accrualType = computed(() => contractAccrualTypeLabels[props.accrual.accrualType]);
const title = computed(() => props.withinContract ? accrualType.value : props.accrual.renterName);
const utilityStatuses = {
  unpaid: { label: 'К оплате', color: 'text-secondary' },
  partial: { label: 'Частично оплачено', color: 'text-secondary' },
  paid: { label: 'Оплачено', color: 'text-green' },
  cancelled: { label: 'Отменено', color: 'text-secondary' },
};
const paymentStatus = computed(() => {
  const { accrual } = props;

  if (accrual.utility?.hasDebt) {
    return accrual.utility.status === 'partial'
      ? { label: 'Долг · частично оплачено', color: 'text-orange', amount: null }
      : { label: 'Долг', color: 'table-money-negative', amount: null };
  }

  if (accrual.utility) return { ...utilityStatuses[accrual.utility.status], amount: null };

  const debt = accrual.debtAmount;

  if (compareDecimal(debt, '0') > 0) {
    return { label: 'Долг', color: 'table-money-negative', amount: debt };
  }

  if (compareDecimal(accrual.remainingAmount, '0') > 0) {
    return { label: 'К оплате', color: 'text-secondary', amount: accrual.remainingAmount };
  }

  return { label: 'Оплачено', color: 'text-green', amount: accrual.payment?.amount ?? '0' };
});
</script>

<template>
  <DataListItem
    :title="title"
    :to="to"
  >
    <template #meta>
      <span
        v-if="withinContract && !accrual.isSecurityDeposit"
        class="small text-blue text-end"
      >
        {{ period }}
      </span>
      <EntityPreviewBadge
        v-if="!withinContract"
        :to="{ path: '/contracts/' + accrual.contract.id, query: { tab: 'accruals' } }"
        size="small"
        class="list-item-meta-badge flex-shrink-0"
        wrap
      >
        {{ accrual.contract.contractNum }}
      </EntityPreviewBadge>
    </template>
    <div
      v-if="showContractType"
      class="small text-secondary"
    >
      {{ accrual.contractTypeName }}
    </div>
    <div
      v-if="withinContract && accrual.amount !== null"
      class="d-flex flex-wrap align-items-center gap-1 py-1 small"
    >
      <span class="text-secondary">
        Начислено
      </span>
      <span class="text-nowrap">
        <TableMoney :amount="accrual.amount" />
        руб.
      </span>
      <Badge
        v-if="accrual.isHoliday || accrual.adjustment === 'holiday'"
        color="red"
      >
        Каникулы
      </Badge>
      <Badge
        v-else-if="accrual.adjustment === 'discount'"
        color="orange"
      >
        Скидка
      </Badge>
    </div>
    <div
      v-if="!withinContract"
      class="list-group-item-description text-wrap small"
    >
      {{ accrualType }}<template v-if="!accrual.isSecurityDeposit">
        · {{ period }}
      </template>
      <template v-if="accrual.isHoliday">
        · Каникулы
      </template>
    </div>
    <div
      v-if="accrual.adjustment === 'manual'"
      class="small text-secondary"
    >
      Ручная корректировка
    </div>
    <div
      class="d-flex flex-wrap align-items-baseline gap-1 small"
      :class="paymentStatus.color"
    >
      <span>
        {{ paymentStatus.label }}
      </span>
      <span
        v-if="paymentStatus.amount !== null"
        class="text-nowrap"
      >
        <TableMoney :amount="paymentStatus.amount" />
        руб.
      </span>
    </div>
    <ContractAccrualDueDate v-if="showDueDate"
                            :accrual="accrual" />
    <template
      v-if="$slots.actions"
      #actions
    >
      <slot name="actions">
      </slot>
    </template>
  </DataListItem>
</template>
