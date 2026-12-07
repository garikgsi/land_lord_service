<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import {
  IconAlertTriangle,
  IconCalendarRepeat,
  IconChartBar,
  IconTrendingUp,
} from '@tabler/icons-vue';
import { computed, ref, watch, type Component } from 'vue';
import DashboardMiniChart from './ui/DashboardMiniChart.vue';
import DashboardCardHeading from './DashboardCardHeading.vue';
import DashboardDebtCards from './DashboardDebtCards.vue';
import DashboardAccrualCards from './DashboardAccrualCards.vue';
import useApi from '../use/api';
import type { DashboardMiniChartData } from '../types/components/ui/DashboardMiniChart';
import type {
  DashboardAccrualSummary,
  DashboardContractSummary,
  DashboardDebtSummary,
  DashboardReportData,
} from '../types/models/DashboardReportSummary';
import type { DashboardWidgetName } from '../types/models/UserPreferences';

interface Metric {
  title: string;
  icon: Component;
  accent?: 'green' | 'red';
  period: string;
  value?: string;
  detail?: string;
  chart?: DashboardMiniChartData;
}

const props = defineProps<{ name: DashboardWidgetName; filters: string }>();
const { api, errorText } = useApi();
const data = ref<DashboardReportData>();
const error = ref('');
const attempt = ref(0);
const count = new Intl.NumberFormat('ru-RU');
const date = new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'short', timeZone: 'UTC' });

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
    } else {
      result = { name, values: await api<DashboardContractSummary>('/api/contracts/interventions/summary' + query, request) };
    }

    if (!controller.signal.aborted) data.value = result;
  } catch (e) {
    if (!controller.signal.aborted) error.value = errorText(e);
  }
}, { immediate: true });

function interval(start: string, end: string) {
  return date.formatRange(new Date(start), new Date(end));
}

function contractCards(summary: DashboardContractSummary): Metric[] {
  function nextDate(value: string | null) {
    return value ? 'Ближайшая дата · ' + date.format(new Date(value)) : 'Нет запланированных';
  }

  const upcomingPeriod = 'Ближайшие 45 дней';
  const overdue = summary.overdue.expiry + summary.overdue.indexation;
  const weeks = summary.weeks.map((week) => interval(week.start, week.end));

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

const cards = computed(() => data.value?.name === 'contracts' ? contractCards(data.value.values) : []);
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
              <div class="text-secondary small text-end">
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
                v-if="card.chart?.type === 'bar'"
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
}

.dashboard-metric-dot {
  display: inline-block;
  width: .42rem;
  height: .42rem;
  margin-inline-end: .15rem;
  border-radius: 50%;
}
</style>
