<script setup lang="ts">
import { formatDate } from '../use/dateFormat';
import { IconChartBar, IconChartPie, IconGauge, IconReceipt } from '@tabler/icons-vue';
import { computed } from 'vue';
import { formatDashboardMoney } from '../use/dashboardMoney';
import { dashboardMoneyPieSeries } from '../use/dashboardPie';
import { compareDecimal } from '../use/decimal';
import DashboardCardHeading from './DashboardCardHeading.vue';
import DashboardMonthChange from './DashboardMonthChange.vue';
import DashboardProgressBreakdown from './DashboardProgressBreakdown.vue';
import DashboardMiniChart from './ui/DashboardMiniChart.vue';
import { entityColor } from '../store/colors';
import type { DashboardMiniChartData } from '../types/components/ui/DashboardMiniChart';
import type { DashboardDebtSummary } from '../types/models/DashboardReportSummary';

const props = defineProps<{ summary: DashboardDebtSummary }>();
const count = new Intl.NumberFormat('ru-RU');
const percent = new Intl.NumberFormat('ru-RU', { style: 'percent', minimumFractionDigits: 1, maximumFractionDigits: 1 });
const month = new Intl.DateTimeFormat('ru-RU', { month: 'long', year: 'numeric', timeZone: 'UTC' });

const debtPeriod = computed(() => props.summary.periodMonth
  ? month.format(new Date(props.summary.periodMonth))
  : 'За все периоды');
const receiptPeriod = computed(() => month.format(new Date(props.summary.paymentMonth)));
const hasDebt = computed(() => compareDecimal(props.summary.remaining, '0') > 0);
const debtTone = computed(() => hasDebt.value ? 'red' : 'green');
const unpaidUtilityCount = computed(() => props.summary.utilityUnpaid + props.summary.utilityPartial);
const objectDebtAccent = computed(() => props.summary.utilityDebt > 0 ? 'red' : undefined);
const paymentAccent = computed(() => {
  if (hasDebt.value || props.summary.utilityDebt > 0) return 'red';

  return !unpaidUtilityCount.value && compareDecimal(props.summary.paid, props.summary.charged) >= 0 ? 'green' : undefined;
});
const debtLabel = computed(() => hasDebt.value ? formatDashboardMoney(props.summary.remaining) : 'Нет задолженности');
const debtParts = computed(() => {
  const total = Number(props.summary.remaining);

  return [
    { label: 'Аренда', color: 'red', amount: props.summary.rentDue },
    { label: 'Обеспечительные платежи', color: 'blue', amount: props.summary.depositDue },
  ].map(({ label, color, amount }) => ({
    label,
    color,
    value: formatDashboardMoney(amount),
    share: total > 0 ? 100 * (Number(amount) / total) : 0,
  }));
});
const paymentRates = computed(() => {
  const { charged, paid, utilityPaid } = props.summary;
  const totalCharged = Number(charged);
  const utilityTotal = utilityPaid + unpaidUtilityCount.value;

  return [
    { label: 'Аренда', color: 'var(--tblr-blue)', fraction: totalCharged > 0 ? Number(paid) / totalCharged : null },
    { label: 'Коммуналка', color: 'var(--tblr-purple)', fraction: utilityTotal > 0 ? utilityPaid / utilityTotal : null },
  ].map((rate) => ({ ...rate, value: rate.fraction === null ? '—' : percent.format(rate.fraction) }));
});
const gauge = computed<DashboardMiniChartData>(() => ({ type: 'gauge', series: paymentRates.value }));
const payments = computed<DashboardMiniChartData>(() => ({
  type: 'bar',
  currency: true,
  labels: props.summary.days.map(({ date }) => formatDate(date)),
  series: [{ name: 'Оплачено', color: 'blue', data: props.summary.days.map(({ amount }) => Number(amount)) }],
}));
const objectPie = computed<DashboardMiniChartData>(() => ({
  type: 'pie',
  series: dashboardMoneyPieSeries(props.summary.objectDebts, ({ color }) => entityColor(color)),
}));
</script>

<template>
  <div class="row row-cards g-2 dashboard-debt-cards">
    <div class="col-12 col-sm-6 col-xl-3">
      <section
        class="card card-sm h-100"
        :data-dashboard-accent="debtTone"
      >
        <div class="card-body">
          <DashboardCardHeading
            :icon="IconReceipt"
            title="Долги по аренде"
            :icon-color="debtTone"
          />
          <div class="text-secondary small text-end">
            {{ debtPeriod }}
          </div>
          <div class="h1 dashboard-debt-amount mt-2 mb-2">
            {{ debtLabel }}
          </div>
          <DashboardProgressBreakdown :parts="debtParts" />
        </div>
      </section>
    </div>

    <div class="col-12 col-sm-6 col-xl-3">
      <section
        class="card card-sm h-100"
        :data-dashboard-accent="paymentAccent"
      >
        <div class="card-body pb-2">
          <DashboardCardHeading
            :icon="IconGauge"
            title="Процент оплат"
            :icon-color="paymentAccent"
          />
          <div class="text-secondary small text-end">
            {{ debtPeriod }}
          </div>
          <div class="dashboard-debt-gauge">
            <DashboardMiniChart :chart="gauge" />
            <div class="dashboard-debt-gauge-values">
              <div class="text-secondary small">
                Оплачено
              </div>
              <div class="d-flex flex-column align-items-center">
                <strong
                  v-for="rate in paymentRates"
                  :key="rate.label"
                  :style="{ color: rate.color }"
                  :aria-label="rate.label + ' ' + rate.value"
                >
                  {{ rate.value }}
                </strong>
              </div>
            </div>
          </div>
          <div class="d-flex justify-content-center gap-3 flex-wrap small text-secondary">
            <span
              v-for="rate in paymentRates"
              :key="rate.label"
              class="dashboard-debt-legend-label"
            >
              <span
                class="legend-dot"
                :style="{ backgroundColor: rate.color }"
                aria-hidden="true"
              >
              </span>
              {{ rate.label }}
            </span>
          </div>
        </div>
      </section>
    </div>

    <div class="col-12 col-sm-6 col-xl-3">
      <section class="card card-sm h-100">
        <div class="card-body d-flex flex-column">
          <DashboardCardHeading
            :icon="IconChartBar"
            title="Оплата по дням"
          />
          <div class="text-secondary small text-end">
            {{ receiptPeriod }}
          </div>
          <div class="d-inline-flex mw-100 align-self-start flex-wrap align-items-baseline column-gap-2 mb-1">
            <div class="h1 dashboard-debt-amount mb-0">
              {{ formatDashboardMoney(summary.received) }}
            </div>
            <DashboardMonthChange
              :change-percent="summary.receivedChangePercent"
              :previous-amount="summary.previousReceived"
            />
          </div>
          <DashboardMiniChart
            class="mt-auto"
            :chart="payments"
          />
        </div>
      </section>
    </div>

    <div class="col-12 col-sm-6 col-xl-3">
      <section
        class="card card-sm h-100"
        :data-dashboard-accent="objectDebtAccent"
      >
        <div class="card-body">
          <DashboardCardHeading
            :icon="IconChartPie"
            title="Долги по объектам"
            :icon-color="objectDebtAccent"
          />
          <div class="text-secondary small text-end">
            {{ debtPeriod }}
          </div>
          <DashboardMiniChart
            v-if="summary.objectDebts.length"
            class="mt-1"
            :chart="objectPie"
          />
          <div
            v-else
            class="text-secondary small mt-3"
          >
            Денежных долгов нет
          </div>
          <div class="d-flex justify-content-between gap-2 small text-secondary mt-2">
            <span>
              Долг по коммуналке
            </span>
            <strong class="text-body">
              {{ count.format(summary.utilityDebt) }}
            </strong>
          </div>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped>
.dashboard-debt-cards .card {
  min-height: 12rem;
}

.dashboard-debt-amount {
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
}

.dashboard-debt-gauge {
  position: relative;
  height: 104px;
  overflow: hidden;
}

.dashboard-debt-gauge-values {
  position: absolute;
  inset: 58px 0 auto;
  line-height: 1.2;
  text-align: center;
  pointer-events: none;
}

.dashboard-debt-gauge-values strong {
  font-size: .8125rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.dashboard-debt-legend-label {
  display: inline-flex;
  align-items: baseline;
  gap: .375rem;
}

.dashboard-debt-legend-label .legend-dot {
  vertical-align: baseline;
}
</style>
