<script setup lang="ts">
import { formatDate } from '../use/dateFormat';
import Badge from './ui/Badge.vue';
import { computed, nextTick, ref, shallowRef } from 'vue';
import ContractActions from './ContractActions.vue';
import { showNotice } from '../use/notice';
import { DATA_SAVED_MESSAGE } from '../messages';
import { useAuthStore } from '../store/auth';
import DataTable from './ui/DataTable.vue';
import TableMoney from './ui/TableMoney.vue';
import { contractActionItems, contractStatusColors, contractStatusLabels } from '../store/contracts';
import type { ContractAction } from '../types/components/ContractActions';
import type { ContractTableProps, ContractTableRow } from '../types/components/ContractTable';
import type { TableColumn, TableRowAction } from '../types/components/ui/DataTable';

const auth = useAuthStore();
const deleteEndpoint = computed(() =>
  auth.canManageRentalRegistry ? '/api/contracts' : undefined,
);
const props = defineProps<ContractTableProps>();
const emit = defineEmits<{ pageChange: [page: number]; resetFilters: []; deleted: []; restored: []; updated: [] }>();
const selectedContract = shallowRef<ContractTableRow>();
const actions = ref<InstanceType<typeof ContractActions> | null>(null);
const showContractMenu = computed(() => props.mobileList && auth.canManageRentalRegistry);
const rows = computed<ContractTableRow[]>(() =>
  props.items.map((record) => ({
    ...record,
    period: formatDate(record.contractDate) + ' — ' + formatDate(record.effectiveEnd),
    payment: record.monthlyPayment,
    statusLabel: contractStatusLabels[record.status],
    statusColor: contractStatusColors[record.status],
  })),
);
const columns: TableColumn<ContractTableRow>[] = [
  { key: 'contractNum', label: 'Договор' },
  { key: 'space', label: 'Объект / помещение' },
  { key: 'renter', label: 'Арендатор' },
  { key: 'period', label: 'Период аренды' },
  { key: 'payment', label: 'Аренда руб/мес.', class: 'text-end' },
  { key: 'paymentDueDate', label: 'Оплатить до', sortable: false },
  { key: 'status', label: 'Статус' },
];

function deletable(row: ContractTableRow) {
  return !row.isSigned;
}

function canAct(row: ContractTableRow) {
  return showContractMenu.value && row.isSigned && !row.isDeleted;
}

function contractMenu(row: ContractTableRow): TableRowAction[] {
  if (!canAct(row)) return [];

  return contractActionItems.map((item) => ({
    ...item,
    run: () => openAction(row, item.value),
  }));
}

async function openAction(row: ContractTableRow, action: ContractAction) {
  if (props.loading || !canAct(row) || actions.value?.busy) return;

  selectedContract.value = row;
  await nextTick();
  actions.value?.open(action);
}

function actionUpdated() {
  selectedContract.value = undefined;
  showNotice(DATA_SAVED_MESSAGE);
  emit('updated');
}

function rowRoute(row: ContractTableRow) {
  return '/contracts/' + row.id;
}

function rowLabel(row: ContractTableRow) {
  return 'Открыть договор ' + row.contractNum;
}
</script>

<template>
  <DataTable
    :preference-name="preferenceName"
    :create-action="createAction"
    :mobile-list="mobileList"
    :show-filter-reset="showFilterReset"
    @reset-filters="emit('resetFilters')"
    @restored="emit('restored')"
    :delete-endpoint="deleteEndpoint"
    :delete-allowed="deletable"
    :row-menu="contractMenu"
    row-menu-label="Действия с договором"
    @deleted="emit('deleted')"
    :rows="rows"
    :columns="columns"
    caption="Договоры"
    hide-heading
    :total="total"
    :page="page"
    :loading="loading"
    :error="error"
    :row-route="rowRoute"
    :row-label="rowLabel"
    empty-text="Договоров пока нет."
    @page-change="emit('pageChange', $event)"
  >
    <template
      v-if="$slots.filters"
      #filters
    >
      <slot name="filters">
      </slot>
    </template>
    <template
      v-if="mobileList"
      #mobileMeta="{ row }"
    >
      <Badge
        :color="row.statusColor"
        class="contract-list-status flex-shrink-0"
        size="small"
        wrap
      >
        {{ row.statusLabel }}
      </Badge>
    </template>
    <template
      v-if="mobileList"
      #mobileDetails="{ row }"
    >
      <div>
        {{ row.space.object.name }} · {{ row.renter.name }} · {{ row.contractType.name }}
      </div>
      <div class="d-flex column-gap-2">
        <span class="contract-list-value">
          <TableMoney :amount="row.payment" />
          руб.
        </span>
        <span
          v-if="row.status !== 'cancelled'"
          class="contract-list-value ms-auto text-end text-blue"
        >
          {{ row.period }}
        </span>
      </div>
      <div
        v-if="row.paymentDueDate"
        class="small text-secondary"
      >
        Оплатить до {{ formatDate(row.paymentDueDate) }}
      </div>
    </template>
    <template #cell="{ row, column }">
      <template v-if="column.key === 'contractNum'">
        <div class="fw-semibold">
          {{ row.contractNum }}
        </div>
        <div class="text-secondary small">
          {{ row.contractType.name }}
        </div>
      </template>
      <template v-else-if="column.key === 'space'">
        <div class="fw-semibold">
          {{ row.space.object.name }}
        </div>
        <div class="text-secondary small">
          {{ row.space.name }}
        </div>
      </template>
      <template v-else-if="column.key === 'renter'">
        {{ row.renter.name }}
      </template>
      <template v-else-if="column.key === 'period'">
        {{ row.period }}
      </template>
      <TableMoney
        v-else-if="column.key === 'payment'"
        :amount="row.payment"
      />
      <template v-else-if="column.key === 'paymentDueDate'">
        {{ formatDate(row.paymentDueDate) }}
      </template>
      <Badge
        v-else-if="column.key === 'status'"
        :color="row.statusColor"
      >
        {{ row.statusLabel }}
      </Badge>
    </template>
  </DataTable>
  <ContractActions
    v-if="selectedContract"
    ref="actions"
    :contract="selectedContract"
    hide-menu
    @updated="actionUpdated"
  />
</template>

<style scoped>
.contract-list-status {
  max-inline-size: 50%;
}
.contract-list-value {
  min-inline-size: 0;
}
</style>
