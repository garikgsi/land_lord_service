<script setup lang="ts">
import { IconChartBar, IconChartPie, IconGauge, IconReceipt } from '@tabler/icons-vue';
import { computed } from 'vue';
import { formatBillingPeriod } from '../use/billingPeriodFormat';
import { formatRubles } from '../use/moneyFormat';
import type { DashboardObjectTaxSummary } from '../types/models/DashboardReportSummary';
import type { DashboardMiniChartData } from '../types/components/ui/DashboardMiniChart';
import DashboardCardHeading from './DashboardCardHeading.vue';
import DashboardProgressBreakdown from './DashboardProgressBreakdown.vue';
import DashboardMiniChart from './ui/DashboardMiniChart.vue';

const props = defineProps<{ summary: DashboardObjectTaxSummary }>();
const percent = new Intl.NumberFormat('ru-RU', { style: 'percent', maximumFractionDigits: 1 });
const count = new Intl.NumberFormat('ru-RU');
const objectColors = ['blue', 'indigo', 'teal', 'purple', 'azure', 'orange', 'cyan'];
const debtAccent = computed(() => Number(props.summary.overdue) > 0 ? 'red' : undefined);
const bar = computed<DashboardMiniChartData>(() => ({
  type: 'bar',
  currency: true,
  labels: props.summary.months.map(({ month }) => formatBillingPeriod(month)),
  series: [
    { name: 'Начислено', color: 'blue', data: props.summary.months.map(({ accrued }) => Number(accrued)) },
    { name: 'Оплачено', color: 'indigo', data: props.summary.months.map(({ paid }) => Number(paid)) },
  ],
}));
const paidFraction = computed(() => {
  const { accrued, outstanding } = props.summary;
  const total = Number(accrued);

  return total > 0 ? Math.max(0, 1 - Number(outstanding) / total) : null;
});
const paidPercent = computed(() => paidFraction.value === null ? '—' : percent.format(paidFraction.value));
const gauge = computed<DashboardMiniChartData>(() => ({
  type: 'gauge',
  series: [{ label: 'Доля погашения', fraction: paidFraction.value, color: 'var(--tblr-blue)' }],
}));
const balanceParts = computed(() => {
  const { outstanding, overdue, notOverdue } = props.summary;
  const total = Number(outstanding);

  return [
    { label: 'Просрочено', color: 'red', amount: overdue },
    { label: 'До срока', color: 'blue', amount: notOverdue },
  ].map(({ label, color, amount }) => ({
    label,
    color,
    value: formatRubles(amount),
    share: total > 0 ? 100 * Number(amount) / total : 0,
  }));
});
const pie = computed<DashboardMiniChartData>(() => ({
  type: 'pie',
  series: props.summary.objectAccruals.map(({ id, name, amount }, index) => ({
    label: name,
    value: Number(amount),
    color: id === null ? 'var(--tblr-secondary)' : 'var(--tblr-' + objectColors[index % objectColors.length] + ')',
  })),
}));
</script>

<template>
  <div class="row row-cards g-2">
    <div class="col-12 col-sm-6 col-xl-3">
      <section class="card card-sm h-100">
        <div class="card-body d-flex flex-column">
          <DashboardCardHeading
            :icon="IconChartBar"
            title="Начисления и оплаты"
          />
          <div class="h1 mt-2 mb-1 text-break">
            {{ formatRubles(summary.accrued) }}
          </div>
          <template v-if="summary.months.length">
            <DashboardMiniChart
              class="mt-auto"
              :chart="bar"
            />
            <div class="d-flex flex-wrap gap-2 mt-2 small text-secondary">
              <span>
                <span class="legend-dot bg-blue"
                      aria-hidden="true" />
                Начислено
              </span>
              <span>
                <span class="legend-dot bg-indigo"
                      aria-hidden="true" />
                Оплачено
              </span>
            </div>
          </template>
          <p
            v-else
            class="text-secondary small mt-2 mb-0"
          >
            Нет начислений
          </p>
        </div>
      </section>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
      <section class="card card-sm h-100">
        <div class="card-body">
          <DashboardCardHeading
            :icon="IconGauge"
            title="Доля оплаты"
          />
          <div
            v-if="paidFraction !== null"
            class="object-tax-gauge mt-1"
          >
            <DashboardMiniChart :chart="gauge" />
            <strong class="object-tax-gauge-value">
              {{ paidPercent }}
            </strong>
          </div>
          <p class="small text-secondary mt-2 mb-0">
            Оплачено {{ formatRubles(summary.paid) }}
          </p>
        </div>
      </section>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
      <section
        class="card card-sm h-100"
        :data-dashboard-accent="debtAccent"
      >
        <div class="card-body">
          <DashboardCardHeading
            :icon="IconReceipt"
            title="Остаток к оплате"
            :icon-color="debtAccent"
          />
          <div class="h1 mt-2 mb-2 text-break">
            {{ formatRubles(summary.outstanding) }}
          </div>
          <DashboardProgressBreakdown :parts="balanceParts" />
          <p
            v-if="summary.missing !== null"
            class="text-secondary small mt-2 mb-0"
          >
            Не начислено в срок {{ count.format(summary.missing) }}
          </p>
        </div>
      </section>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
      <section class="card card-sm h-100">
        <div class="card-body">
          <DashboardCardHeading
            :icon="IconChartPie"
            title="Начисления по объектам"
          />
          <DashboardMiniChart
            v-if="summary.objectAccruals.length"
            class="mt-2"
            :chart="pie"
          />
          <p
            v-else
            class="text-secondary small mt-2 mb-0"
          >
            Нет начислений за текущие периоды
          </p>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped>
.object-tax-gauge {
  position: relative;
  height: 104px;
  overflow: hidden;
}

.object-tax-gauge-value {
  position: absolute;
  inset: 61px 0 auto;
  text-align: center;
  pointer-events: none;
  font-variant-numeric: tabular-nums;
}
</style>
