<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import useApexChartView from '../use/apexChartView';
import useApi from '../use/api';
import type { RentalObjectOverviewProps } from '../types/components/RentalObjectOverview';
import type { RentalObjectFinancePeriod } from '../types/api/RentalObjectFinances';
import type { ApexGroupedBarOptions } from '../types/use/ApexChart';

const props = defineProps<RentalObjectOverviewProps>();
const { api, errorText } = useApi();
const periods = ref<RentalObjectFinancePeriod[]>([]);
const loading = ref(true);
const error = ref('');
let controller: AbortController | undefined;

const month = new Intl.DateTimeFormat('ru-RU', { month: 'long', timeZone: 'UTC' });
const currency = new Intl.NumberFormat('ru-RU', { style: 'currency', currency: 'RUB' });
const axisAmount = new Intl.NumberFormat('ru-RU', { notation: 'compact', maximumFractionDigits: 1 });
const labels = computed(() => periods.value.map(({ periodMonth }) =>
  month.format(new Date(periodMonth)) + ' ' + periodMonth.slice(0, 4),
));
const options = computed<ApexGroupedBarOptions>(() => ({
  chart: {
    type: 'bar',
    stacked: false,
    height: 290,
    fontFamily: 'inherit',
    background: 'transparent',
    foreColor: 'var(--tblr-body-color)',
    parentHeightOffset: 0,
    animations: { enabled: false },
    toolbar: { show: false },
  },
  series: [
    { name: 'Начислено', data: periods.value.map(({ accrued }) => Number(accrued)) },
    { name: 'Оплачено', data: periods.value.map(({ paid }) => Number(paid)) },
  ],
  colors: ['var(--tblr-blue)', 'var(--tblr-red)'],
  theme: { tokens: true },
  plotOptions: { bar: { horizontal: false, columnWidth: '66%', borderRadius: 2 } },
  grid: { borderColor: 'var(--tblr-border-color)' },
  stroke: { width: 0 },
  dataLabels: { enabled: false },
  xaxis: { categories: labels.value, labels: { rotate: -55, rotateAlways: true, hideOverlappingLabels: false, trim: false } },
  yaxis: { min: 0, labels: { formatter: (value) => axisAmount.format(value) + ' ₽' } },
  legend: { position: 'bottom', horizontalAlign: 'left' },
  tooltip: {
    shared: true,
    intersect: false,
    y: {
      formatter: (value, { dataPointIndex, seriesIndex }) => {
        const period = periods.value[dataPointIndex];
        const exact = seriesIndex === 0 ? period?.accrued : period?.paid;

        return currency.format(exact ?? value);
      },
    },
  },
}));
const signature = computed(() => JSON.stringify(periods.value));
const { element, error: chartError, initialize } = useApexChartView(options, signature);

async function reload() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<{ periods: RentalObjectFinancePeriod[] }>(
      '/api/objects/' + props.objectId + '/finances',
      { signal: current.signal },
    );

    if (!current.signal.aborted) periods.value = result.periods;
  } catch (cause) {
    if (!current.signal.aborted) error.value = errorText(cause);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

onMounted(reload);
onBeforeUnmount(() => controller?.abort());
defineExpose({ reload });
</script>

<template>
  <section
    class="rental-object-finances"
    aria-label="Начисления и оплаты"
    :aria-busy="loading"
  >
    <h2 class="card-title">
      Начисления и оплаты
    </h2>
    <p
      v-if="loading && !periods.length"
      class="text-secondary small"
      role="status"
    >
      Загрузка начислений и оплат…
    </p>
    <div
      v-if="error"
      class="alert alert-danger"
      role="alert"
    >
      {{ error }}
      <button
        type="button"
        class="btn btn-sm ms-2"
        @click="reload"
      >
        Повторить
      </button>
    </div>
    <div
      v-if="chartError"
      class="text-danger small"
      role="alert"
    >
      {{ chartError }}
      <button
        type="button"
        class="btn btn-sm ms-2"
        @click="initialize"
      >
        Повторить
      </button>
    </div>
    <div class="object-finance-chart-scroll">
      <div
        ref="element"
        class="object-finance-chart"
      >
      </div>
    </div>
  </section>
</template>

<style scoped>
.rental-object-finances {
  min-width: 0;
}
.object-finance-chart-scroll {
  overflow-x: auto;
  overflow-y: hidden;
}
.object-finance-chart {
  min-width: 39rem;
  min-height: 290px;
}
</style>
