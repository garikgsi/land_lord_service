<script setup lang="ts">
import { computed } from 'vue';
import { formatDashboardMoney } from '../../use/dashboardMoney';
import useApexChartView from '../../use/apexChartView';
import { radialComparisonOptions } from '../../use/radialComparison';
import type { ApexChartOptions } from '../../types/use/ApexChart';
import type { DashboardMiniChartProps } from '../../types/components/ui/DashboardMiniChart';

const props = defineProps<DashboardMiniChartProps>();
const percent = new Intl.NumberFormat('ru-RU', { style: 'percent', minimumFractionDigits: 1, maximumFractionDigits: 1 });
const count = new Intl.NumberFormat('ru-RU');

function formatPieValue(value: number, currency = true) {
  return currency ? formatDashboardMoney(value) : count.format(value);
}

const chartHeight = computed(() => {
  if (props.chart.type === 'gauge') return 156;

  if (props.chart.type === 'pie') return 112;

  return props.chart.labels.length ? 58 : 62;
});

const options = computed<ApexChartOptions>(() => {
  const chart = props.chart;
  const appearance = {
    height: chartHeight.value,
    fontFamily: 'inherit',
    background: 'transparent',
    foreColor: 'var(--tblr-body-color)',
    parentHeightOffset: 0,
    animations: { enabled: false },
    toolbar: { show: false },
    sparkline: { enabled: true },
  };

  if (chart.type === 'gauge') {
    const radial = radialComparisonOptions({ label: '', value: '', series: [] });

    radial.chart = { ...appearance, type: 'radialBar' };
    radial.series = chart.series.map(({ fraction }) => (fraction ?? 0) * 100);
    radial.labels = chart.series.map(({ label }) => label);
    radial.colors = chart.series.map(({ color }) => color);
    radial.legend.show = false;
    radial.tooltip.enabled = false;
    const arc = radial.plotOptions.radialBar;

    arc.startAngle = -103;
    arc.endAngle = 103;
    arc.hollow.size = '62%';
    arc.track.margin = 3;
    arc.dataLabels.show = false;

    return radial;
  }

  if (chart.type === 'pie') {
    return {
      chart: { ...appearance, type: 'pie' },
      series: chart.series.map(({ value }) => value),
      labels: chart.series.map(({ label }) => label),
      colors: chart.series.map(({ color }) => color),
      theme: { tokens: true },
      stroke: { width: 2, colors: ['var(--tblr-card-bg)'] },
      dataLabels: { enabled: false },
      plotOptions: { pie: { expandOnClick: false } },
      legend: { show: false },
      tooltip: {
        shared: false,
        intersect: true,
        fillSeriesColor: false,
        custom: ({ seriesIndex }) => {
          const slice = chart.series[seriesIndex];

          if (!slice) return '';

          const badge = document.createElement('span');

          badge.className = 'badge project-badge project-badge--entity project-badge--wrap';
          badge.style.setProperty('--project-badge-base', slice.color);
          badge.textContent = slice.label + ' · ' + formatPieValue(slice.value, chart.currency);

          return badge;
        },
      },
    };
  }

  return {
    chart: { ...appearance, type: 'bar' },
    series: chart.series.map(({ name, data }) => ({ name, data })),
    colors: chart.series.map(({ color }) => 'var(--tblr-' + color + ')'),
    theme: { tokens: true },
    stroke: { width: 0, curve: 'straight' },
    dataLabels: { enabled: false },
    xaxis: { categories: chart.labels },
    yaxis: { min: 0 },
    plotOptions: { bar: { columnWidth: '72%', borderRadius: chart.currency ? 0 : 2 } },
    tooltip: { y: { formatter: (value: number) => chart.currency ? formatDashboardMoney(value) : value.toLocaleString('ru-RU') } },
  };
});

const description = computed(() => {
  const chart = props.chart;

  if (chart.type === 'gauge') {
    return chart.series.map(({ label, fraction }) => label + ' ' + (fraction === null ? '—' : percent.format(fraction))).join('. ');
  }

  if (chart.type === 'pie') {
    return chart.series.map(({ label, value }) => label + ' ' + formatPieValue(value, chart.currency)).join('. ');
  }

  return chart.labels.map((label, index) =>
    [label, ...chart.series.map(({ name, data }) => name + ' ' + (chart.currency
      ? formatDashboardMoney(data[index] ?? 0)
      : (data[index] ?? 0).toLocaleString('ru-RU')))].join(', '),
  ).join('. ');
});
const pieLegend = computed(() => {
  const chart = props.chart;

  if (chart.type !== 'pie' || !chart.showLegend) return [];

  return chart.series.map(({ label, value, color }) => ({
    label,
    value: formatPieValue(value, chart.currency),
    color,
  }));
});

const labelledAxis = computed(() => props.chart.type === 'bar' && !!props.chart.axisLabels?.length);
const barAxis = computed(() => {
  const chart = props.chart;

  if (chart.type !== 'bar') return [];

  const values = chart.series.length === 1 ? chart.series[0].data : [];

  return chart.labels.map((title, index) => ({
    title,
    label: chart.axisLabels?.[index],
    value: values[index] === undefined ? undefined : count.format(values[index]),
  }));
});
const signature = computed(() => JSON.stringify(props.chart));
const { element, error } = useApexChartView(options, signature);
</script>

<template>
  <div
    class="dashboard-mini-chart"
    :class="{ 'dashboard-mini-chart-pie': chart.type === 'pie' }"
  >
    <div
      ref="element"
      role="img"
      :aria-label="description"
      :style="{ minHeight: chartHeight + 'px' }"
    >
    </div>
    <div
      v-if="barAxis.length && !error"
      class="dashboard-mini-chart-axis"
      :class="{ 'dashboard-mini-chart-axis-labelled': labelledAxis }"
      aria-hidden="true"
    >
      <span
        v-for="category in barAxis"
        :key="category.title"
        class="dashboard-mini-chart-axis-marker"
        :title="category.title"
      >
        <template v-if="category.label">
          <span>
            {{ category.label }}
          </span>
          <strong>
            {{ category.value }}
          </strong>
        </template>
      </span>
    </div>
    <ul
      v-if="pieLegend.length"
      class="list-unstyled d-flex flex-wrap gap-2 mt-2 mb-0 small"
    >
      <li
        v-for="slice in pieLegend"
        :key="slice.label"
      >
        <span
          class="dashboard-mini-chart-legend-dot"
          :style="{ backgroundColor: slice.color }"
          aria-hidden="true"
        />
        {{ slice.label }} · {{ slice.value }}
      </li>
    </ul>
    <small
      v-if="error"
      class="text-secondary"
    >
      {{ error }}
    </small>
  </div>
</template>

<style scoped>
.dashboard-mini-chart {
  min-width: 0;
}

.dashboard-mini-chart-axis {
  display: flex;
  height: 2px;
  margin-top: 2px;
}

.dashboard-mini-chart-axis-marker {
  flex: 1 1 0;
  position: relative;
}

.dashboard-mini-chart-axis-marker::before {
  position: absolute;
  inset: 0 1.5px auto;
  height: 2px;
  border-radius: 1px;
  background-color: var(--tblr-green);
  content: '';
}

.dashboard-mini-chart-axis-labelled {
  height: auto;
}

.dashboard-mini-chart-axis-labelled .dashboard-mini-chart-axis-marker {
  display: flex;
  flex-direction: column;
  min-width: 0;
  padding-top: .25rem;
  font-size: .6875rem;
  text-align: center;
}

.dashboard-mini-chart-legend-dot {
  display: inline-block;
  width: .5rem;
  height: .5rem;
  border-radius: 50%;
}

.dashboard-mini-chart-pie :deep(.apexcharts-tooltip) {
  max-width: 13rem;
  padding: 0 !important;
  border: 0;
  background: transparent !important;
}
</style>
