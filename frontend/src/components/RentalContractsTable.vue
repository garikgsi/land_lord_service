<script setup lang="ts">
import useCreateNavigation from '../use/createNavigation';
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import DataTable from './ui/DataTable.vue';
import TableMoney from './ui/TableMoney.vue';
import { entityColor } from '../store/colors';
import Badge from './ui/Badge.vue';
import ContractActions from './ContractActions.vue';
import { useAuthStore } from '../store/auth';
import { contractStatusColors, contractStatusLabels } from '../store/contracts';
import type { Contract } from '../types/models/Contract';
import type {
  LegalContractRow,
  RentalContractsTableProps,
} from '../types/components/LegalDashboard';
import type { TableColumn, TableSort } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const props = withDefaults(defineProps<RentalContractsTableProps>(), { showObject: true });
const emit = defineEmits<{
  pageChange: [page: number]; sortChange: [value: TableSort | null];
  updated: [contract: Contract];
  preview: [contract: Contract];
}>();
const previewRow = computed(() =>
  props.preview ? (row: LegalContractRow) => emit('preview', row) : undefined,
);
const recordRoute = computed(() => (props.preview ? undefined : rowRoute));
const auth = useAuthStore();
const rows = computed<LegalContractRow[]>(() =>
  props.items.map((item, index) => ({
    ...item,
    showObject: index === 0 || props.items[index - 1].space.object.id !== item.space.object.id,
    objectLabel: item.space.object.name,
    renterLabel: item.renter.name,
    squareLabel: item.space.square,
    statusLabel: contractStatusLabels[item.status],
    statusColor: contractStatusColors[item.status],
    paymentLabel: item.monthlyPayment,
    expiryLabel: item.effectiveEnd.split('-').reverse().join('.'),
    indexationLabel:
      (item.attentionDates?.indexation ?? item.increaseDate)?.split('-').reverse().join('.') ?? '—',
    expiryAttention: !!item.attentionDates?.expiry,
    indexationAttention: !!item.attentionDates?.indexation,
    percentLabel:
      item.increasePercent === null ? '—' : item.increasePercent.replace('.', ',') + ' %',
  })),
);
const columns = computed<TableColumn<LegalContractRow>[]>(() => [
  ...(props.showObject ? [{ key: 'objectLabel' as const, label: 'Объект' }] : []),
  { key: 'renterLabel', label: 'Арендатор' },
  { key: 'squareLabel', label: 'Площадь, м²' },
  { key: 'paymentLabel', label: 'Аренда в месяц, руб', class: 'text-end' },
  { key: 'expiryLabel', label: 'Конец договора' },
  { key: 'indexationLabel', label: 'Индексация' },
  { key: 'percentLabel', label: '% индексации' },
  { key: 'statusLabel', label: 'Статус', class: 'rental-contract-status' },
  ...(props.showActions && auth.canManageRentalRegistry
    ? [{ key: 'actions' as const, label: 'Действия' }]
    : []),
]);

function rowRoute(row: LegalContractRow) {
  return '/contracts/' + row.id;
}
</script>

<template>
  <DataTable
    :create-action="createAction"
    :rows="rows"
    :columns="columns"
    :caption="caption"
    :hide-heading="hideHeading"
    :loading="loading"
    :error="error"
    :total="total"
    :page="page"
    :row-route="recordRoute"
    :row-action="previewRow"
    empty-text="Договоров пока нет."
    @page-change="emit('pageChange', $event)"
    @sort-change="emit('sortChange', $event)"
  >
    <template
      v-if="$slots.header"
      #header
    >
      <slot name="header">
      </slot>
    </template>
    <template #cell="{ row, column }">
      <Badge
        v-if="column.key === 'objectLabel'"
        :entity-color="entityColor(row.landLord.color)"
        :class="{ 'd-md-none': !row.showObject }"
        wrap
      >
        {{ row.objectLabel }}
      </Badge>
      <Badge
        v-else-if="column.key === 'expiryLabel' && row.expiryAttention"
        color="orange"
      >
        {{ row.expiryLabel }}
      </Badge>
      <Badge
        v-else-if="column.key === 'indexationLabel' && row.indexationAttention"
        color="orange"
      >
        {{ row.indexationLabel }}
      </Badge>
      <Badge
        v-else-if="column.key === 'statusLabel'"
        :color="row.statusColor"
        wrap
      >
        {{ row.statusLabel }}
      </Badge>
      <TableMoney
        v-else-if="column.key === 'paymentLabel'"
        :amount="row.paymentLabel"
      />
      <ContractActions
        v-else-if="column.key === 'actions' && row.isSigned"
        :contract="row"
        table
        @updated="emit('updated', $event)"
      />
      <RouterLink
        v-else-if="column.key === 'actions'"
        :to="fromTable('/contracts/' + row.id)"
        class="btn btn-outline-secondary"
        title="Открыть договор для редактирования"
      >
        Изменить
      </RouterLink>
      <template v-else>
        {{ column.value?.(row) ?? row[column.key as keyof LegalContractRow] }}
      </template>
    </template>
  </DataTable>
</template>

<style>
.rental-contract-status {
  min-width: 9rem;
}
</style>
