<script setup lang="ts">
import { computed } from 'vue';
import TableMoney from './TableMoney.vue';

const props = withDefaults(defineProps<{
  amount: string;
  details: string;
  detailsClass?: string;
}>(), { detailsClass: 'text-secondary' });
const detailText = computed(() => ' ' + props.details);
</script>

<template>
  <div>
    <TableMoney :amount="amount" />
  </div>
  <slot name="afterAmount">
  </slot>
  <div
    class="small table-money-details"
    :class="detailsClass"
  >
    <slot name="icon">
    </slot>{{ detailText }}
  </div>
</template>
