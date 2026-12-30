<script setup lang="ts">
import { formatDate, formatDateTime } from '../use/dateFormat';
import { formatMoney, formatRubles } from '../use/moneyFormat';
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import { contractPaymentOrderLabels, contractPaymentPeriodLabels, contractUtilityPaymentLabels } from '../store/contracts';
import type { ContractUtilityPayment } from '../types/models/Contract';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import DataTable from './ui/DataTable.vue';
import useApi from '../use/api';
import type { ContractHistory } from '../types/models/ContractHistory';
import type { ContractHistoryProps, ContractHistoryRow } from '../types/components/ContractHistory';
import type { RegistryList } from '../types/api/Registry';
import type { TableColumn } from '../types/components/ui/DataTable';

const props = defineProps<ContractHistoryProps>();
const { api, errorText } = useApi();
const entries = ref<ContractHistory[]>([]);
const page = ref(1);
const preferenceName = 'contract-history';
const { listQuery } = useServerTablePreferences(preferenceName, () => void load(1), { paginated: true });
const total = ref(0);
const loading = ref(false);
const error = ref('');
const titles = {
  created: 'Создание договора',
  amendment: 'Изменение договора',
  termination: 'Расторжение договора',
  indexation: 'Индексация договора',
  accrual_created: 'Создание начисления за период',
  accrual_recalculated: 'Перерасчёт аренды за период',
  accrual_corrected: 'Ручная корректировка начисления',
  accrual_deleted: 'Удаление начисления',
  utility_accrual_deleted: 'Удаление начисления коммуналки',
  deposit_recalculated: 'Перерасчёт обеспечительного платежа',
  discount_applied: 'Установка скидки за период',
  holiday_granted: 'Предоставление каникул на период',
  payment_recorded: 'Внесение оплаты за период',
  payment_cancelled: 'Аннулирование оплаты за период',
  accrual_restored: 'Восстановление полной суммы начисления',
  deposit_charged: 'Начисление обеспечительного платежа',
  deposit_received: 'Внесение обеспечительного платежа',
  wallet_credited: 'Автоматическая оплата из кошелька',
  wallet_credit_cancelled: 'Отмена оплаты из кошелька',
  deposit_credited: 'Зачёт обеспечительного платежа',
  deposit_receipt_cancelled: 'Аннулирование оплаты обеспечения',
  deposit_credit_cancelled: 'Отмена зачёта обеспечения',
  utility_accrual_created: 'Начисление коммуналки',
  utility_partial_payment: 'Частичная оплата коммуналки',
  utility_full_payment: 'Полная оплата коммуналки',
  utility_accrual_cancelled: 'Отмена начисления коммуналки',
};
const period = new Intl.DateTimeFormat('ru-RU', {
  month: 'long',
  year: 'numeric',
  timeZone: 'UTC',
});
const percent = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 6 });
const columns = computed<TableColumn<ContractHistoryRow>[]>(() => [
  { key: 'title', label: 'Событие' },
  { key: 'dateLabel', label: 'Дата' },
  { key: 'actor', label: 'Изменил' },
  ...(entries.value.some((entry) => entry.type !== 'created')
    ? [{ key: 'changes' as const, label: 'Изменения', sortable: false }]
    : []),
]);
const labels = {
  contractNum: 'Номер',
  square: 'Площадь помещения, м²',
  contractDate: 'Начало аренды',
  expiryDate: 'Окончание аренды',
  monthlyPayment: 'Платёж за период, ₽',
  paymentOrder: 'Порядок оплаты',
  paymentPeriod: 'Периодичность',
  paymentDueDay: 'Оплатить до',
  utilityPayment: 'Оплата коммуналки',
  securityPayment: 'Обеспечительный платёж, ₽',
  annulmentDate: 'Дата аннулирования',
  increaseDate: 'Дата индексации',
  indexationOnRenewal: 'Индексация при перезаключении',
  increasePercent: 'Индексация, %',
  increaseIntervalMonths: 'Периодичность, месяцев',
  lastIndexationDate: 'Выполненная индексация',
  renter: 'Арендатор',
  landLord: 'Арендодатель',
  contractTypeId: 'Тип договора',
};
const rows = computed<ContractHistoryRow[]>(() =>
  entries.value.map((entry) => ({
    ...entry,
    title: historyTitle(entry),
    dateLabel: entry.validFrom ? formatDateTime(entry.validFrom, 'Europe/Moscow') : 'Дата неизвестна',
    changes: historyDetails(entry),
  })),
);
let controller: AbortController | undefined;

function historyTitle(entry: ContractHistory): string {
  const title = titles[entry.type];
  const percentage = entry.details?.percentage;

  if (percentage === null || percentage === undefined) return title;

  if (entry.type === 'payment_recorded') {
    return (
      title + (percentage === '100' ? ' — полностью' : ' — ' + percent.format(percentage) + ' %')
    );
  }

  return title + ' на ' + percent.format(percentage) + ' %';
}

function historyDetails(entry: ContractHistory): string[] {
  if (entry.details) {
    const { periodMonth, amount, previousAmount, paymentDate } = entry.details;
    const periodLabel = periodMonth ? period.format(new Date(periodMonth)) : 'Обеспечительный платёж';

    if (amount === null) return [periodLabel];

    const amountLabel = formatRubles(amount);
    const change =
      previousAmount === null ? amountLabel : formatRubles(previousAmount) + ' → ' + amountLabel;

    return [
      periodLabel + ' · ' + change,
      ...(paymentDate ? ['Дата оплаты ' + formatDate(paymentDate)] : []),
    ];
  }

  if (entry.type === 'created') return [];

  return Object.entries(labels).flatMap(([key, label]) => {
    const field = key as keyof typeof labels;
    const before = entry.previousData[field];
    const after = entry.nextData[field];

    return JSON.stringify(before) === JSON.stringify(after)
      ? []
      : [label + ': ' + display(before, field) + ' → ' + display(after, field)];
  });
}

function display(
  value: ContractHistory['previousData'][keyof ContractHistory['previousData']],
  field: keyof typeof labels,
) {
  if (field === 'paymentDueDay' && value === null) return 'Последний день месяца';

  if (value === null || value === undefined) return '—';

  if (field === 'utilityPayment') return contractUtilityPaymentLabels[value as ContractUtilityPayment];

  if (field === 'paymentOrder') return contractPaymentOrderLabels[value as keyof typeof contractPaymentOrderLabels];

  if (field === 'paymentPeriod') return contractPaymentPeriodLabels[value as keyof typeof contractPaymentPeriodLabels];

  if ((field === 'monthlyPayment' || field === 'securityPayment') && typeof value === 'string')
    return formatMoney(value);

  if (typeof value === 'boolean') return value ? 'Да' : 'Нет';

  if (field.endsWith('Date') && typeof value === 'string')
    return formatDate(value);

  return typeof value === 'object' ? value.name : String(value);
}

async function load(nextPage = page.value) {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<ContractHistory>>(
      '/api/contracts/' + props.contractId + '/history?' + new URLSearchParams({ page: String(nextPage), ...listQuery.value }),
      { signal: current.signal },
    );

    if (current.signal.aborted) return;

    entries.value = result.items;
    total.value = result.total;
    page.value = result.page;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

onMounted(() => load());
onBeforeUnmount(() => controller?.abort());
defineExpose({ reload: () => load(1) });
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку истории договора"
    @action="load()"
  />
  <DataTable
    :preference-name="preferenceName"
    mobile-list
    :rows="rows"
    :columns="columns"
    caption="История изменений"
    hide-heading
    :loading="loading"
    :error="!!error"
    :page="page"
    :total="total"
    @page-change="load"
  >
    <template #mobileDetails="{ row }">
      <div class="text-blue">
        {{ row.dateLabel }}
      </div>
      <div v-if="row.actor">
        <template v-if="row.actor.name !== row.actor.email">
          {{ row.actor.name }} ·
        </template>
        {{ row.actor.email }}
      </div>
      <div
        v-for="change in row.changes"
        :key="change"
      >
        {{ change }}
      </div>
    </template>
    <template #cell="{ row, column }">
      <template v-if="column.key === 'changes'">
        <div
          v-for="change in row.changes"
          :key="change"
        >
          {{ change }}
        </div>
      </template>
      <template v-else-if="column.key === 'actor'">
        <div
          v-if="row.actor"
          class="user-table-identity"
        >
          <div
            v-if="row.actor.name !== row.actor.email"
            class="fw-semibold text-truncate"
            :title="row.actor.name"
          >
            {{ row.actor.name }}
          </div>
          <div
            class="text-secondary small text-truncate"
            :title="row.actor.email"
          >
            {{ row.actor.email }}
          </div>
        </div>
        <template v-else>
          —
        </template>
      </template>
      <template v-else>
        {{ row[column.key as 'title' | 'dateLabel'] }}
      </template>
    </template>
  </DataTable>
</template>
