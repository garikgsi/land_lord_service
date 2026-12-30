<script setup lang="ts">
import { computed } from 'vue';
import { formatDate } from '../use/dateFormat';
import { compareDecimal } from '../use/decimal';
import type { ContractAccrual } from '../types/models/ContractAccrual';

const props = defineProps<{ accrual: ContractAccrual }>();
const deadlineColor = computed(() => {
  if (props.accrual.utility?.hasDebt || compareDecimal(props.accrual.debtAmount ?? '0', '0') > 0) return 'text-red';

  return props.accrual.paymentDueReached ? 'text-secondary' : 'text-green';
});
</script>

<template>
  <div
    v-if="accrual.paymentDueDate"
    class="small"
    :class="deadlineColor"
  >
    оплата до {{ formatDate(accrual.paymentDueDate) }} г.
  </div>
</template>
