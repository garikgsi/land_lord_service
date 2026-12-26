<script setup lang="ts">
import { computed, ref } from 'vue';
import Badge from '../components/ui/Badge.vue';
import { useServiceSettingsStore } from '../store/serviceSettings';
import { useAuthStore } from '../store/auth';
import ContractAccruals from '../components/ContractAccruals.vue';
import ContractInterventionsTable from '../components/ContractInterventionsTable.vue';
import DashboardWidget from '../components/DashboardWidget.vue';
import DashboardMeterVerifications from '../components/DashboardMeterVerifications.vue';
import DashboardReportSummary from '../components/DashboardReportSummary.vue';
import ObjectTaxes from '../components/ObjectTaxes.vue';
import {
  IconBuildingEstate,
  IconCalendarMonth,
  IconCreditCard,
  IconFileText,
  IconGauge,
} from '@tabler/icons-vue';

const auth = useAuthStore();
const settings = useServiceSettingsStore();
const canViewAccrualDashboard = computed(
  () =>
    auth.isSuperAdmin ||
    (auth.user?.roles.some((role) => role === 'ROLE_ACCOUNTANT' || role === 'ROLE_DIRECTOR') ?? false),
);
const canViewMeterVerifications = computed(
  () => auth.isAdmin || (auth.user?.roles.includes('ROLE_TECHNICIAN') ?? false),
);
const showPlaceholders = computed(
  () => !auth.canViewLegalDashboard && !canViewMeterVerifications.value,
);
const debtFilters = ref('');
const accrualFilters = ref('');
const objectTaxFilters = ref('unpaidOrUnaccrued=1');
const contractFilters = ref('');
const meterVerificationFilters = ref('');
const accrualReportTitle = 'Отчет по долгам';
const accrualHiddenColumns = ['contract', 'objectName'] as const;
const description = computed(() =>
  settings.meterReadingsEnabled
    ? 'Договоры, показания и платежи по вашим объектам.'
    : 'Договоры и платежи по вашим объектам.',
);
const upcomingDescription = computed(() =>
  settings.meterReadingsEnabled
    ? 'Здесь появятся сроки договоров и передачи показаний.'
    : 'Здесь появятся сроки договоров и поверок.',
);
const summaryCards = [
  {
    title: 'Договоры аренды',
    description: 'Реестр по объектам',
    icon: IconFileText,
    path: '/contracts',
  },
  {
    title: 'Сроки договоров',
    description: 'Продление и повышение платы',
    icon: IconCalendarMonth,
    path: '/calendar',
  },
  {
    title: 'Показания',
    description: 'Учёт потребления ресурсов',
    icon: IconGauge,
    path: '/meters',
  },
  {
    title: 'Арендная плата',
    description: 'Начисления и поступления',
    icon: IconCreditCard,
    path: '/payments',
  },
];
const summaries = computed(() =>
  summaryCards.filter(({ path }) => settings.meterReadingsEnabled || path !== '/meters'),
);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        Dashboard
      </h1>
      <p>
        {{ description }}
      </p>
    </div>
  </div>

  <DashboardWidget
    v-if="canViewAccrualDashboard"
    name="debt-report"
    :title="accrualReportTitle"
    description="Сведения об оплате по созданным начислениям с возможностью внести оплату и выгрузить отчет в Excel."
    class="mb-3"
  >
    <template #summary>
      <DashboardReportSummary
        name="debt-report"
        :filters="debtFilters"
      />
    </template>
    <ContractAccruals
      debt-report
      mobile-list
      emit-summary-filters
      :caption="accrualReportTitle"
      :initial-hidden-columns="accrualHiddenColumns"
      @summary-filters-change="debtFilters = $event"
    />
  </DashboardWidget>

  <DashboardWidget
    v-if="canViewAccrualDashboard"
    name="accrual-report"
    title="Отчет по начислениям"
    description="Сведения о действующих услугах и созданных начислениях с возможностью начислить аренду и коммуналку."
    class="mb-3"
  >
    <template #summary>
      <DashboardReportSummary
        name="accrual-report"
        :filters="accrualFilters"
      />
    </template>
    <ContractAccruals
      accrual-report
      mobile-list
      emit-summary-filters
      @summary-filters-change="accrualFilters = $event"
    />
  </DashboardWidget>

  <DashboardWidget
    v-if="canViewAccrualDashboard"
    name="object-tax-accruals"
    title="Имущественные начисления"
    description="Начисления, оплаты и задолженность по объектам."
    class="mb-3"
  >
    <template #summary>
      <DashboardReportSummary
        name="object-tax-accruals"
        :filters="objectTaxFilters"
      />
    </template>
    <ObjectTaxes
      dashboard
      @summary-filters-change="objectTaxFilters = $event"
    />
  </DashboardWidget>

  <DashboardWidget
    v-if="canViewMeterVerifications"
    name="meter-verifications"
    title="Поверки счётчиков"
    description="Сроки поверки приборов на объектах и в помещениях."
    class="mb-3"
  >
    <template #summary>
      <DashboardReportSummary
        name="meter-verifications"
        :filters="meterVerificationFilters"
      />
    </template>
    <DashboardMeterVerifications @summary-filters-change="meterVerificationFilters = $event" />
  </DashboardWidget>

  <div
    v-if="showPlaceholders"
    class="summary-grid"
  >
    <RouterLink
      v-for="summary in summaries"
      :key="summary.path"
      :to="summary.path"
      class="card summary-card"
    >
      <div class="summary-card-heading">
        <span>
          {{ summary.title }}
        </span>
        <span class="summary-icon">
          <component
            :is="summary.icon"
            :size="22"
            stroke="1.6"
          />
        </span>
      </div>
      <div class="summary-value">
        Нет данных
      </div>
      <div class="text-secondary">
        {{ summary.description }}
      </div>
    </RouterLink>
  </div>

  <div
    v-if="showPlaceholders"
    class="overview-grid"
  >
    <section class="card overview-properties">
      <div class="card-header">
        <h2 class="card-title">
          Ваши объекты
        </h2>
        <RouterLink
          to="/objects"
          class="subtle-link"
        >
          Все объекты
        </RouterLink>
      </div>
      <div
        class="property-placeholder"
        aria-hidden="true"
      >
        <div class="building building-small">
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
        </div>
        <div class="building building-tall">
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
        </div>
        <div class="building building-wide">
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
          <i>
          </i>
        </div>
      </div>
      <div class="empty-description">
        <h3>
          Здесь будут ваши объекты
        </h3>
        <p>
          Здания, помещения и коммуникации
          <br class="d-none d-sm-inline" />
          в единой структуре недвижимости.
        </p>
        <RouterLink
          to="/objects"
          class="btn btn-primary"
        >
          <IconBuildingEstate :size="19" />
          Перейти к объектам
        </RouterLink>
      </div>
    </section>
    <section class="card upcoming-card">
      <div class="card-header">
        <h2 class="card-title">
          Ближайшие события
        </h2>
        <Badge color="secondary">
          Календарь
        </Badge>
      </div>
      <div class="upcoming-body">
        <div class="empty-icon-circle">
          <IconCalendarMonth
            :size="30"
            stroke="1.4"
          />
        </div>
        <h3>
          Событий пока нет
        </h3>
        <p>
          {{ upcomingDescription }}
        </p>
        <RouterLink
          to="/calendar"
          class="subtle-link"
        >
          Открыть календарь
        </RouterLink>
      </div>
      <div class="upcoming-footer">
        <IconCalendarMonth
          :size="18"
          stroke="1.5"
        />
        <span>
          Важные даты в одном месте
        </span>
      </div>
    </section>
  </div>

  <DashboardWidget
    name="contracts"
    title="Договоры"
    description="Сведения о договорах, которые нужно продлить или изменить. Доступны быстрая индексация, расторжение, изменение договора и выгрузка отчета в Excel."
    class="contract-interventions"
  >
    <template #summary>
      <DashboardReportSummary
        name="contracts"
        :filters="contractFilters"
      />
    </template>
    <ContractInterventionsTable @summary-filters-change="contractFilters = $event" />
  </DashboardWidget>
</template>
