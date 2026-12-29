<script setup lang="ts">
import { formatDate } from '../use/dateFormat';
import { formatBillingPeriod } from '../use/billingPeriodFormat';
import ReportNotice from '../components/ui/ReportNotice.vue';
import {
  IconAlertTriangle,
  IconCalendarRepeat,
  IconChartBar,
  IconGauge,
  IconTrendingUp,
} from '@tabler/icons-vue';
import { computed, onBeforeUnmount, onMounted, ref, watch, type Component } from 'vue';
import useEvent from '../use/event';
import DashboardMiniChart from './ui/DashboardMiniChart.vue';
import IconFaucet from './ui/IconFaucet.vue';
import DashboardCardHeading from './DashboardCardHeading.vue';
import DashboardDebtCards from './DashboardDebtCards.vue';
import DashboardAccrualCards from './DashboardAccrualCards.vue';
import DashboardObjectTaxCards from './DashboardObjectTaxCards.vue';
import useApi from '../use/api';
import type { DashboardMiniChartData } from '../types/components/ui/DashboardMiniChart';
import type {
  DashboardAccrualSummary,
  DashboardContractSummary,
  DashboardDebtSummary,
  DashboardMeterVerificationSummary,
  DashboardObjectTaxSummary,
  DashboardReportData,
} from '../types/models/DashboardReportSummary';

interface Metric {
  title: string;
  icon: Component;
  accent?: 'green' | 'red';
  period?: string;
  value?: string;
  detail?: string;
  chart?: DashboardMiniChartData;
}

const props = defineProps<{ name: DashboardReportData['name']; filters: string }>();
const { api, errorText } = useApi();
const data = ref<DashboardReportData>();
const error = ref('');
const attempt = ref(0);
const count = new Intl.NumberFormat('ru-RU');
const shortMonth = new Intl.DateTimeFormat('ru-RU', { month: 'short', timeZone: 'UTC' });
const utilityColors = ['blue', 'teal', 'indigo', 'orange', 'purple', 'cyan', 'pink', 'lime'] as const;

const events = useEvent();

function refreshAccrualSummary() {
  if (props.name === 'debt-report' || props.name === 'accrual-report') attempt.value++;
}

onMounted(() => events.on('contract-accruals-changed', refreshAccrualSummary));
onBeforeUnmount(() => events.off('contract-accruals-changed', refreshAccrualSummary));

watch(() => [props.name, props.filters, attempt.value] as const, async ([name, filters], _, onCleanup) => {
  const controller = new AbortController();
  const query = filters ? '?' + filters : '';
  const request = { signal: controller.signal };

  onCleanup(() => controller.abort());
  data.value = undefined;
  error.value = '';

  try {
    let result: DashboardReportData;

    if (name === 'debt-report') {
      result = { name, values: await api<DashboardDebtSummary>('/api/accruals/debt-summary' + query, request) };
    } else if (name === 'accrual-report') {
      result = { name, values: await api<DashboardAccrualSummary>('/api/accruals/report/summary' + query, request) };
    } else if (name === 'object-tax-accruals') {
      result = { name, values: await api<DashboardObjectTaxSummary>('/api/object-tax-accruals/summary' + query, request) };
    } else if (name === 'meter-verifications') {
      result = { name, values: await api<DashboardMeterVerificationSummary>('/api/meters/verification-deadlines/summary' + query, request) };
    } else {
      result = { name, values: await api<DashboardContractSummary>('/api/contracts/interventions/summary' + query, request) };
    }

    if (!controller.signal.aborted) data.value = result;
  } catch (e) {
    if (!controller.signal.aborted) error.value = errorText(e);
  }
}, { immediate: true });

function contractCards(summary: DashboardContractSummary): Metric[] {
  function nextDate(value: string | null) {
    return value ? 'Ближайшая дата · ' + formatDate(value) : 'Нет запланированных';
  }

  const upcomingPeriod = 'Ближайшие 45 дней';
  const overdue = summary.overdue.expiry + summary.overdue.indexation;
  const weeks = summary.weeks.map(({ start, end }) =>
    start === end ? formatDate(start) : formatDate(start) + ' — ' + formatDate(end),
  );

  return [
    {
      title: 'К продлению',
      period: upcomingPeriod,
      icon: IconCalendarRepeat,
      accent: summary.upcoming.expiry === 0 ? 'green' : undefined,
      value: count.format(summary.upcoming.expiry),
      detail: nextDate(summary.next.expiry),
    },
    {
      title: 'К индексации',
      period: upcomingPeriod,
      icon: IconTrendingUp,
      accent: summary.upcoming.indexation === 0 ? 'green' : undefined,
      value: count.format(summary.upcoming.indexation),
      detail: nextDate(summary.next.indexation),
    },
    {
      title: 'Просроченные действия',
      period: 'На текущий момент',
      icon: IconAlertTriangle,
      accent: overdue > 0 ? 'red' : 'green',
      value: count.format(overdue),
      detail: 'Продления ' + count.format(summary.overdue.expiry) + ' · Индексации ' + count.format(summary.overdue.indexation),
    },
    {
      title: 'Календарь действий',
      period: upcomingPeriod,
      icon: IconChartBar,
      chart: {
        type: 'bar',
        labels: weeks,
        series: [
          { name: 'Продления', color: 'blue', data: summary.weeks.map((week) => week.expiry) },
          { name: 'Индексации', color: 'indigo', data: summary.weeks.map((week) => week.indexation) },
        ],
      },
    },
  ];
}

function meterVerificationCards(summary: DashboardMeterVerificationSummary): Metric[] {
  const utilities = summary.installedByUtility.map((utility, index) => ({
    ...utility,
    color: utilityColors[index % utilityColors.length],
  }));
  const series = utilities
    .filter(({ monthlyCounts }) => monthlyCounts.some((value) => value > 0))
    .map(({ name, color, monthlyCounts }) => ({ name, color, data: monthlyCounts }));

  return [
    {
      title: 'Установленные счётчики · ' + count.format(summary.installed),
      icon: IconGauge,
      chart: utilities.length ? {
        type: 'pie',
        currency: false,
        showLegend: true,
        series: utilities.map(({ name, count: meters, color }) => ({
          label: name,
          value: meters,
          color: 'var(--tblr-' + color + ')',
        })),
      } : undefined,
      detail: summary.installed === 0 ? 'Установленных счётчиков нет' : undefined,
    },
    {
      title: 'Просроченные поверки',
      icon: IconAlertTriangle,
      accent: summary.overdue > 0 ? 'red' : 'green',
      value: count.format(summary.overdue),
    },
    {
      title: 'Ближайшая поверка',
      icon: IconFaucet,
      value: formatDate(summary.nextDate),
      detail: summary.nextDate === null
        ? 'Предстоящих поверок нет'
        : [summary.nextObjectName, summary.nextUtilityName].join(' · '),
    },
    {
      title: 'Календарь поверок',
      period: 'Ближайшие 6 месяцев',
      icon: IconChartBar,
      chart: {
        type: 'bar',
        labels: summary.months.map(({ month }) => formatBillingPeriod(month)),
        axisLabels: summary.months.map(({ month, count: value }) => ({
          label: shortMonth.format(new Date(month)),
          value,
        })),
        stacked: series.length > 0,
        series: series.length ? series : [
          { name: 'Поверки', color: 'blue', data: summary.months.map(({ count: value }) => value) },
        ],
      },
    },
  ];
}


const cards = computed(() => {
  if (data.value?.name === 'meter-verifications') return meterVerificationCards(data.value.values);

  return data.value?.name === 'contracts' ? contractCards(data.value.values) : [];
});
</script>

<template>
  <div class="dashboard-report-summary px-3 pb-3">
    <ReportNotice
      v-if="error"
      tone="warning"
      :message="error"
      action-label="Повторить"
      @action="attempt++"
    />
    <p
      v-else-if="!data"
      class="text-secondary small mb-0"
      role="status"
    >
      Загружаем показатели…
    </p>
    <DashboardDebtCards
      v-else-if="data.name === 'debt-report'"
      :summary="data.values"
    />
    <DashboardAccrualCards
      v-else-if="data.name === 'accrual-report'"
      :summary="data.values"
    />
    <DashboardObjectTaxCards
      v-else-if="data.name === 'object-tax-accruals'"
      :summary="data.values"
    />
    <template v-else>
      <div class="row row-cards g-2">
        <div
          v-for="card in cards"
          :key="card.title"
          class="col-12 col-sm-6 col-xl-3"
        >
          <section
            class="card card-sm dashboard-metric h-100"
            :data-dashboard-accent="card.accent"
          >
            <div class="card-body d-flex flex-column gap-1">
              <DashboardCardHeading
                :icon="card.icon"
                :title="card.title"
                :icon-color="card.accent"
                class="dashboard-metric-title mb-0"
              />
              <div
                v-if="card.period"
                class="text-secondary small text-end"
              >
                {{ card.period }}
              </div>
              <div
                v-if="card.value !== undefined"
                class="dashboard-metric-value"
              >
                {{ card.value }}
              </div>
              <DashboardMiniChart
                v-if="card.chart"
                :chart="card.chart"
                class="dashboard-metric-chart"
              />
              <div
                v-if="card.chart?.type === 'bar' && (card.chart.stacked || card.chart.series.length > 1)"
                class="dashboard-metric-legend text-secondary"
              >
                <span
                  v-for="series in card.chart.series"
                  :key="series.name"
                >
                  <span
                    class="dashboard-metric-dot"
                    :style="{ backgroundColor: 'var(--tblr-' + series.color + ')' }"
                  >
                  </span>
                  {{ series.name }}
                </span>
              </div>
              <p
                v-if="card.detail"
                class="text-secondary small dashboard-metric-detail mb-0"
              >
                {{ card.detail }}
              </p>
            </div>
          </section>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped>
.dashboard-report-summary {
  min-width: 0;
}

.dashboard-metric {
  min-height: 9rem;
}

.dashboard-metric-title {
  --dashboard-card-heading-font-size: .875rem;
  min-block-size: 2rem;
}

.dashboard-metric-value {
  font-size: clamp(1.2rem, 2vw, 1.55rem);
  line-height: 1.15;
  font-weight: 600;
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
}

.dashboard-metric-chart {
  margin-top: auto;
}

.dashboard-metric-detail,
.dashboard-metric-legend {
  line-height: 1.3;
}

.dashboard-metric-legend {
  display: flex;
  flex-wrap: wrap;
  gap: .125rem .625rem;
  font-size: .75rem;
  overflow-wrap: anywhere;
}

.dashboard-metric-dot {
  display: inline-block;
  width: .42rem;
  height: .42rem;
  margin-inline-end: .15rem;
  border-radius: 50%;
}
</style>
