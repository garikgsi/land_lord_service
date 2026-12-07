<script setup lang="ts">
import Badge from './ui/Badge.vue';
import { computed } from 'vue';
import { useAuthStore } from '../store/auth';
import DataTable from './ui/DataTable.vue';
import TableMoney from './ui/TableMoney.vue';
import { contractStatusColors, contractStatusLabels } from '../store/contracts';
import type { ContractTableProps, ContractTableRow } from '../types/components/ContractTable';
import type { TableColumn, TableSort } from '../types/components/ui/DataTable';

const auth = useAuthStore();
const deleteEndpoint = computed(() =>
  auth.canManageRentalRegistry ? '/api/contracts' : undefined,
);
const props = defineProps<ContractTableProps>();
const showDeleted = defineModel<boolean>('showDeleted', { default: false });
const emit = defineEmits<{ pageChange: [page: number]; sortChange: [value: TableSort | null]; deleted: []; restored: []; visibilityChanged: [] }>();
const rows = computed<ContractTableRow[]>(() =>
  props.items.map((record) => ({
    ...record,
    period: record.contractDate + ' — ' + record.effectiveEnd,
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
  { key: 'status', label: 'Статус' },
];

function deletable(row: ContractTableRow) {
  return !row.isSigned;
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
    :create-action="createAction"
    v-model:show-deleted="showDeleted"
    @visibility-changed="emit('visibilityChanged')"
    @restored="emit('restored')"
    :delete-endpoint="deleteEndpoint"
    :delete-allowed="deletable"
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
    @sort-change="emit('sortChange', $event)"
  >
    <template
      v-if="$slots.filters"
      #filters
    >
      <slot name="filters">
      </slot>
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
      <Badge
        v-else-if="column.key === 'status'"
        :color="row.statusColor"
      >
        {{ row.statusLabel }}
      </Badge>
    </template>
  </DataTable>
</template>
