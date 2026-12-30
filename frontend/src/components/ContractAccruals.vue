<script setup lang="ts">
import { formatBillingPeriod as period } from '../use/billingPeriodFormat';
import { formatDate } from '../use/dateFormat';
import ReportNotice from '../components/ui/ReportNotice.vue';
import { showNotice } from '../use/notice';
import { useServerTablePreferences } from '../use/tablePreferences';
import useCreateNavigation from '../use/createNavigation';
import { IconAlertTriangle, IconCircleCheck, IconPlus } from '@tabler/icons-vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import ActionMenu from './ui/ActionMenu.vue';
import Badge from './ui/Badge.vue';
import EntityPreviewBadge from './ui/EntityPreviewBadge.vue';
import ContractAccrualDueDate from './ContractAccrualDueDate.vue';
import { contractAccrualTypeLabels, contractPaymentAmountLabels } from '../store/contracts';
import ContractAccrualActionModal from './ContractAccrualActionModal.vue';
import ContractAccrualPaymentsModal from './ContractAccrualPaymentsModal.vue';
import ConfirmModal from './ui/ConfirmModal.vue';
import DataListItem from './ui/DataListItem.vue';
import DataTable from './ui/DataTable.vue';
import MobileReportTotals from './ui/MobileReportTotals.vue';
import TableMoney from './ui/TableMoney.vue';
import TableMoneyWithDetails from './ui/TableMoneyWithDetails.vue';
import FormModal from './ui/FormModal.vue';
import ContractAccrualFilters from './ContractAccrualFilters.vue';
import ContractAccrualListItem from './ContractAccrualListItem.vue';
import useApi, { ApiError } from '../use/api';
import useEvent from '../use/event';
import { accrualCreationItems, accrualCreationLabels, contractAccrualMenuItems } from '../use/contractAccrualActions';
import { compareDecimal } from '../use/decimal';
import { formatTableMoney } from '../use/tableMoney';
import { formatMoney, formatRubles } from '../use/moneyFormat';
import type {
  ContractAccrualAction,
  ContractAccrualModalState,
  ContractAccrualRequest,
} from '../types/components/ContractAccrualAction';
import type { TableAction, TableColumn, TableCreateAction } from '../types/components/ui/DataTable';
import type { ActionMenuItem } from '../types/components/ui/ActionMenu';
import type { ContractAccrual, ContractAccrualList, ContractAccrualReport, ContractAccrualReportRow, ContractAccrualType, MonetaryContractAccrual, PeriodAccrualType, UtilityAccrualStatus, UtilityContractAccrual } from '../types/models/ContractAccrual';
import type { ContractPaymentPeriod, SecurityDepositBalance } from '../types/models/Contract';
import { DATA_SAVED_MESSAGE } from '../messages';

const props = defineProps<{
  contractId?: number;
  accrualId?: string;
  mobileList?: boolean;
  monthlyPayment?: string;
  paymentPeriod?: ContractPaymentPeriod;
  draft?: boolean;
  caption?: string;
  accrualReport?: boolean;
  debtReport?: boolean;
  emitSummaryFilters?: boolean;
  initialHiddenColumns?: readonly TableColumn<ContractAccrual>['key'][];
}>();
const emit = defineEmits<{
  balanceChange: [balance: SecurityDepositBalance | null, wallet: string | null];
  summaryFiltersChange: [query: string];
}>();
const { api, errorText } = useApi();
const { fromTable } = useCreateNavigation();
const events = useEvent();
const eventSource = Symbol();
const rows = ref<ContractAccrual[]>([]);
const reportRows = ref<ContractAccrualReportRow[]>([]);
const accruedPeriods = ref<string[]>([]);
const reportTotals = ref<ContractAccrualReport['totals']>();
const debtTotals = ref<ContractAccrualList['totals']>();
const page = ref(1);
const preferenceName = computed(() => {
  if (props.debtReport) return 'dashboard-debts';

  if (props.accrualReport) return 'dashboard-accruals';

  if (props.accrualId) return 'accrual-detail';

  return props.contractId === undefined ? 'accruals' : 'contract-accruals';
});
const { sortQuery, listQuery } = useServerTablePreferences(preferenceName, () => void load(1), { paginated: true });
const total = ref(0);
const loading = ref(true);
const error = ref('');
const actionError = ref('');
const action = ref<ContractAccrualModalState | null>(null);
const utilityCancellation = ref<UtilityContractAccrual | null>(null);
const paymentsAccrualId = ref<number | null>(null);
const paymentsAccrual = computed(() =>
  rows.value.find((row): row is MonetaryContractAccrual => !row.utility && row.id === paymentsAccrualId.value),
);
const saving = ref(false);
const canRecordPayment = ref(false);
const canAddAccrual = ref(false);
const canChargeDeposit = ref(false);
const securityBalance = ref<SecurityDepositBalance | null>(null);
const chargingDeposit = ref(false);
const removal = ref<ContractAccrual | null>(null);
const removalMessage = computed(() => {
  const row = removal.value;

  if (!row) return '';

  const label = contractAccrualTypeLabels[row.accrualType];
  const dates = row.isSecurityDeposit ? '' : ' за ' + period(row.periodMonth, row.billingMonths);
  const amount = row.utility ? '' : ' на сумму ' + formatRubles(row.amount);

  return 'Удалить начисление «' + label + '»' + dates + amount + ' по договору № ' + row.contract.contractNum + '?';
});
const nextAccrualPeriod = ref<string | null>(null);
const availableAccrualPeriods = ref<string[]>([]);
const accrualPeriodsByType = ref<ContractAccrualList['accrualPeriodsByType']>();
const selectedAccrualType = ref<PeriodAccrualType>();
const selectedAccrualPeriod = ref<string | null>(null);
const reportAddRow = ref<ContractAccrualReportRow | null>(null);
const addAccrualError = ref('');
const addAccrualTitle = computed(() => selectedAccrualType.value ? accrualCreationLabels[selectedAccrualType.value] : 'Добавить начисление');
const addablePeriods = computed(() => {
  const reportRow = reportAddRow.value;

  if (!reportRow) {
    return selectedAccrualType.value
      ? accrualPeriodsByType.value?.[selectedAccrualType.value] ?? []
      : availableAccrualPeriods.value;
  }

  return reportRows.value.some((row) =>
    row.id === reportRow.id && row.periodMonth === reportRow.periodMonth && row.canAddAccrual,
  )
    ? [reportRow.periodMonth]
    : [];
});
const canSubmitAccrual = computed(() =>
  selectedAccrualPeriod.value !== null &&
  addablePeriods.value.includes(selectedAccrualPeriod.value),
);
const canCorrect = ref(false);
const now = ref(Date.now());
const contract = computed(() => !props.accrualReport && props.contractId !== undefined);
const registry = computed(() => !props.accrualReport && !contract.value);
const showPaymentDueDate = computed(() => registry.value && !props.debtReport);
const path = computed(() => {
  if (props.accrualReport) return '/api/accruals/report';

  return registry.value ? '/api/accruals' : '/api/contracts/' + props.contractId + '/accruals';
});
const caption = computed(() => {
  if (props.accrualReport) return 'Отчет по начислениям';

  if (props.accrualId) return 'Начисление';

  return props.caption ?? (registry.value ? 'Начисления' : 'Начисления и оплата');
});
const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Moscow' }).format(new Date());
const currentPeriod = today.slice(0, 7) + '-01';
const [year = 0, currentMonth = 1] = currentPeriod.split('-').map(Number);
const periods = Array.from({ length: 25 }, (_, index) =>
  new Date(Date.UTC(year, currentMonth - 1 + index - 12, 1)).toISOString().slice(0, 10),
);
const activeOnly = ref(true);
const unpaidOnly = ref(true);
const noAccruals = ref(false);
const discountOnly = ref(false);
const defaultPeriod = computed(() => contract.value ? '' : currentPeriod);
const periodMonth = ref(defaultPeriod.value);
const accrualType = ref<ContractAccrualType | ''>('');
const renterId = ref<number | null>(null);
const objectId = ref<number | null>(null);
const filtersChanged = computed(() =>
  !activeOnly.value ||
  !unpaidOnly.value ||
  noAccruals.value ||
  discountOnly.value ||
  periodMonth.value !== defaultPeriod.value ||
  accrualType.value !== '' ||
  renterId.value !== null ||
  objectId.value !== null,
);

const emptyText = computed(() => {
  if (props.accrualId) return 'Начисление не найдено.';

  return contract.value && filtersChanged.value
    ? 'По выбранным фильтрам начислений нет.'
    : 'Начислений пока нет.';
});

function resetFilters() {
  activeOnly.value = true;
  unpaidOnly.value = true;
  noAccruals.value = false;
  discountOnly.value = false;
  periodMonth.value = defaultPeriod.value;
  accrualType.value = '';
  renterId.value = null;
  objectId.value = null;
}

const filterParams = computed(() => {
  const params = new URLSearchParams();

  if (props.accrualId) {
    params.set('accrualId', props.accrualId);

    return params;
  }

  if (periodMonth.value) params.set('periodMonth', periodMonth.value);

  if (accrualType.value) params.set('accrualType', accrualType.value);

  if (contract.value) return params;

  if (renterId.value !== null) params.set('renterId', String(renterId.value));

  if (objectId.value !== null) params.set('objectId', String(objectId.value));

  if (props.accrualReport) {
    if (noAccruals.value) params.set('noAccruals', '1');

    if (discountOnly.value) params.set('discountOnly', '1');
  } else {
    params.set('activeOnly', activeOnly.value ? '1' : '0');
    params.set('unpaidOnly', unpaidOnly.value ? '1' : '0');

    if (!periodMonth.value) params.set('allPeriods', '1');
  }

  return params;
});

if (props.emitSummaryFilters) {
  watch(filterParams, (params) => emit('summaryFiltersChange', params.toString()), { immediate: true });
}

const exportableColumns = new Set(['objectName', 'renterName', 'accrualType', 'periodMonth', 'amount', 'payment', 'remainingAmount']);
const visibleExportColumns = ref<string[] | null>(null);
const exportEndpoint = computed(() => {
  const params = new URLSearchParams(filterParams.value);

  if (sortQuery.value.sort) params.set('sort', sortQuery.value.sort);

  if (visibleExportColumns.value) params.set('columns', visibleExportColumns.value.join(','));

  const path = props.debtReport ? '/api/accruals/debts/export' : '/api/accruals/export';

  return path + '?' + params;
});

function updateExportColumns(keys: string[]) {
  visibleExportColumns.value = keys.filter((key) => exportableColumns.has(key));
}

const monthlyPaymentLabel = computed(() =>
  contractPaymentAmountLabels[props.paymentPeriod ?? 'month'] +
  ' ' + formatMoney(props.monthlyPayment ?? '0') + ' руб.',
);
const contractBillingMonths = computed(() => {
  if (props.paymentPeriod === 'year') return 12;

  return props.paymentPeriod === 'quarter' ? 3 : 1;
});
const percent = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 0 });
const utilityDebtColors = { unpaid: 'red', partial: 'orange', paid: 'green' } as const;
const typeColumn: TableColumn<ContractAccrual> = {
  key: 'accrualType',
  label: 'Тип начисления',
  value: (row) => contractAccrualTypeLabels[row.accrualType],
};
const periodColumn: TableColumn<ContractAccrual> = {
  key: 'periodMonth',
  label: 'Период',
  value: (row) => row.accrualType === 'securityDeposit' ? '—' : period(row.periodMonth, row.billingMonths),
};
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
  ...(contract.value ? [periodColumn, typeColumn] : [typeColumn, periodColumn]),
  ...(showPaymentDueDate.value ? [{
    key: 'paymentDueDate' as const,
    label: 'Оплатить до',
    value: (row: ContractAccrual) => formatDate(row.paymentDueDate),
    sortable: false,
  }] : []),
  { key: 'amount', label: 'Начислено, руб', class: 'text-end' },
  { key: 'payment', label: 'Оплачено, руб', class: 'text-end' },
  { key: 'remainingAmount', label: 'Долг, руб', class: 'text-end' },
]);
const reportColumns: TableColumn<ContractAccrualReportRow>[] = [
  { key: 'contractNum', label: 'Договор', value: (row) => row.contractNum },
  { key: 'renterName', label: 'Арендатор', value: (row) => row.renterName },
  { key: 'objectName', label: 'Объект', value: (row) => row.objectName },
  { key: 'periodMonth', label: 'Период', value: (row) => period(row.periodMonth), sortable: false },
  { key: 'contractAmount', label: 'По договору, руб', class: 'text-end' },
  { key: 'rent', label: 'Начислено, руб', class: 'text-end' },
  { key: 'utility', label: 'Коммуналка' },
];

type ReportAction = ContractAccrualAction | 'add';
const utilityAccrualBadges = {
  accrued: { text: 'Да', mobileText: 'Начислено', color: 'green' },
  missing: { text: 'нет', mobileText: 'Не начислено', color: 'red' },
  notRequired: { text: 'не требуется', mobileText: 'Не требуется', color: 'secondary' },
  cancelled: { text: 'не начислять', mobileText: 'Не начислять', color: 'blue' },
} as const;
const reportTableRows = computed(() => reportRows.value.map((row) => {
  const rentMatchesContract = !!row.rent && compareDecimal(row.rentAmount ?? row.rent.amount, row.contractAmount) === 0;
  const rentAmountClass = row.rent && row.rentBelowMonthlyPayment && compareDecimal(row.rent.amount, '0') >= 0
    ? 'text-orange fw-semibold'
    : undefined;

  return {
    ...row,
    actions: reportMenuItems(row),
    utilityBadge: reportUtilityBadge(row),
    rentMatchesContract,
    rentAmountClass,
    mobileRentAmountClass: rentMatchesContract ? 'text-green' : rentAmountClass,
  };
}));
const reportSummary = computed(() => {
  const totals = reportTotals.value;

  if (!totals || !reportRows.value.length) return undefined;

  return {
    label: 'Итого',
    values: {
      contractAmount: formatTableMoney(totals.contractAmount),
      rent: formatTableMoney(totals.rent),
    },
    action: {
      label: 'Разница',
      ...formatTableMoney(totals.difference, true),
    },
  };
});
const debtSummary = computed(() => {
  const totals = debtTotals.value;

  if (!props.debtReport || !totals) return undefined;

  return {
    label: 'Итого',
    values: {
      amount: formatTableMoney(totals.charged),
      payment: formatTableMoney(totals.paid),
      remainingAmount: {
        value: formatTableMoney(totals.remaining).value,
        valueClass: compareDecimal(totals.remaining, '0') === 0 ? 'text-green' : 'table-money-negative',
      },
    },
  };
});
const hasActions = computed(() => canRecordPayment.value || canCorrect.value);
let controller: AbortController | undefined;
let expiryTimer: ReturnType<typeof setTimeout> | undefined;

function discountDetails(discount: ContractAccrual['discount']): string {
  if (!discount) return 'СКИДКА';

  return 'СКИДКА (' + percent.format(discount.percent) + ' %) = ' + formatTableMoney(discount.amount).value;
}

function paymentDetails(row: ContractAccrual): string {
  if (row.payment?.fullyPaid) return 'Полностью';

  return [...new Set(row.payments.map((payment) => formatDate(payment.date)))].join(', ');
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

function accrualRowMenu(row: ContractAccrual) {
  return hasActions.value ? menuItems(row) : [];
}

function reportUtilityBadge(row: ContractAccrualReportRow) {
  if (!row.utility) {
    return row.utilityRequired ? utilityAccrualBadges.missing : utilityAccrualBadges.notRequired;
  }

  return row.utility.utility.status === 'cancelled'
    ? utilityAccrualBadges.cancelled
    : utilityAccrualBadges.accrued;
}

function listAccrualRoute(row: ContractAccrual) {
  return props.debtReport
    ? fromTable('/contracts/' + row.contract.id + '/accruals/' + row.id)
    : undefined;
}

function reportContractRoute(row: ContractAccrualReportRow) {
  return { path: '/contracts/' + row.id, query: { tab: 'accruals' } };
}

function reportMenuItems(row: ContractAccrualReportRow): ActionMenuItem<ReportAction>[] {
  const items: ActionMenuItem<ReportAction>[] = [];

  if (row.canAddAccrual) {
    items.push({ value: 'add', label: 'Добавить начисление', icon: IconPlus, iconColor: 'primary' });
  }

  if (row.rent) {
    items.push(...menuItems(row.rent).filter(({ value }) => value === 'manual' || value === 'discount' || value === 'restore'));
  }

  if (row.utility) {
    const cancel = menuItems(row.utility).find(({ value }) => value === 'utilityCancel');

    if (cancel) items.push({ ...cancel, label: 'Отменить начисление коммуналки' });
  }

  return items;
}

function selectReportAction(row: ContractAccrualReportRow, kind: ReportAction) {
  if (kind === 'add') {
    if (row.canAddAccrual) openAddAccrual(row);

    return;
  }

  const accrual = kind === 'utilityCancel' ? row.utility : row.rent;

  if (accrual) selectAction(accrual, kind);
}

function selectAction(row: ContractAccrual, kind: ContractAccrualAction) {
  const item = menuItems(row).find((candidate) => candidate.value === kind);

  if (loading.value || saving.value || !item || item.disabled) return;

  actionError.value = '';

  if (kind === 'removeAccrual') {
    removal.value = row;

    return;
  }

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

      showNotice('Зачтено из обеспечительного платежа ' + formatRubles(result.amount) + '.');
    } else if (request.kind === 'delete') {
      await api(url + '/payments/' + request.paymentId, { method: 'DELETE' });
      showNotice('Оплата удалена.');
    } else if (request.kind === 'deleteAll') {
      await api(url + '/payments/cancel', {
        method: 'POST',
        body: JSON.stringify({ paymentIds: request.paymentIds }),
      });
      showNotice(request.paymentIds.length > 1 ? 'Платежи удалены.' : 'Оплата удалена.');
    } else if (request.kind === 'full' || request.kind === 'payment') {
      const body =
        request.kind === 'full'
          ? { full: true }
          : {
              amount: request.amount,
              paymentDate: request.paymentDate,
              confirmedAmount: request.confirmedAmount,
            };
      const result = await api<{ amount: `${number}` }>(url + '/payments', {
        method: 'POST',
        body: JSON.stringify(body),
      });

      showNotice('Оплата на сумму ' + formatRubles(result.amount) + ' внесена.');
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
      showNotice({
        manual: 'Сумма начисления изменена.',
        discount: 'Скидка применена.',
        restore: 'Полное начисление восстановлено.',
      }[request.kind]);
    }

    await refreshAfterMutation();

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
    showNotice({
      paid: 'Отмечена полная оплата коммуналки.',
      partial: 'Отмечена частичная оплата коммуналки.',
      cancelled: 'Начисление коммуналки отменено.',
    }[status]);
    await refreshAfterMutation();
  } catch (e) {
    actionError.value = errorText(e);

    if (e instanceof ApiError && [403, 404, 409].includes(e.status)) await load();
  } finally {
    utilityCancellation.value = null;
    saving.value = false;
  }
}

function preferredPeriod(periods: string[]) {
  const next = nextAccrualPeriod.value;

  return (next && periods.find((period) => period >= next)) || periods[0];
}

function openAddAccrual(reportRow: ContractAccrualReportRow | null = null, type?: PeriodAccrualType) {
  const period = reportRow?.periodMonth ?? (type ? preferredPeriod(accrualPeriodsByType.value?.[type] ?? []) : nextAccrualPeriod.value);

  if (loading.value || saving.value || !period) return;

  selectedAccrualType.value = type;

  actionError.value = '';
  addAccrualError.value = '';
  reportAddRow.value = reportRow;
  selectedAccrualPeriod.value = period;
}

function closeAddAccrual() {
  selectedAccrualType.value = undefined;
  selectedAccrualPeriod.value = null;
  reportAddRow.value = null;
}

async function refreshAfterMutation(nextPage = page.value) {
  events.emit('contract-accruals-changed', eventSource);
  await load(nextPage);
}

async function confirmAccrualChange() {
  const row = removal.value;

  if (saving.value || (!row && !chargingDeposit.value)) return;

  saving.value = true;
  actionError.value = '';

  try {
    if (row) {
      await api('/api/contracts/' + row.contract.id + '/accruals/' + row.id, { method: 'DELETE' });
      showNotice('Начисление удалено.');
    } else {
      const result = await api<{ amount: `${number}` }>(path.value + '/security-deposit', { method: 'POST' });

      showNotice('Начислен обеспечительный платёж ' + formatRubles(result.amount) + '.');
    }

    await refreshAfterMutation(row ? page.value : 1);
  } catch (e) {
    actionError.value = errorText(e);

    if (e instanceof ApiError && [403, 404, 409].includes(e.status)) await load();
  } finally {
    removal.value = null;
    chargingDeposit.value = false;
    saving.value = false;
  }
}

async function addAccrual() {
  if (saving.value || !canSubmitAccrual.value) return;

  saving.value = true;
  addAccrualError.value = '';
  const reportRow = reportAddRow.value;
  const endpoint = reportRow ? '/api/contracts/' + reportRow.id + '/accruals' : path.value;
  const nextPage = reportRow ? page.value : 1;

  try {
    await api(endpoint, {
      method: 'POST',
      body: JSON.stringify({ periodMonth: selectedAccrualPeriod.value, type: selectedAccrualType.value }),
    });
    closeAddAccrual();
    showNotice(DATA_SAVED_MESSAGE);
    await refreshAfterMutation(nextPage);
  } catch (e) {
    addAccrualError.value = e instanceof ApiError ? Object.values(e.errors)[0] || errorText(e) : errorText(e);

    if (e instanceof ApiError && [403, 404, 409].includes(e.status)) {
      await load(nextPage);

      if (!reportRow && !canSubmitAccrual.value) {
        const period = preferredPeriod(addablePeriods.value);

        if (period) selectedAccrualPeriod.value = period;
        else {
          actionError.value = addAccrualError.value;
          closeAddAccrual();
        }
      }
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

    for (const [key, value] of Object.entries(listQuery.value)) params.set(key, value);

    const result = await api<ContractAccrualList | ContractAccrualReport>(path.value + '?' + params, {
      signal: current.signal,
    });

    if (current.signal.aborted) return;

    const lastPage = Math.max(1, Math.ceil(result.total / result.pageSize));

    if (nextPage > lastPage) {
      await load(lastPage);

      return;
    }

    page.value = result.page;
    total.value = result.total;

    if (!('canAddAccrual' in result)) {
      reportRows.value = result.items;
      reportTotals.value = result.totals;

      return;
    }

    rows.value = result.items;
    debtTotals.value = result.totals;
    accruedPeriods.value = result.accruedPeriods ?? [];
    refreshPaymentPermissions();
    canRecordPayment.value = result.canRecordPayment;
    canAddAccrual.value = result.canAddAccrual;
    canChargeDeposit.value = result.canChargeDeposit;
    nextAccrualPeriod.value = result.nextAccrualPeriod;
    availableAccrualPeriods.value = result.availableAccrualPeriods;

    accrualPeriodsByType.value = result.accrualPeriodsByType;

    if (!registry.value) {
      securityBalance.value = result.securityBalance ?? null;
      emit('balanceChange', securityBalance.value, result.walletBalance);
    }

    canCorrect.value = result.canCorrect;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

defineExpose({ reload: load });

// Filters can change together, so load once per update and start at the first page.
watch(filterParams, () => void load(1));

function reloadAfterAccrualChange(source: symbol) {
  if (source !== eventSource) void load();
}

onMounted(() => {
  events.on('contract-accruals-changed', reloadAfterAccrualChange);
  void load();
});
onBeforeUnmount(() => {
  events.off('contract-accruals-changed', reloadAfterAccrualChange);
  controller?.abort();
  clearTimeout(expiryTimer);
});

const createAction = computed<TableCreateAction | undefined>(() => {
  if (!contract.value || props.accrualId || (!canAddAccrual.value && !canChargeDeposit.value)) return;

  const action = {
    label: 'Добавить начисление',
    mobileText: 'Начисление',
    text: 'Добавить начисление',
    variant: 'secondary' as const,
    disabled: loading.value || saving.value || !!error.value,
  };

  if (!canChargeDeposit.value) {
    return { ...action, run: openAddAccrual, disabled: action.disabled || !nextAccrualPeriod.value };
  }

  return {
    ...action,
    items: accrualCreationItems(
      canAddAccrual.value ? accrualPeriodsByType.value : undefined,
      (type) => openAddAccrual(null, type),
      () => { chargingDeposit.value = true; },
    ),
  };
});
const tableActions = computed<TableAction[]>(() => registry.value ? [
  {
    id: 'excel',
    type: 'export',
    endpoint: exportEndpoint.value,
    filename: props.debtReport ? 'debts.xlsx' : 'accruals.xlsx',
    label: props.mobileList && !props.debtReport ? 'Excel' : undefined,
    mobileLabel: props.mobileList && props.debtReport ? 'Excel' : undefined,
    disabled: loading.value || visibleExportColumns.value?.length === 0,
  },
] : []);
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку начислений"
    @action="load()"
  />
  <ReportNotice
    v-if="actionError && !action"
    :message="actionError"
  />
  <DataTable
    v-if="accrualReport"
    :preference-name="preferenceName"
    :rows="reportTableRows"
    :columns="reportColumns"
    :summary="reportSummary"
    :page="page"
    :total="total"
    :loading="loading"
    :error="!!error"
    :caption="caption"
    :show-filter-reset="filtersChanged"
    @reset-filters="resetFilters"
    filter-reset-label="Очистить фильтры"
    empty-text=""
    server-sorting
    @page-change="load"
  >
    <template #filters>
      <ContractAccrualFilters
        v-model:period-month="periodMonth"
        v-model:accrual-type="accrualType"
        v-model:renter-id="renterId"
        v-model:object-id="objectId"
        :periods="periods"
        :period-label="period"
        report
      >
        <div>
          <label class="form-check form-switch">
            <input
              v-model="noAccruals"
              type="checkbox"
              role="switch"
              class="form-check-input"
            />
            <span class="form-check-label">
              Нет начислений
            </span>
          </label>
        </div>
        <div>
          <label class="form-check form-switch">
            <input
              v-model="discountOnly"
              type="checkbox"
              role="switch"
              class="form-check-input"
            />
            <span class="form-check-label">
              Только со скидкой
            </span>
          </label>
        </div>
      </ContractAccrualFilters>
    </template>
    <template
      v-if="mobileList"
      #mobile="{ rows: items }"
    >
      <ul
        class="list-group list-group-flush list-group-sm"
        :aria-label="caption"
        :aria-busy="loading"
      >
        <DataListItem
          v-for="row in items"
          :key="row.id"
          :title="row.renterName"
          :to="reportContractRoute(row)"
        >
          <template #meta>
            <EntityPreviewBadge
              :to="reportContractRoute(row)"
              size="small"
              class="list-item-meta-badge flex-shrink-0"
              wrap
            >
              {{ row.contractNum }}
            </EntityPreviewBadge>
          </template>
          <div class="small text-secondary">
            {{ row.contractTypeName }}
          </div>
          <div class="small text-blue">
            {{ period(row.periodMonth) }}
          </div>
          <div
            v-if="row.rent"
            class="small text-break"
          >
            <span class="text-secondary">
              Аренда
            </span>
            <span :class="row.mobileRentAmountClass">
              <TableMoney :amount="row.rentAmount ?? row.rent.amount" />
              <template v-if="row.rentMatchesContract">
                руб.
              </template>
            </span>
            <template v-if="!row.rentMatchesContract">
              из <TableMoney :amount="row.contractAmount" /> руб.
            </template>
          </div>
          <div class="accrual-report-statuses small">
            <template v-if="!row.rent">
              <span class="text-secondary">
                Аренда:
              </span>
              <Badge
                size="small"
                color="red"
                wrap
              >
                Не начислена
              </Badge>
            </template>
            <template v-if="row.utilityRequired || row.utility">
              <span class="text-secondary">
                Коммуналка:
              </span>
              <Badge size="small"
                     :color="row.utilityBadge.color"
                     wrap>
                {{ row.utilityBadge.mobileText }}
              </Badge>
            </template>
          </div>
          <template #actions>
            <ActionMenu
              label="Действия"
              title="Открыть действия по начислениям для этого договора"
              variant="ghost-secondary"
              icon-only
              :items="row.actions"
              :disabled="loading || saving"
              floating
              @select="selectReportAction(row, $event)"
            />
          </template>
        </DataListItem>
      </ul>
    </template>
    <template
      v-if="mobileList && reportSummary"
      #mobileSummary
    >
      <MobileReportTotals
        :label="reportSummary.label"
        :fields="[
          { label: 'По договорам', ...reportSummary.values.contractAmount },
          { label: 'Начислено', ...reportSummary.values.rent },
          reportSummary.action,
        ]"
      />
    </template>
    <template #cell="{ row, column }">
      <EntityPreviewBadge
        v-if="column.key === 'contractNum'"
        :to="reportContractRoute(row)"
        wrap
      >
        {{ row.contractNum }}
      </EntityPreviewBadge>
      <div v-else-if="column.key === 'renterName'">
        <div>
          {{ row.renterName }}
        </div>
        <div class="text-secondary">
          {{ row.contractTypeName }}
        </div>
      </div>
      <Badge
        v-else-if="column.key === 'utility'"
        :color="row.utilityBadge.color"
      >
        {{ row.utilityBadge.text }}
      </Badge>
      <TableMoney
        v-else-if="column.key === 'contractAmount'"
        :amount="row.contractAmount"
      />
      <template v-else-if="column.key === 'rent'">
        <TableMoney
          v-if="row.rent"
          :amount="row.rentAmount ?? row.rent.amount"
          :class="row.rentAmountClass"
        />
        <template v-else>
          Не начислено
        </template>
      </template>
      <template v-else>
        {{ column.value?.(row) }}
      </template>
    </template>
    <template #rowActions="{ row }">
      <ActionMenu
        label="Действие"
        title="Открыть действия по начислениям для этого договора"
        variant="ghost-secondary"
        icon-only
        :items="row.actions"
        :disabled="loading || saving"
        floating
        @select="selectReportAction(row, $event)"
      />
    </template>
  </DataTable>
  <DataTable
    v-else
    :preference-name="preferenceName"
    :create-action="createAction"
    :rows="rows"
    :columns="columns"
    :initial-hidden-columns="initialHiddenColumns"
    :summary="debtSummary"
    :actions="tableActions"
    :page="page"
    :total="total"
    :loading="loading"
    :error="!!error"
    :caption="caption"
    :hide-heading="!!accrualId"
    :hide-pagination="!!accrualId"
    :show-filter-reset="filtersChanged"
    @reset-filters="resetFilters"
    filter-reset-label="Очистить фильтры"
    :empty-text="emptyText"
    @page-change="load"
    @columns-change="updateExportColumns"
  >
    <template
      v-if="!registry && !accrualId"
      #header
    >
      <Badge wrap>
        {{ monthlyPaymentLabel }}
      </Badge>
      <div
        v-if="securityBalance?.missing"
        class="alert alert-danger w-100 mb-0"
        role="alert"
      >
        <IconAlertTriangle
          class="alert-icon"
          aria-hidden="true"
        />
        <div>
          <strong>
            Обеспечительный платеж не начислен!
          </strong>
          Долг по договору {{ formatRubles(securityBalance.debt) }}
        </div>
      </div>
    </template>
    <template
      v-if="!accrualId"
      #filters
    >
      <ContractAccrualFilters
        v-if="registry"
        v-model:period-month="periodMonth"
        v-model:accrual-type="accrualType"
        v-model:renter-id="renterId"
        v-model:object-id="objectId"
        :periods="periods"
        :period-label="period"
      >
        <div>
          <label class="form-check form-switch">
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
        </div>
        <div>
          <label class="form-check form-switch">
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
      </ContractAccrualFilters>
      <ContractAccrualFilters
        v-else
        v-model:period-month="periodMonth"
        v-model:accrual-type="accrualType"
        :periods="accruedPeriods"
        :period-label="period"
        contract
      />
    </template>
    <template
      v-if="mobileList"
      #mobile="{ rows: items }"
    >
      <ul
        class="list-group list-group-flush list-group-sm"
        :aria-label="caption"
        :aria-busy="loading"
      >
        <ContractAccrualListItem
          v-for="row in items"
          :key="row.id"
          :accrual="row"
          :period="period(row.periodMonth, row.billingMonths)"
          :to="listAccrualRoute(row)"
          :within-contract="contract"
          :show-contract-type="debtReport"
          :show-due-date="debtReport || showPaymentDueDate"
        >
          <template #actions>
            <ActionMenu
              label="Действия"
              title="Открыть действия с начислением и его оплатой"
              variant="ghost-secondary"
              :items="accrualRowMenu(row)"
              :disabled="loading || saving"
              icon-only
              floating
              @select="selectAction(row, $event)"
            />
          </template>
        </ContractAccrualListItem>
      </ul>
    </template>
    <template
      v-if="debtReport && mobileList && debtSummary"
      #mobileSummary
    >
      <MobileReportTotals
        :label="debtSummary.label"
        :fields="[
          { label: 'Начислено', ...debtSummary.values.amount },
          { label: 'Оплачено', ...debtSummary.values.payment },
          { label: 'Долг', ...debtSummary.values.remainingAmount },
        ]"
      />
    </template>
    <template #cell="{ row, column }">
      <div v-if="column.key === 'renterName' && debtReport">
        <div>
          {{ row.renterName }}
        </div>
        <div class="text-secondary">
          {{ row.contractTypeName }}
        </div>
      </div>
      <template v-else-if="column.key === 'amount'">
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
          v-else-if="row.adjustment === 'holiday' && !debtReport"
          class="text-red fw-semibold"
        >
          КАНИКУЛЫ
        </div>
        <TableMoneyWithDetails
          v-else-if="row.adjustment === 'manual'"
          :amount="row.amount"
          details="Ручная корректировка"
        />
        <TableMoney
          v-else-if="row.adjustment !== 'discount'"
          :amount="row.amount"
        />
        <TableMoneyWithDetails
          v-else
          :amount="row.amount"
          :details="discountDetails(row.discount)"
          details-class="text-orange fw-semibold"
        >
          <template
            v-if="debtReport"
            #afterAmount
          >
            <ContractAccrualDueDate :accrual="row" />
          </template>
          <template #icon>
            <IconAlertTriangle
              :size="14"
              class="align-text-bottom"
              aria-hidden="true"
            />
          </template>
        </TableMoneyWithDetails>
        <ContractAccrualDueDate
          v-if="debtReport && row.adjustment !== 'discount'"
          :accrual="row"
        />
        <div
          v-if="row.isHoliday || (debtReport && row.adjustment === 'holiday')"
          class="small text-secondary"
        >
          Каникулы
        </div>
      </template>
      <template v-else-if="column.key === 'payment'">
        <Badge
          v-if="row.utility?.status === 'paid'"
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
        <TableMoneyWithDetails
          v-else-if="row.payment"
          :amount="row.payment.amount"
          :details="paymentDetails(row)"
        >
          <template #icon>
            <IconCircleCheck
              v-if="row.payment.fullyPaid"
              :size="14"
              class="align-text-bottom"
              aria-hidden="true"
            />
            <template v-else>
              <span class="visually-hidden">
                Частичная оплата
              </span>
              <IconAlertTriangle
                :size="14"
                class="align-text-bottom"
                aria-hidden="true"
              />
            </template>
          </template>
        </TableMoneyWithDetails>
        <template v-else>
          —
        </template>
      </template>
      <template v-else-if="column.key === 'remainingAmount'">
        <template v-if="row.utility">
          <template v-if="row.utility.status === 'cancelled'">
            —
          </template>
          <Badge
            v-else-if="row.utility.hasDebt"
            :color="utilityDebtColors[row.utility.status]"
          >
            Да
          </Badge>
          <Badge
            v-else
            color="green"
          >
            Нет
          </Badge>
        </template>
        <Badge
          v-else-if="compareDecimal(row.debtAmount, '0') === 0"
          color="green"
        >
          Нет
        </Badge>
        <TableMoney
          v-else
          :amount="row.debtAmount"
          :class="{ 'table-money-negative': debtReport }"
        />
      </template>
      <EntityPreviewBadge
        v-else-if="column.key === 'contract'"
        :to="{ path: '/contracts/' + row.contract.id, query: { tab: 'accruals' } }"
        wrap
      >
        {{ row.contract.contractNum }}
      </EntityPreviewBadge>
      <template v-else>
        {{ column.value?.(row) }}
      </template>
    </template>
    <template #rowActions="{ row }">
      <ActionMenu
        label="Действия"
        title="Открыть действия с начислением и его оплатой"
        variant="ghost-secondary"
        icon-only
        :items="accrualRowMenu(row)"
        :disabled="loading || saving"
        floating
        @select="selectAction(row, $event)"
      />
    </template>
  </DataTable>
  <FormModal
    v-if="selectedAccrualPeriod !== null"
    :title="addAccrualTitle"
    compact
    :busy="saving"
    @close="closeAddAccrual"
  >
    <form @submit.prevent="addAccrual">
      <div class="modal-body">
        <ReportNotice
          v-if="addAccrualError"
          :message="addAccrualError"
        />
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
            v-for="option in addablePeriods"
            :key="option"
            :value="option"
          >
            {{ period(option, contractBillingMonths) }}
          </option>
        </select>
      </div>
      <div class="modal-footer justify-content-between">
        <button
          type="submit"
          class="btn btn-info"
          :disabled="saving || !canSubmitAccrual"
          title="Создать начисление за выбранный период"
        >
          ОК
        </button>
        <button
          type="button"
          class="btn ms-auto"
          :disabled="saving"
          @click="closeAddAccrual"
        >
          Закрыть
        </button>
      </div>
    </form>
  </FormModal>
  <ConfirmModal
    v-if="removal"
    title="Удалить начисление"
    :message="removalMessage"
    :busy="saving"
    @confirm="confirmAccrualChange"
    @cancel="removal = null"
  />
  <ConfirmModal
    v-if="chargingDeposit"
    title="Начислить обеспечительный платёж"
    message="Начислить обеспечительный платёж в сумме, указанной в договоре?"
    variant="info"
    :busy="saving"
    @confirm="confirmAccrualChange"
    @cancel="chargingDeposit = false"
  />
  <ConfirmModal
    v-if="utilityCancellation"
    title="Отменить начисление"
    variant="info"
    :message="'Отменить начисление коммуналки за ' + period(utilityCancellation.periodMonth) + '?'"
    :busy="saving"
    @confirm="submitUtility(utilityCancellation, 'cancelled')"
    @cancel="utilityCancellation = null"
  />
  <ContractAccrualActionModal
    v-if="action"
    :action="action"
    :period="period(action.row.periodMonth, action.row.billingMonths)"
    :draft="draft"
    :saving="saving"
    :error="actionError"
    @save="submitModal"
    @close="close"
  />
  <ContractAccrualPaymentsModal
    v-else-if="canRecordPayment && paymentsAccrual"
    :period="period(paymentsAccrual.periodMonth, paymentsAccrual.billingMonths)"
    :security-deposit="paymentsAccrual.isSecurityDeposit"
    :payments="paymentsAccrual.payments"
    :deletable-payments="deletablePayments(paymentsAccrual)"
    @request-delete="selectPaymentForDeletion"
    @close="paymentsAccrualId = null"
  />
</template>

<style scoped>
.accrual-report-statuses {
  display: grid;
  grid-template-columns: max-content minmax(0, 1fr);
  align-items: center;
  justify-items: start;
  gap: 4px 8px;
  margin-block: 2px;
}
</style>
