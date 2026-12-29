<script setup lang="ts">
import { formatDate } from '../use/dateFormat';
import useCreateNavigation from '../use/createNavigation';
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { IconPencil } from '@tabler/icons-vue';
import ActionMenu from './ui/ActionMenu.vue';
import DataTable from './ui/DataTable.vue';
import TableMoney from './ui/TableMoney.vue';
import { entityColor } from '../store/colors';
import Badge from './ui/Badge.vue';
import ContractActions from './ContractActions.vue';
import { useAuthStore } from '../store/auth';
import { contractSigningLabel, contractStatusColors, contractStatusLabels } from '../store/contracts';
import type { Contract } from '../types/models/Contract';
import type {
  LegalContractRow,
  RentalContractsTableProps,
} from '../types/components/LegalDashboard';
import type { TableColumn } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const router = useRouter();
const editItems = [{ value: 'edit', label: 'Изменить', icon: IconPencil }] as const;
const props = withDefaults(defineProps<RentalContractsTableProps>(), { showObject: true });
const emit = defineEmits<{
  pageChange: [page: number];
  resetFilters: [];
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
    statusLabel: item.isSigned ? contractStatusLabels[item.status] : contractSigningLabel,
    statusColor: item.isSigned ? contractStatusColors[item.status] : 'orange',
    paymentLabel: item.monthlyPayment,
    expiryLabel: formatDate(item.effectiveEnd),
    indexationLabel: formatDate(item.attentionDates?.indexation ?? item.increaseDate),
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
]);

function rowRoute(row: LegalContractRow) {
  return '/contracts/' + row.id;
}

function renterTitleClass(row: LegalContractRow) {
  const color = row.isSigned && row.status === 'active' ? 'text-green' : 'text-red';

  return 'list-group-item-status-title ' + color;
}
</script>

<template>
  <DataTable
    :preference-name="preferenceName"
    :mobile-list="mobileList"
    :mobile-title="(row) => row.renterLabel"
    :mobile-title-class="renterTitleClass"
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
    :empty-text="emptyText ?? 'Договоров пока нет.'"
    :show-filter-reset="showFilterReset"
    @reset-filters="emit('resetFilters')"
    @page-change="emit('pageChange', $event)"
  >
    <template
      v-if="$slots.header"
      #header
    >
      <slot name="header">
      </slot>
    </template>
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
        v-if="row.contractType.usesArea"
        color="blue"
        class="list-item-meta-badge flex-shrink-0"
        size="small"
        wrap
      >
        {{ row.squareLabel.replace('.', ',') }}&nbsp;м²
      </Badge>
    </template>
    <template
      v-if="mobileList"
      #mobileDetails="{ row }"
    >
      <div>
        {{ row.contractType.name }}<template v-if="row.expiryLabel !== '—'">
          · до
          <span :class="{ 'text-orange': row.expiryAttention, 'text-blue': !row.expiryAttention }">
            {{ row.expiryLabel }}
          </span>
        </template>
      </div>
      <Badge
        v-if="!row.isSigned"
        :color="row.statusColor"
        size="small"
        wrap
      >
        {{ row.statusLabel }}
      </Badge>
      <div class="d-flex flex-wrap align-items-baseline gap-1 fs-5">
        <span class="text-nowrap">
          <TableMoney :amount="row.paymentLabel" />&nbsp;руб.
          <span
            v-if="showPaymentDueDate && row.paymentDueDate"
            class="d-block small text-secondary"
          >
            Оплатить до {{ formatDate(row.paymentDueDate) }}
          </span>
        </span>
        <span
          v-if="row.indexationLabel !== '—' && row.increasePercent !== null"
          class="ms-auto text-end text-green text-nowrap"
        >
          +{{ row.increasePercent.replace('.', ',') }}% {{ row.indexationLabel }}
        </span>
      </div>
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
      <div v-else-if="column.key === 'renterLabel' && !showObject">
        <div>
          {{ row.renterLabel }}
        </div>
        <div class="text-secondary">
          {{ row.contractType.name }}
        </div>
      </div>
      <template v-else-if="column.key === 'squareLabel'">
        <template v-if="row.contractType.usesArea">
          {{ row.squareLabel }}
        </template>
      </template>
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
      <template v-else-if="column.key === 'paymentLabel'">
        <TableMoney :amount="row.paymentLabel" />
        <div
          v-if="showPaymentDueDate && row.paymentDueDate"
          class="small text-secondary"
        >
          Оплатить до {{ formatDate(row.paymentDueDate) }}
        </div>
      </template>
      <template v-else>
        {{ column.value?.(row) ?? row[column.key as keyof LegalContractRow] }}
      </template>
    </template>
    <template
      v-if="showActions"
      #rowActions="{ row }"
    >
      <ContractActions
        v-if="row.isSigned && auth.canManageRentalRegistry"
        :contract="row"
        table
        @updated="emit('updated', $event)"
      />
      <ActionMenu
        v-else
        label="Действия"
        variant="ghost-secondary"
        :items="editItems"
        :disabled="!auth.canManageRentalRegistry"
        icon-only
        floating
        @select="router.push(fromTable(rowRoute(row)))"
      />
    </template>
  </DataTable>
</template>

<style>
.rental-contract-status {
  min-width: 9rem;
}
</style>
