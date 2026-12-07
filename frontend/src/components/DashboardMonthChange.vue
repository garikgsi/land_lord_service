<script setup lang="ts">
import { computed } from 'vue';
import { formatDashboardMoney } from '../use/dashboardMoney';

const props = defineProps<{
  changePercent: string | null;
  previousAmount: `${number}`;
}>();

const percents = new Intl.NumberFormat('ru-RU', {
  style: 'percent', maximumFractionDigits: 1, signDisplay: 'always',
});
const ratio = computed(() => Number(props.changePercent ?? '0') / 100);
const label = computed(() => ratio.value === 0 ? '+0%' : percents.format(ratio.value));
const color = computed(() => ratio.value < 0 ? 'text-red' : 'text-green');
</script>

<template>
  <strong
    class="dashboard-month-change text-nowrap ms-auto"
    :class="color"
    :title="'В предыдущем месяце ' + formatDashboardMoney(previousAmount)"
    :aria-label="'К прошлому месяцу ' + label"
  >
    {{ label }}
  </strong>
</template>

<style scoped>
.dashboard-month-change {
  font-size: .75rem;
}
</style>
