<script setup lang="ts">
import ReportNotice from './ReportNotice.vue';
import { computed } from 'vue';
import useApexChartView from '../../use/apexChartView';
import { donutChartOptions } from '../../use/donutChart';
import type { DonutChartProps } from '../../types/components/ui/DonutChart';

const props = defineProps<DonutChartProps>();
const options = computed(() => donutChartOptions(props));
const signature = computed(() => JSON.stringify([props.series, props.total, props.totalLabel]));
const description = computed(() =>
  props.series.map((item) => item.label + ': ' + item.valueLabel).join('. '),
);
const { element, loading, error, initialize } = useApexChartView(options, signature);
</script>

<template>
  <div
    class="donut-chart"
    :aria-label="description"
    role="group"
  >
    <p
      v-if="loading"
      class="text-secondary small"
      role="status"
    >
      Загрузка графика…
    </p>
    <ReportNotice
      v-if="error"
      :message="error"
      action-label="Повторить"
      action-title="Повторить загрузку диаграммы"
      @action="initialize"
    />
    <div
      ref="element"
      class="donut-chart-plot"
    >
    </div>
  </div>
</template>

<style scoped>
.donut-chart-plot {
  min-height: 240px;
}
</style>
