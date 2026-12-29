<script setup lang="ts">
import { IconBolt, IconClipboardList, IconFileInvoice, IconUsers } from '@tabler/icons-vue';
import { computed } from 'vue';
import { formatDashboardMoney } from '../use/dashboardMoney';
import { dashboardMoneyPieSeries } from '../use/dashboardPie';
import { compareDecimal } from '../use/decimal';
import DashboardMiniChart from './ui/DashboardMiniChart.vue';
import DashboardCardHeading from './DashboardCardHeading.vue';
import DashboardMonthChange from './DashboardMonthChange.vue';
import DashboardProgressBreakdown from './DashboardProgressBreakdown.vue';
import { colorPalette, defaultEntityColor } from '../store/colors';
import type { DashboardMiniChartData } from '../types/components/ui/DashboardMiniChart';
import type { DashboardAccrualSummary } from '../types/models/DashboardReportSummary';

const props = defineProps<{ summary: DashboardAccrualSummary }>();
const count = new Intl.NumberFormat('ru-RU');
const month = new Intl.DateTimeFormat('ru-RU', { month: 'long', year: 'numeric', timeZone: 'UTC' });
const tenantColors = colorPalette.filter(({ name }) => name !== 'white' && name !== 'dark');

const period = computed(() => month.format(new Date(props.summary.periodMonth)));
const hasDiscount = computed(() => compareDecimal(props.summary.difference, '0') !== 0);
const discountTone = computed(() => hasDiscount.value ? 'red' : 'green');
const discountAccent = computed(() => hasDiscount.value ? 'red' : undefined);
const discountLabel = computed(() => hasDiscount.value
  ? formatDashboardMoney(props.summary.difference, true)
  : 'Скидок нет');
const missing = computed(() => props.summary.depositMissing + props.summary.rentMissing + props.summary.utilityMissing);
const missingTone = computed(() => missing.value > 0 ? 'red' : 'green');
const missingParts = computed(() => [
  ...(props.summary.depositMissing > 0
    ? [{ label: 'Обеспечительный платеж', color: 'blue', quantity: props.summary.depositMissing }]
    : []),
  { label: 'Аренда', color: missingTone.value, quantity: props.summary.rentMissing },
  { label: 'Коммуналка', color: missing.value > 0 ? 'orange' : 'green', quantity: props.summary.utilityMissing },
].map(({ label, color, quantity }) => ({
  label,
  color,
  value: count.format(quantity),
  share: missing.value > 0 ? 100 * quantity / missing.value : 0,
})));
const tenantPie = computed<DashboardMiniChartData>(() => ({
  type: 'pie',
  series: dashboardMoneyPieSeries(props.summary.tenantAccruals, (_, index) =>
    tenantColors[index % tenantColors.length]?.value ?? defaultEntityColor,
  ),
}));
</script>

<template>
  <div class="row row-cards g-2 dashboard-accrual-cards">
    <div class="col-12 col-sm-6 col-xl-3">
      <section class="card card-sm h-100">
        <div class="card-body">
          <DashboardCardHeading
            :icon="IconFileInvoice"
            title="Начислено за аренду"
          />
          <div class="text-secondary small text-end">
            {{ period }}
          </div>
          <div class="d-inline-flex mw-100 align-self-start flex-wrap align-items-baseline column-gap-2 mb-1">
            <div class="h1 dashboard-accrual-amount mb-0">
              {{ formatDashboardMoney(summary.rent) }}
            </div>
            <DashboardMonthChange
              :change-percent="summary.rentChangePercent"
              :previous-amount="summary.previousRent"
            />
          </div>
        </div>
      </section>
    </div>

    <div class="col-12 col-sm-6 col-xl-3">
      <section
        class="card card-sm h-100"
        :data-dashboard-accent="discountAccent"
      >
        <div class="card-body">
          <DashboardCardHeading
            :icon="IconBolt"
            title="Скидки"
            :icon-color="discountTone"
          />
          <div class="text-secondary small text-end">
            {{ period }}
          </div>
          <div class="h1 dashboard-accrual-amount mb-1">
            {{ discountLabel }}
          </div>
          <div class="small text-secondary">
            По договорам аренды
          </div>
        </div>
      </section>
    </div>

    <div class="col-12 col-sm-6 col-xl-3">
      <section
        class="card card-sm h-100"
        :data-dashboard-accent="missingTone"
      >
        <div class="card-body">
          <DashboardCardHeading
            :icon="IconClipboardList"
            title="Не начислено"
            :icon-color="missingTone"
          />
          <div class="text-secondary small text-end">
            {{ period }}
          </div>
          <div
            class="h1 dashboard-accrual-amount mt-2 mb-2"
            :class="'text-' + missingTone"
          >
            {{ count.format(missing) }}
          </div>
          <DashboardProgressBreakdown :parts="missingParts" />
        </div>
      </section>
    </div>

    <div class="col-12 col-sm-6 col-xl-3">
      <section class="card card-sm h-100">
        <div class="card-body">
          <DashboardCardHeading
            :icon="IconUsers"
            title="Топ арендаторов"
          />
          <div class="text-secondary small text-end">
            {{ period }}
          </div>
          <DashboardMiniChart
            v-if="summary.tenantAccruals.length"
            class="mt-1"
            :chart="tenantPie"
          />
          <div
            v-else
            class="text-secondary small mt-3"
          >
            Начислений за период нет
          </div>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped>
.dashboard-accrual-cards .card {
  min-height: 12rem;
}

.dashboard-accrual-amount {
  overflow-wrap: anywhere;
  font-variant-numeric: tabular-nums;
}
</style>
