<script setup lang="ts">
import { useServerTableSort } from '../use/tableSort';
import { IconAlertTriangle, IconPlus } from '@tabler/icons-vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import ActionMenu from './ui/ActionMenu.vue';
import Badge from './ui/Badge.vue';
import ContractAccrualActionModal from './ContractAccrualActionModal.vue';
import ContractAccrualPaymentsModal from './ContractAccrualPaymentsModal.vue';
import ConfirmModal from './ui/ConfirmModal.vue';
import DataTable from './ui/DataTable.vue';
import ExcelExportButton from './ui/ExcelExportButton.vue';
import FormModal from './ui/FormModal.vue';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import useApi, { ApiError } from '../use/api';
import { contractAccrualMenuItems } from '../use/contractAccrualActions';
import { compareDecimal } from '../use/decimal';
import type {
  ContractAccrualAction,
  ContractAccrualModalState,
  ContractAccrualRequest,
} from '../types/components/ContractAccrualAction';
import type { TableColumn } from '../types/components/ui/DataTable';
import type { ContractAccrual, ContractAccrualList, ContractAccrualType, MonetaryContractAccrual, UtilityAccrualStatus, UtilityContractAccrual } from '../types/models/ContractAccrual';
import type { SecurityDepositBalance } from '../types/models/Contract';

const props = defineProps<{ contractId?: number; monthlyPayment?: string; draft?: boolean }>();
const emit = defineEmits<{ balanceChange: [balance: SecurityDepositBalance | null] }>();
const { api, errorText } = useApi();
const rows = ref<ContractAccrual[]>([]);
const page = ref(1);
const { sortQuery, changeSort } = useServerTableSort(() => void load(1));
const total = ref(0);
const loading = ref(true);
const error = ref('');
const actionError = ref('');
const notice = ref('');
const action = ref<ContractAccrualModalState | null>(null);
const utilityCancellation = ref<UtilityContractAccrual | null>(null);
const paymentsAccrualId = ref<number | null>(null);
const paymentsAccrual = computed(() =>
  rows.value.find((row): row is MonetaryContractAccrual => !row.utility && row.id === paymentsAccrualId.value),
);
const saving = ref(false);
const canRecordPayment = ref(false);
const canAddAccrual = ref(false);
const nextAccrualPeriod = ref<string | null>(null);
const availableAccrualPeriods = ref<string[]>([]);
const selectedAccrualPeriod = ref<string | null>(null);
const addAccrualError = ref('');
const canSubmitAccrual = computed(() =>
  selectedAccrualPeriod.value !== null &&
  availableAccrualPeriods.value.includes(selectedAccrualPeriod.value),
);
const canCorrect = ref(false);
const now = ref(Date.now());
const registry = computed(() => props.contractId === undefined);
const path = computed(() =>
  registry.value ? '/api/accruals' : '/api/contracts/' + props.contractId + '/accruals',
);
const caption = computed(() => (registry.value ? 'Начисления' : 'Начисления и оплата'));
const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Moscow' }).format(new Date());
const currentPeriod = today.slice(0, 7) + '-01';
const [year = 0, currentMonth = 1] = currentPeriod.split('-').map(Number);
const periods = Array.from({ length: 25 }, (_, index) =>
  new Date(Date.UTC(year, currentMonth - 1 + index - 12, 1)).toISOString().slice(0, 10),
);
const activeOnly = ref(true);
const unpaidOnly = ref(true);
const periodMonth = ref(currentPeriod);
const accrualType = ref<ContractAccrualType | ''>('');
const renterId = ref<number | null>(null);
const objectId = ref<number | null>(null);
const filtersChanged = computed(() =>
  !activeOnly.value ||
  !unpaidOnly.value ||
  periodMonth.value !== currentPeriod ||
  accrualType.value !== '' ||
  renterId.value !== null ||
  objectId.value !== null,
);

function resetFilters() {
  activeOnly.value = true;
  unpaidOnly.value = true;
  periodMonth.value = currentPeriod;
  accrualType.value = '';
  renterId.value = null;
  objectId.value = null;
}

const filterParams = computed(() => new URLSearchParams(registry.value ? {
  activeOnly: activeOnly.value ? '1' : '0',
  unpaidOnly: unpaidOnly.value ? '1' : '0',
  ...(periodMonth.value ? { periodMonth: periodMonth.value } : { allPeriods: '1' }),
  ...(accrualType.value ? { accrualType: accrualType.value } : {}),
  ...(renterId.value ? { renterId: String(renterId.value) } : {}),
  ...(objectId.value ? { objectId: String(objectId.value) } : {}),
} : {}));
const exportableColumns = new Set(['objectName', 'renterName', 'accrualType', 'periodMonth', 'amount', 'payment', 'remainingAmount']);
const visibleExportColumns = ref<string[] | null>(null);
const exportEndpoint = computed(() => {
  const params = new URLSearchParams(filterParams.value);

  if (sortQuery.value.sort) params.set('sort', sortQuery.value.sort);

  if (visibleExportColumns.value) params.set('columns', visibleExportColumns.value.join(','));

  return '/api/accruals/export?' + params;
});

function updateExportColumns(keys: string[]) {
  visibleExportColumns.value = keys.filter((key) => exportableColumns.has(key));
}

const rubles = new Intl.NumberFormat('ru-RU', { style: 'currency', currency: 'RUB' });
const rate = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 20 });
const monthlyPaymentLabel = computed(
  () => 'Ежемесячный платёж ' + rate.format((props.monthlyPayment ?? '0') as `${number}`) + ' руб.',
);
const month = new Intl.DateTimeFormat('ru-RU', { month: 'long', timeZone: 'UTC' });
const date = new Intl.DateTimeFormat('ru-RU', {
  day: '2-digit',
  month: '2-digit',
  year: 'numeric',
  timeZone: 'UTC',
});
const percent = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 6 });
const discountRubles = new Intl.NumberFormat('ru-RU', {
  minimumFractionDigits: 2,
  maximumFractionDigits: 2,
});
const accrualTypeLabels = {
  rent: 'Аренда',
  utility: 'Коммуналка',
  securityDeposit: 'Обеспечительный платёж',
} satisfies Record<ContractAccrualType, string>;
const utilityDebt = {
  unpaid: { label: 'Да', color: 'red' },
  partial: { label: 'Да', color: 'orange' },
  paid: { label: 'Нет', color: 'green' },
} as const;
const columns = computed<TableColumn<ContractAccrual>[]>(() => [
  ...(registry.value
    ? [
        { key: 'contract' as const, label: 'Договор' },
        {
          key: 'objectName' as const,
          label: 'Объект',
          value: (row: ContractAccrual) => row.objectName,
        },
        {
          key: 'renterName' as const,
          label: 'Арендатор',
          value: (row: ContractAccrual) => row.renterName,
        },
      ]
    : []),
  { key: 'accrualType', label: 'Тип начисления', value: (row) => accrualTypeLabels[row.accrualType] },
  {
    key: 'periodMonth',
    label: 'Назначение',
    value: (row) => row.accrualType === 'securityDeposit'
      ? accrualTypeLabels[row.accrualType]
      : accrualTypeLabels[row.accrualType] + ' за ' + period(row.periodMonth),
  },
  { key: 'amount', label: 'Начислено' },
  { key: 'payment', label: 'Оплачено' },
  { key: 'remainingAmount', label: 'Долг' },
]);
const hasActions = computed(() => canRecordPayment.value || canCorrect.value);
let controller: AbortController | undefined;
let expiryTimer: ReturnType<typeof setTimeout> | undefined;

function period(value: string): string {
  return month.format(new Date(value)) + ' ' + value.slice(0, 4);
}

function partialPaymentLabel(row: ContractAccrual): string {
  return row.payments
    .map((payment) => rubles.format(payment.amount) + ' ' + date.format(new Date(payment.date)))
    .join(', ');
}

function refreshPaymentPermissions() {
  clearTimeout(expiryTimer);
  now.value = Date.now();
  const deadlines = rows.value.flatMap((row) =>
    row.deletablePayments.flatMap((payment) =>
      payment.deleteUntil ? [Date.parse(payment.deleteUntil)] : [],
    ),
  );
  const next = Math.min(...deadlines.filter((deadline) => deadline > now.value));

  if (Number.isFinite(next)) expiryTimer = setTimeout(refreshPaymentPermissions, next - now.value);
}

function deletablePayments(row: ContractAccrual) {
  return row.deletablePayments.filter(
    (payment) => !payment.deleteUntil || Date.parse(payment.deleteUntil) > now.value,
  );
}

function menuItems(row: ContractAccrual) {
  return contractAccrualMenuItems(
    row,
    canRecordPayment.value,
    row.canCorrect,
    deletablePayments(row).length,
  );
}

function selectAction(row: ContractAccrual, kind: ContractAccrualAction) {
  const item = menuItems(row).find((candidate) => candidate.value === kind);

  if (loading.value || saving.value || !item || item.disabled) return;

  actionError.value = '';
  notice.value = '';

  if (kind === 'utilityFull' || kind === 'utilityPartial') {
    if (row.utility) void submitUtility(row, kind === 'utilityFull' ? 'paid' : 'partial');

    return;
  }

  if (kind === 'utilityCancel') {
    if (row.utility) utilityCancellation.value = row;

    return;
  }

  if (row.utility) return;

  if (kind === 'full' || kind === 'credit') {
    void submit(row, { kind });

    return;
  }

  if (kind === 'payments') {
    paymentsAccrualId.value = row.id;

    return;
  }

  action.value = {
    row: { ...row, deletablePayments: deletablePayments(row) },
    kind: kind === 'delete' ? 'deleteAll' : kind,
  };
}

function selectPaymentForDeletion(paymentId: number) {
  const row = paymentsAccrual.value;

  if (!row || loading.value || saving.value) return;

  const payment = deletablePayments(row).find((candidate) => candidate.id === paymentId);

  if (payment) action.value = { row: { ...row, deletablePayments: [payment] }, kind: 'delete' };
}

function close() {
  action.value = null;
  actionError.value = '';
}

function submitModal(request: ContractAccrualRequest) {
  if (action.value) void submit(action.value.row, request);
}

async function submit(row: MonetaryContractAccrual, request: ContractAccrualRequest) {
  if (saving.value) return;

  saving.value = true;
  actionError.value = '';
  const url = '/api/contracts/' + row.contract.id + '/accruals/' + row.id;

  try {
    if (request.kind === 'credit') {
      const result = await api<{ amount: `${number}` }>(url + '/deposit-credit', { method: 'POST' });

      notice.value = 'Зачтено из обеспечительного платежа ' + rubles.format(result.amount) + '.';
    } else if (request.kind === 'delete') {
      await api(url + '/payments/' + request.paymentId, { method: 'DELETE' });
      notice.value = 'Оплата удалена.';
    } else if (request.kind === 'deleteAll') {
      await api(url + '/payments/cancel', {
        method: 'POST',
        body: JSON.stringify({ paymentIds: request.paymentIds }),
      });
      notice.value = request.paymentIds.length > 1 ? 'Платежи удалены.' : 'Оплата удалена.';
    } else if (request.kind === 'full' || request.kind === 'payment') {
      const body =
        request.kind === 'full'
          ? { full: true }
          : { amount: request.amount, paymentDate: request.paymentDate };
      const result = await api<{ amount: `${number}` }>(url + '/payments', {
        method: 'POST',
        body: JSON.stringify(body),
      });

      notice.value = 'Оплата на сумму ' + rubles.format(result.amount) + ' внесена.';
    } else {
      await api(url + '/corrections', {
        method: 'POST',
        body: JSON.stringify({
          type: request.kind,
          amount: request.amount,
          expectedAmount: row.amount,
          expectedCorrectionId:
            request.kind === 'restore' ? request.expectedCorrectionId : undefined,
        }),
      });
      notice.value = {
        discount: 'Скидка применена.',
        restore: 'Полное начисление восстановлено.',
      }[request.kind];
    }

    await load();

    if (error.value) paymentsAccrualId.value = null;

    close();
  } catch (e) {
    actionError.value =
      e instanceof ApiError ? Object.values(e.errors)[0] || errorText(e) : errorText(e);

    if (
      e instanceof ApiError &&
      ([403, 404, 409].includes(e.status) || (request.kind === 'full' && e.status === 422))
    )
      await load();
  } finally {
    saving.value = false;
  }
}

async function submitUtility(row: UtilityContractAccrual, status: Exclude<UtilityAccrualStatus, 'unpaid'>) {
  if (saving.value) return;

  saving.value = true;
  actionError.value = '';

  try {
    await api('/api/contracts/' + row.contract.id + '/accruals/' + row.id + '/utility/' + status, {
      method: 'PUT',
    });
    notice.value = {
      paid: 'Отмечена полная оплата коммуналки.',
      partial: 'Отмечена частичная оплата коммуналки.',
      cancelled: 'Начисление коммуналки отменено.',
    }[status];
    await load();
  } catch (e) {
    actionError.value = errorText(e);

    if (e instanceof ApiError && [403, 404, 409].includes(e.status)) await load();
  } finally {
    utilityCancellation.value = null;
    saving.value = false;
  }
}

function openAddAccrual() {
  if (loading.value || saving.value || !nextAccrualPeriod.value) return;

  notice.value = '';
  actionError.value = '';
  addAccrualError.value = '';
  selectedAccrualPeriod.value = nextAccrualPeriod.value;
}

async function addAccrual() {
  if (saving.value || !canSubmitAccrual.value) return;

  saving.value = true;
  addAccrualError.value = '';

  try {
    await api(path.value, {
      method: 'POST',
      body: JSON.stringify({ periodMonth: selectedAccrualPeriod.value }),
    });
    selectedAccrualPeriod.value = null;
    notice.value = 'Начисление добавлено.';
    await load(1);
  } catch (e) {
    addAccrualError.value = e instanceof ApiError ? Object.values(e.errors)[0] || errorText(e) : errorText(e);

    if (e instanceof ApiError && [403, 404, 409].includes(e.status)) {
      await load(1);

      if (!canSubmitAccrual.value && nextAccrualPeriod.value) selectedAccrualPeriod.value = nextAccrualPeriod.value;
    }
  } finally {
    saving.value = false;
  }
}

async function load(nextPage = page.value) {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const params = new URLSearchParams(filterParams.value);

    params.set('page', String(nextPage));

    if (sortQuery.value.sort) params.set('sort', sortQuery.value.sort);

    const result = await api<ContractAccrualList>(path.value + '?' + params, {
      signal: current.signal,
    });

    if (current.signal.aborted) return;

    const lastPage = Math.max(1, Math.ceil(result.total / result.pageSize));

    if (nextPage > lastPage) {
      await load(lastPage);

      return;
    }

    rows.value = result.items;
    refreshPaymentPermissions();
    canRecordPayment.value = result.canRecordPayment;
    canAddAccrual.value = result.canAddAccrual;
    nextAccrualPeriod.value = result.nextAccrualPeriod;
    availableAccrualPeriods.value = result.availableAccrualPeriods;

    if (!registry.value) emit('balanceChange', result.securityBalance ?? null);

    canCorrect.value = result.canCorrect;
    page.value = result.page;
    total.value = result.total;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

defineExpose({ reload: load });

watch([activeOnly, unpaidOnly, periodMonth, accrualType, renterId, objectId], () => void load(1));
onMounted(() => load());
onBeforeUnmount(() => {
  controller?.abort();
  clearTimeout(expiryTimer);
});
</script>

<template>
  <div
    v-if="error"
    class="alert alert-danger m-3"
    role="alert"
  >
    {{ error }}
    <button
      type="button"
      class="btn ms-2"
      @click="load()"
    >
      Повторить
    </button>
  </div>
  <div
    v-if="notice"
    class="alert alert-success m-3"
    role="status"
  >
    {{ notice }}
  </div>
  <div
    v-if="actionError && !action"
    class="alert alert-danger m-3"
    role="alert"
  >
    {{ actionError }}
  </div>
  <DataTable
    :rows="rows"
    :columns="columns"
    :page="page"
    :total="total"
    :loading="loading"
    :error="!!error"
    :caption="caption"
    empty-text="Начислений пока нет."
    @page-change="load"
    @sort-change="changeSort"
    @columns-change="updateExportColumns"
  >
    <template #header>
      <div
        v-if="registry"
        class="w-100"
      >
        <div class="row g-3 align-items-end">
          <div class="col-12 col-sm-6 col-xl-2">
            <label
              for="accrual-period-filter"
              class="form-label"
            >
              Период
            </label>
            <select
              id="accrual-period-filter"
              v-model="periodMonth"
              class="form-select"
            >
              <option value="">
                Все периоды
              </option>
              <option
                v-for="option in periods"
                :key="option"
                :value="option"
              >
                {{ period(option) }}
              </option>
            </select>
          </div>
          <div class="col-12 col-sm-6 col-xl">
            <label
              for="accrual-type-filter"
              class="form-label"
            >
              Тип начисления
            </label>
            <select
              id="accrual-type-filter"
              v-model="accrualType"
              class="form-select"
            >
              <option value="">
                Все типы
              </option>
              <option
                v-for="(label, value) in accrualTypeLabels"
                :key="value"
                :value="value"
              >
                {{ label }}
              </option>
            </select>
          </div>
          <div class="col-12 col-sm-6 col-xl">
            <ReferenceSelect
              id="accrual-renter-filter"
              v-model="renterId"
              label="Арендатор"
              endpoint="/api/renters"
              :required="false"
              :allow-create="false"
              :validate-on-blur="false"
            />
          </div>
          <div class="col-12 col-sm-6 col-xl">
            <ReferenceSelect
              id="accrual-object-filter"
              v-model="objectId"
              label="Объект"
              endpoint="/api/objects"
              :required="false"
              :allow-create="false"
              :validate-on-blur="false"
            />
          </div>
          <div class="col-12 col-xl-auto">
            <div
              class="d-grid gap-2 border-start ps-3"
              role="group"
              aria-label="Статусы"
            >
              <label class="form-check form-switch mb-0">
                <input
                  v-model="activeOnly"
                  type="checkbox"
                  role="switch"
                  class="form-check-input"
                />
                <span class="form-check-label">
                  Только действующие
                </span>
              </label>
              <label class="form-check form-switch mb-0">
                <input
                  v-model="unpaidOnly"
                  type="checkbox"
                  role="switch"
                  class="form-check-input"
                />
                <span class="form-check-label">
                  Не оплачено
                </span>
              </label>
            </div>
          </div>
          <div
            v-if="filtersChanged"
            class="col-12"
          >
            <button
              type="button"
              class="btn btn-sm"
              @click="resetFilters"
            >
              Очистить фильтры
            </button>
          </div>
        </div>
      </div>
      <div
        v-else
        class="d-flex flex-wrap align-items-center gap-2"
      >
        <h2 class="card-title m-0">
          Начисления и оплата
        </h2>
        <Badge wrap>
          {{ monthlyPaymentLabel }}
        </Badge>
      </div>
    </template>
    <template
      v-if="registry || canAddAccrual"
      #actions
    >
      <ExcelExportButton
        v-if="registry"
        :endpoint="exportEndpoint"
        filename="accruals.xlsx"
        :disabled="loading || visibleExportColumns?.length === 0"
      />
      <button
        v-else
        type="button"
        class="btn btn-primary"
        :disabled="loading || saving || !!error || !nextAccrualPeriod"
        @click="openAddAccrual"
      >
        <IconPlus aria-hidden="true" />
        Добавить начисление
      </button>
    </template>
    <template #cell="{ row, column }">
      <template v-if="column.key === 'amount'">
        <template v-if="row.utility">
          <Badge
            v-if="row.utility.status === 'cancelled'"
            color="red"
          >
            Отменено
          </Badge>
          <Badge
            v-else
            color="green"
          >
            Начислено
          </Badge>
        </template>
        <div
          v-else-if="row.adjustment === 'holiday'"
          class="text-red fw-semibold"
        >
          КАНИКУЛЫ
        </div>
        <template v-else>
          <div class="d-inline-flex align-items-center gap-1">
            <IconAlertTriangle
              v-if="row.adjustment === 'discount'"
              :size="16"
              class="text-orange flex-shrink-0"
              aria-hidden="true"
            />
            <span>
              {{ rubles.format(row.amount) }}
            </span>
          </div>
          <div
            v-if="row.adjustment === 'discount'"
            class="small text-orange fw-semibold"
          >
            <template v-if="row.discount">
              СКИДКА ({{ percent.format(row.discount.percent) }} %) =
              {{ discountRubles.format(row.discount.amount) }}&nbsp;руб.
            </template>
            <template v-else>
              СКИДКА
            </template>
          </div>
        </template>
      </template>
      <template v-else-if="column.key === 'payment'">
        <Badge
          v-if="row.utility?.status === 'paid' || row.payment?.fullyPaid"
          color="green"
        >
          Полностью
        </Badge>
        <Badge
          v-else-if="row.utility?.status === 'partial'"
          color="orange"
        >
          Частично
        </Badge>
        <template v-else-if="row.payments.length">
          <div class="d-inline-flex align-items-start gap-1">
            <IconAlertTriangle
              :size="16"
              class="text-orange flex-shrink-0 mt-1"
              aria-hidden="true"
            />
            <span class="visually-hidden">
              Частичная оплата
            </span>
            <span>
              {{ partialPaymentLabel(row) }}
            </span>
          </div>
        </template>
        <template v-else>
          —
        </template>
      </template>
      <template v-else-if="column.key === 'remainingAmount'">
        <template v-if="row.utility">
          <Badge
            v-if="row.utility.status !== 'cancelled'"
            :color="utilityDebt[row.utility.status].color"
          >
            {{ utilityDebt[row.utility.status].label }}
          </Badge>
          <template v-else>
            —
          </template>
        </template>
        <Badge
          v-else-if="compareDecimal(row.remainingAmount, '0') <= 0"
          color="green"
        >
          Нет
        </Badge>
        <template v-else>
          {{ rubles.format(row.remainingAmount) }}
        </template>
      </template>
      <Badge
        v-else-if="column.key === 'contract'"
        :to="{ path: '/contracts/' + row.contract.id, query: { tab: 'accruals' } }"
        wrap
      >
        {{ row.contract.contractNum }}
      </Badge>
      <template v-else>
        {{ column.value?.(row) }}
      </template>
    </template>
    <template
      v-if="hasActions"
      #rowActions="{ row }"
    >
      <ActionMenu
        v-if="menuItems(row).length"
        label="Действия"
        :items="menuItems(row)"
        :disabled="loading || saving"
        floating
        @select="selectAction(row, $event)"
      />
    </template>
  </DataTable>
  <FormModal
    v-if="selectedAccrualPeriod !== null"
    title="Добавить начисление"
    compact
    :busy="saving"
    @close="selectedAccrualPeriod = null"
  >
    <form @submit.prevent="addAccrual">
      <div class="modal-body">
        <div
          v-if="addAccrualError"
          class="alert alert-danger"
          role="alert"
        >
          {{ addAccrualError }}
        </div>
        <label
          for="add-accrual-period"
          class="form-label"
        >
          Период начисления
        </label>
        <select
          id="add-accrual-period"
          v-model="selectedAccrualPeriod"
          class="form-select"
          :disabled="saving"
        >
          <option
            v-for="option in availableAccrualPeriods"
            :key="option"
            :value="option"
          >
            {{ period(option) }}
          </option>
        </select>
      </div>
      <div class="modal-footer justify-content-between">
        <button
          type="submit"
          class="btn btn-primary"
          :disabled="saving || !canSubmitAccrual"
        >
          ОК
        </button>
        <button
          type="button"
          class="btn ms-auto"
          :disabled="saving"
          @click="selectedAccrualPeriod = null"
        >
          Закрыть
        </button>
      </div>
    </form>
  </FormModal>
  <ConfirmModal
    v-if="utilityCancellation"
    title="Отменить начисление"
    :message="'Отменить начисление коммуналки за ' + period(utilityCancellation.periodMonth) + '?'"
    :busy="saving"
    @confirm="submitUtility(utilityCancellation, 'cancelled')"
    @cancel="utilityCancellation = null"
  />
  <ContractAccrualActionModal
    v-if="action"
    :action="action"
    :period="period(action.row.periodMonth)"
    :draft="draft"
    :saving="saving"
    :error="actionError"
    @save="submitModal"
    @close="close"
  />
  <ContractAccrualPaymentsModal
    v-else-if="canRecordPayment && paymentsAccrual"
    :period="period(paymentsAccrual.periodMonth)"
    :security-deposit="paymentsAccrual.isSecurityDeposit"
    :payments="paymentsAccrual.payments"
    :deletable-payments="deletablePayments(paymentsAccrual)"
    @request-delete="selectPaymentForDeletion"
    @close="paymentsAccrualId = null"
  />
</template>
