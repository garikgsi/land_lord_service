<script setup lang="ts" generic="T extends TableRecord">
import { computed, onMounted, shallowRef, ref } from 'vue';
import { useAuthStore } from '../../store/auth';
import { IconArrowsSort, IconPlus, IconRestore, IconSortAscending, IconSortDescending, IconTrash } from '@tabler/icons-vue';
import Pagination from './Pagination.vue';
import DataTableColumns from './DataTableColumns.vue';
import DataTableActions from './DataTableActions.vue';
import { sortTableRows } from '../../use/tableSort';
import DeleteConfirmModal from './DeleteConfirmModal.vue';
import useApi from '../../use/api';
import useCreateNavigation from '../../use/createNavigation';
import { useRouter } from 'vue-router';
import type {
  DataTableProps,
  DataTableSlots,
  TableColumn,
  TableRecord,
  TableSort,
} from '../../types/components/ui/DataTable';

const props = withDefaults(defineProps<DataTableProps<T>>(), {
  page: 1,
  pageSize: 20,
  clientPagination: undefined,
  emptyText: 'Записи не найдены.',
  actions: () => [],
});
const showDeleted = defineModel<boolean>('showDeleted', { default: false });
const auth = useAuthStore();
const emit = defineEmits<{
  pageChange: [page: number];
  deleted: [row: T];
  restored: [];
  visibilityChanged: [];
  sortChange: [value: TableSort | null];
  columnsChange: [keys: string[]];
}>();

const slots = defineSlots<DataTableSlots<T>>();
const router = useRouter();
const { fromTable } = useCreateNavigation();
const selected = shallowRef<T | null>(null);
const deleting = ref(false);
const restoring = ref(false);
const restoreError = ref('');
const canRestore = computed(() => auth.isAdmin && !!props.deleteEndpoint);
const deletedRibbon = computed(() => showDeleted.value
  ? { color: 'bg-red', label: 'Скрыть удаленные' }
  : { color: 'bg-secondary', label: 'Показывать удаленные' },
);
const createButtonClass = computed(() => [
  'btn-' + (props.createAction?.variant ?? 'primary'),
  { 'list-add-button': !props.createAction?.text },
]);
const hasActions = computed(() => !!props.createAction || props.actions.length > 0);
const sort = ref<TableSort | null>(null);
const hiddenColumns = ref<string[]>([...(props.initialHiddenColumns ?? [])]);
const columnsHeadingKey = Symbol();
const dataColumns = computed(() => props.columns.filter((column) => column.key !== 'actions'));
const visibleColumns = computed(() => {
  const hidden = hiddenColumns.value;
  const visible = props.columns.filter((column) => !hidden.includes(column.key));

  return visible.some((column) => column.key !== 'actions') || !dataColumns.value.length ? visible : props.columns;
});
const summaryCells = computed(() => {
  const values = props.summary?.values;

  if (!values) return [];

  const cells = visibleColumns.value.map((column, index) => {
    const summary = values[column.key];
    const value = typeof summary === 'string' ? summary : summary?.value;
    const first = index === 0;

    return {
      key: column.key,
      value,
      valueClass: typeof summary === 'object' ? summary.valueClass : undefined,
      first,
      dataLabel: value === undefined ? undefined : column.label,
      classes: [
        column.class,
        {
          'data-table-primary': first && value === undefined,
          'data-table-summary-empty': !first && value === undefined,
        },
      ],
    };
  });

  const hasActionSummary = hasRowActions() && !!props.summary?.action;

  return hasActionSummary || cells.some(({ value }) => value !== undefined) ? cells : [];
});
const summaryActionLabel = computed(() => {
  const action = props.summary?.action;

  return action ? action.label + ' ' + action.value : undefined;
});
const columnOptions = computed(() => {
  const visible = new Set(visibleColumns.value.map((column) => column.key));
  const visibleData = dataColumns.value.filter((column) => visible.has(column.key)).length;

  return dataColumns.value.map((column) => ({
    key: column.key,
    label: column.label,
    visible: visible.has(column.key),
    canHide: !visible.has(column.key) || visibleData > 1,
  }));
});
const sortableColumns = computed(() => visibleColumns.value.filter(isSortable));
const headers = computed(() => visibleColumns.value.map((column) => {
  const direction = sort.value?.key === column.key ? sort.value.direction : undefined;

  return {
    key: column.key,
    column,
    sortable: isSortable(column),
    ariaSort: direction === 'asc' ? 'ascending' as const : direction === 'desc' ? 'descending' as const : undefined,
    icon: direction === 'asc' ? IconSortAscending : direction === 'desc' ? IconSortDescending : IconArrowsSort,
  };
}));

function hasRowActions(): boolean {
  return !!(props.deleteEndpoint || slots.rowActions);
}

function headerCells() {
  const cells = hasRowActions()
    ? [...headers.value, {
        key: 'row-actions',
        column: { key: 'actions', label: 'Действия', class: 'w-1' },
        sortable: false,
        ariaSort: undefined,
        icon: undefined,
      } as const]
    : headers.value;

  return cells.map((cell, index) => {
    const showColumnMenu = index === cells.length - 1 && columnOptions.value.length > 0;

    return { ...cell, key: showColumnMenu ? columnsHeadingKey : cell.key, showColumnMenu };
  });
}

function columnCount(): number {
  return visibleColumns.value.length + (hasRowActions() ? 1 : 0);
}

function toggleDeleted() {
  localPage.value = 1;
  showDeleted.value = !showDeleted.value;
  restoreError.value = '';
  emit('visibilityChanged');
}

async function restore(row: T) {
  if (!canRestore.value || restoring.value) return;

  restoring.value = true;
  restoreError.value = '';

  try {
    await api(props.deleteEndpoint + '/' + row.id + '/restore', { method: 'POST' });
    emit('restored');
  } catch (error) {
    restoreError.value = errorText(error);
  } finally {
    restoring.value = false;
  }
}

const deleteError = ref('');
const { api, errorText } = useApi();
const localPage = ref(1);
const clientPagination = computed(() => props.clientPagination ?? props.total === undefined);
const totalCount = computed(() =>
  clientPagination.value ? props.rows.length : (props.total ?? 0),
);
const pages = computed(() => Math.max(1, Math.ceil(totalCount.value / props.pageSize)));
const currentPage = computed(() =>
  clientPagination.value ? Math.min(localPage.value, pages.value) : props.page,
);
const visibleRows = computed(() => {
  if (!clientPagination.value) return props.rows;

  const column = sortableColumns.value.find((candidate) => candidate.key === sort.value?.key);
  const rows = column && sort.value && !props.serverSorting ? sortTableRows(props.rows, column, sort.value.direction) : props.rows;

  return rows.slice((currentPage.value - 1) * props.pageSize, currentPage.value * props.pageSize);
});
const selectedName = computed(() =>
  selected.value && 'name' in selected.value
    ? String(selected.value.name)
    : selected.value && 'contractNum' in selected.value
      ? String(selected.value.contractNum)
      : String(selected.value?.id ?? ''),
);

function requestDelete(row: T) {
  selected.value = row;
  deleteError.value = '';
}

function cancelDelete() {
  if (!deleting.value) selected.value = null;
}

async function remove() {
  if (!selected.value || !props.deleteEndpoint || deleting.value) return;

  const row = selected.value;

  deleting.value = true;
  deleteError.value = '';

  try {
    await api(props.deleteEndpoint + '/' + row.id, { method: 'DELETE' });
    selected.value = null;
    emit('deleted', row);
  } catch (e) {
    deleteError.value = errorText(e);
  } finally {
    deleting.value = false;
  }
}

const emptyMessage = computed(() =>
  props.error ? 'Не удалось загрузить данные.' : props.emptyText,
);
const showEmptyRow = computed(() => !props.rows.length && (!!emptyMessage.value || !!slots.empty));
const tableRows = computed(() =>
  visibleRows.value.map((record) => ({
    record,
    key: record.id,
    clickable: !!(props.rowRoute || props.rowAction) && !props.loading && !record.isDeleted,
    tabIndex: (props.rowRoute || props.rowAction) && !props.loading && !record.isDeleted ? 0 : undefined,
    label:
      !record.isDeleted && (props.rowRoute || props.rowAction)
        ? (props.rowLabel?.(record) ?? 'Открыть карточку записи')
        : undefined,
  })),
);

function changePage(value: number) {
  if (props.loading || value < 1 || value > pages.value) return;

  if (clientPagination.value) localPage.value = value;
  else emit('pageChange', value);
}

function isSortable(column: TableColumn<T>) {
  return column.sortable !== false && column.key !== 'actions';
}

function updateSort(value: TableSort | null) {
  if (value && !sortableColumns.value.some((column) => column.key === value.key)) return;

  sort.value = value;
  localPage.value = 1;
  emit('sortChange', value);
}

function sortBy(column: TableColumn<T>) {
  if (sort.value?.key !== column.key) {
    updateSort({ key: column.key, direction: 'asc' });
  } else {
    updateSort(sort.value.direction === 'asc' ? { key: column.key, direction: 'desc' } : null);
  }
}

onMounted(() => {
  if (hiddenColumns.value.length) {
    emit('columnsChange', visibleColumns.value.map((column) => column.key));
  }
});

function updateColumns(hidden: string[]) {
  hiddenColumns.value = hidden;

  if (sort.value && hidden.includes(sort.value.key)) updateSort(null);

  emit('columnsChange', visibleColumns.value.map((column) => column.key));
}

function toggleColumn(key: string) {
  const column = columnOptions.value.find((option) => option.key === key);

  if (!column?.canHide) return;

  updateColumns(column.visible
    ? [...hiddenColumns.value, key]
    : hiddenColumns.value.filter((hidden) => hidden !== key));
}

function cellValue(row: T, column: TableColumn<T>) {
  if (column.value) return column.value(row);

  if (column.key === 'actions') return '';

  const value = row[column.key];

  return value === null || value === undefined ? '' : String(value);
}

function openRow(row: T) {
  if (props.loading || row.isDeleted) return;

  if (props.rowAction) {
    props.rowAction(row);

    return;
  }

  if (!props.rowRoute) return;

  void router.push(fromTable(props.rowRoute(row)));
}

function rowClicked(event: MouseEvent, row: T) {
  if (
    event.defaultPrevented ||
    event.button !== 0 ||
    event.ctrlKey ||
    event.metaKey ||
    event.altKey
  )
    return;

  const target = event.target;

  if (
    target instanceof Element &&
    target.closest(
      'a, button, input, select, textarea, label, summary, [role="button"], [role="link"], [contenteditable="true"], [data-table-action]',
    )
  )
    return;

  if (window.getSelection()?.toString()) return;

  openRow(row);
}

function hasHeading() {
  return !!slots.header || (!props.hideHeading && !slots.filters);
}

function rowKeydown(event: KeyboardEvent, row: T) {
  if (event.target !== event.currentTarget || !['Enter', ' '].includes(event.key)) return;

  event.preventDefault();
  openRow(row);
}
</script>

<template>
  <div
    v-if="hasHeading() || $slots.filters || hasActions || canRestore"
    class="card-header data-table-header"
    :class="{ 'data-table-header--restorable': canRestore }"
  >
    <div
      v-if="hasHeading()"
      class="data-table-header-content"
    >
      <slot name="header">
        <h2 class="card-title">
          {{ caption }}
        </h2>
      </slot>
    </div>
    <div
      v-if="$slots.filters || hasActions"
      class="data-table-toolbar"
    >
      <div
        v-if="$slots.filters"
        class="data-table-filter-area"
      >
        <slot name="filters">
        </slot>
      </div>
      <div
        v-if="hasActions"
        class="data-table-actions"
      >
        <RouterLink
          v-if="createAction && 'to' in createAction"
          :to="createAction.to"
          class="btn"
          :class="createButtonClass"
          :aria-label="createAction.label"
          :title="createAction.label"
        >
          <IconPlus
            :size="18"
            aria-hidden="true"
          />
          <span class="list-add-label">
            Добавить
          </span>
        </RouterLink>
        <button
          v-else-if="createAction"
          type="button"
          class="btn"
          :class="createButtonClass"
          :aria-label="createAction.label"
          :title="createAction.label"
          :disabled="createAction.disabled"
          @click="createAction.run()"
        >
          <IconPlus
            :size="18"
            aria-hidden="true"
          />
          <span v-if="createAction.text">
            {{ createAction.text }}
          </span>
          <span
            v-else
            class="list-add-label"
          >
            Добавить
          </span>
        </button>
        <DataTableActions
          v-if="actions.length"
          :actions="actions"
        />
      </div>
    </div>
    <button
      v-if="canRestore"
      type="button"
      class="ribbon data-table-deleted-ribbon"
      :class="deletedRibbon.color"
      :aria-label="deletedRibbon.label"
      :title="deletedRibbon.label"
      :disabled="loading || deleting || restoring"
      @click="toggleDeleted"
    >
      <span
        class="data-table-deleted-ribbon-label"
        aria-hidden="true"
      >
        {{ deletedRibbon.label }}
      </span>
      <IconTrash
        class="icon"
        aria-hidden="true"
      />
    </button>
  </div>
  <ReportNotice
    v-if="restoreError"
    :message="restoreError"
  />
  <div class="table-responsive data-table-container">
    <table
      class="table table-vcenter card-table data-table"
      :class="{ 'data-table-with-column-options': columnOptions.length }"
      :aria-busy="loading"
      role="table"
    >
      <caption class="visually-hidden caption-top">
        {{ caption }}
      </caption>
      <thead role="rowgroup">
        <tr role="row">
          <th
            v-for="{ key, column, sortable, ariaSort, icon, showColumnMenu } in headerCells()"
            :key="key"
            scope="col"
            role="columnheader"
            :class="[column.class, { 'data-table-options-heading': showColumnMenu }]"
            :aria-sort="ariaSort"
          >
            <div class="data-table-heading-cell">
              <button
                v-if="sortable"
                type="button"
                class="data-table-sort"
                :title="'Изменить сортировку по столбцу «' + column.label + '»'"
                :disabled="loading"
                @click="sortBy(column)"
              >
                {{ column.label }}
                <component
                  :is="icon"
                  :size="14"
                  aria-hidden="true"
                />
              </button>
              <span :class="{ 'data-table-mobile-column-label': sortable }">
                {{ column.label }}
              </span>
              <DataTableColumns
                v-if="showColumnMenu"
                :columns="columnOptions"
                :sortable-columns="sortableColumns"
                :sort="sort"
                :busy="loading"
                @toggle="toggleColumn"
                @reset="updateColumns([])"
                @sort="updateSort"
              />
            </div>
          </th>
        </tr>
      </thead>
      <tbody role="rowgroup">
        <tr
          v-for="entry in tableRows"
          :key="entry.key"
          role="row"
          :class="{ 'data-table-row': entry.clickable, 'data-table-deleted': entry.record.isDeleted }"
          :tabindex="entry.tabIndex"
          :aria-label="entry.label"
          @click="rowClicked($event, entry.record)"
          @keydown="rowKeydown($event, entry.record)"
        >
          <td
            v-for="(column, index) in visibleColumns"
            :key="column.key"
            role="cell"
            :data-label="column.label"
            :class="[column.class, { 'data-table-primary': index === 0 }]"
          >
            <div class="data-table-cell">
              <span
                v-if="index === 0 && entry.record.isDeleted"
                class="small fw-semibold text-danger-emphasis me-2"
              >
                Удалено
              </span>
              <slot
                name="cell"
                :row="entry.record"
                :column="column"
              >
                {{ cellValue(entry.record, column) }}
              </slot>
            </div>
          </td>
          <td
            v-if="hasRowActions()"
            data-label="Действия"
            class="text-end"
          >
            <div class="d-inline-flex align-items-center gap-1 text-nowrap">
              <button
                v-if="entry.record.isDeleted && canRestore"
                type="button"
                class="btn btn-outline-secondary btn-sm"
                :disabled="loading || restoring"
                title="Восстановить удалённую запись"
                @click.stop="restore(entry.record)"
              >
                <IconRestore
                  :size="16"
                  aria-hidden="true"
                />
                Восстановить
              </button>
              <slot
                v-if="!entry.record.isDeleted"
                name="rowActions"
                :row="entry.record"
              />
              <button
                type="button"
                class="btn btn-outline-secondary btn-sm btn-icon"
                v-if="!entry.record.isDeleted && deleteEndpoint && (!deleteAllowed || deleteAllowed(entry.record))"
                aria-label="Удалить запись"
                title="Пометить запись как удалённую"
                :disabled="loading || deleting"
                @click.stop="requestDelete(entry.record)"
              >
                <IconTrash
                  :size="18"
                  aria-hidden="true"
                />
              </button>
            </div>
          </td>
        </tr>
        <tr v-if="loading">
          <td
            :colspan="columnCount()"
            class="text-center text-secondary py-4"
            role="status"
          >
            Загрузка…
          </td>
        </tr>
        <tr v-else-if="showEmptyRow">
          <td
            :colspan="columnCount()"
            class="text-center text-secondary py-5"
          >
            <slot name="empty">
              {{ emptyMessage }}
            </slot>
          </td>
        </tr>
      </tbody>
      <tfoot
        v-if="summary && summaryCells.length && !loading && !error"
        class="data-table-summary"
        role="rowgroup"
      >
        <tr
          role="row"
          :aria-label="summary.label"
          class="fw-semibold"
        >
          <td
            v-for="cell in summaryCells"
            :key="cell.key"
            role="cell"
            :data-label="cell.dataLabel"
            :class="cell.classes"
          >
            <div class="data-table-cell">
              <div v-if="cell.first">
                {{ summary.label }}
              </div>
              <span
                v-if="cell.value !== undefined"
                :class="cell.valueClass"
              >
                {{ cell.value }}
              </span>
            </div>
          </td>
          <td
            v-if="hasRowActions()"
            role="cell"
            :class="{ 'data-table-summary-empty': !summary.action, 'data-table-summary-action text-end': summary.action }"
            :aria-label="summaryActionLabel"
          >
            <div
              v-if="summary.action"
              class="data-table-cell"
            >
              <span :class="summary.action.valueClass">
                {{ summary.action.value }}
              </span>
            </div>
          </td>
        </tr>
      </tfoot>
    </table>
  </div>
  <div class="card-footer d-flex align-items-center justify-content-between flex-wrap gap-2">
    <span class="text-secondary small">
      Всего: {{ totalCount }} · Страница {{ currentPage }} из {{ pages }}
    </span>
    <Pagination
      :page="currentPage"
      :pages="pages"
      :disabled="loading"
      @change="changePage"
    />
  </div>
  <DeleteConfirmModal
    v-if="selected"
    :item-name="selectedName"
    message="Запись будет помечена удалённой. Данные сохранятся."
    :busy="deleting"
    :error="deleteError"
    @cancel="cancelDelete"
    @confirm="remove"
  />
</template>
