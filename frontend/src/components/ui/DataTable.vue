<script setup lang="ts" generic="T extends TableRecord">
import { computed, shallowRef, ref, watch } from 'vue';
import { useAuthStore } from '../../store/auth';
import { IconArrowsSort, IconPlus, IconRestore, IconSortAscending, IconSortDescending, IconTrash } from '@tabler/icons-vue';
import ActionMenu from './ActionMenu.vue';
import DataListItem from './DataListItem.vue';
import Pagination from './Pagination.vue';
import ReportNotice from './ReportNotice.vue';
import DataTableColumns from './DataTableColumns.vue';
import DataTableActions from './DataTableActions.vue';
import DataTableFilterReset from './DataTableFilterReset.vue';
import { sortTableRows } from '../../use/tableSort';
import { useTablePreferences } from '../../use/tablePreferences';
import DeleteConfirmModal from './DeleteConfirmModal.vue';
import useApi from '../../use/api';
import useCreateNavigation from '../../use/createNavigation';
import { useRouter } from 'vue-router';
import type {
  DataTableProps,
  DataTableSlots,
  TableColumn,
  TableRecord,
  TableRowAction,
  TableSort,
} from '../../types/components/ui/DataTable';

const props = withDefaults(defineProps<DataTableProps<T>>(), {
  page: 1,
  clientPagination: undefined,
  emptyText: 'Записи не найдены.',
  actions: () => [],
  rowMenuLabel: 'Действия',
});
const {
  hiddenColumns: savedHiddenColumns,
  sort: savedSort,
  showDeleted,
  pageSize,
  setHiddenColumns,
  setSort,
  toggleDeleted: toggleDeletedPreference,
} = useTablePreferences(() => props.preferenceName);
const auth = useAuthStore();
const emit = defineEmits<{
  pageChange: [page: number];
  resetFilters: [];
  deleted: [row: T];
  restored: [];
  columnsChange: [keys: string[]];
}>();

const slots = defineSlots<DataTableSlots<T>>();
const usesMobileList = computed(() => props.mobileList || !!slots.mobile);
const hasBuiltInRowMenu = computed(() => props.showRowMenu || !!props.deleteEndpoint || !!props.restoreEndpoint || !!props.rowMenu);
const router = useRouter();
const { fromTable } = useCreateNavigation();
const selected = shallowRef<T | null>(null);
const deleting = ref(false);
const restoring = ref(false);
const restoreError = ref('');
const canRestore = computed(() => auth.isAdmin && !!(props.restoreEndpoint || props.deleteEndpoint));
const deletedRibbon = computed(() => showDeleted.value
  ? { color: 'bg-red', label: 'Скрыть удаленные' }
  : { color: 'bg-secondary', label: 'Показывать удаленные' },
);
const createButtonClass = computed(() => 'btn-' + (props.createAction?.variant ?? 'primary'));
const hiddenColumns = computed(() => savedHiddenColumns.value ?? props.initialHiddenColumns ?? []);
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
const hasPrimaryActions = computed(() => !!(props.showFilterReset || props.createAction || props.actions.length));
const hasActions = computed(() => hasPrimaryActions.value || columnOptions.value.length > 0);
const sortableColumns = computed(() => visibleColumns.value.filter(isSortable));
const sort = computed(() => {
  const value = savedSort.value;

  return value && sortableColumns.value.some((column) => column.key === value.key) ? value : null;
});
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
  return hasBuiltInRowMenu.value || !!slots.rowActions;
}

function headerCells() {
  return hasRowActions()
    ? [...headers.value, {
        key: 'row-actions',
        column: { key: 'actions', label: 'Действия', class: 'w-1' },
        sortable: false,
        ariaSort: undefined,
        icon: undefined,
      } as const]
    : headers.value;
}

function columnCount(): number {
  return visibleColumns.value.length + (hasRowActions() ? 1 : 0);
}

function toggleDeleted() {
  localPage.value = 1;
  toggleDeletedPreference();
  restoreError.value = '';
}

async function restore(row: T) {
  if (!canRestore.value || restoring.value) return;

  const endpoint = props.restoreEndpoint?.(row)
    ?? (props.deleteEndpoint ? props.deleteEndpoint + '/' + row.id + '/restore' : undefined);

  if (!endpoint) return;

  restoring.value = true;
  restoreError.value = '';

  try {
    await api(endpoint, { method: 'POST' });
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
const pages = computed(() => Math.max(1, Math.ceil(totalCount.value / pageSize.value)));
const currentPage = computed(() =>
  clientPagination.value ? Math.min(localPage.value, pages.value) : props.page,
);
const visibleRows = computed(() => {
  if (!clientPagination.value) return props.rows;

  const column = sortableColumns.value.find((candidate) => candidate.key === sort.value?.key);
  const rows = column && sort.value && !props.serverSorting ? sortTableRows(props.rows, column, sort.value.direction) : props.rows;

  return rows.slice((currentPage.value - 1) * pageSize.value, currentPage.value * pageSize.value);
});
const hasVisibleMobileList = computed(() => usesMobileList.value && visibleRows.value.length > 0);
const selectedName = computed(() =>
  selected.value && 'name' in selected.value
    ? String(selected.value.name)
    : selected.value && 'contractNum' in selected.value
      ? String(selected.value.contractNum)
      : String(selected.value?.id ?? ''),
);

function canDelete(row: T) {
  return !row.isDeleted && !!props.deleteEndpoint && (!props.deleteAllowed || props.deleteAllowed(row));
}

function rowActions(row: T): TableRowAction[] {
  const actions = [...(props.rowMenu?.(row) ?? [])];

  if (row.isDeleted && canRestore.value) {
    actions.push({
      value: 'restore-record',
      label: 'Восстановить',
      icon: IconRestore,
      disabled: restoring.value,
      run: () => restore(row),
    });
  }

  if (canDelete(row)) {
    actions.push({
      value: 'delete-record',
      label: 'Удалить',
      icon: IconTrash,
      iconColor: 'danger',
      disabled: deleting.value,
      run: () => requestDelete(row),
    });
  }

  return actions;
}

function selectRowAction(actions: readonly TableRowAction[], value: string) {
  const action = actions.find((item) => item.value === value);

  if (action && !props.loading && !action.disabled) void action.run();
}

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
    actions: rowActions(record),
    clickable: !!(props.rowRoute || props.rowAction) && !props.loading && !record.isDeleted,
    tabIndex: (props.rowRoute || props.rowAction) && !props.loading && !record.isDeleted ? 0 : undefined,
    label:
      !record.isDeleted && (props.rowRoute || props.rowAction)
        ? (props.rowLabel?.(record) ?? 'Открыть карточку записи')
        : undefined,
  })),
);

const mobileRows = computed(() => {
  const primaryColumn = dataColumns.value[0];

  if (!props.mobileList || !primaryColumn) return [];

  return tableRows.value.map((entry) => ({
    ...entry,
    title: props.mobileTitle?.(entry.record) ?? String(cellValue(entry.record, primaryColumn)),
    titleClass: props.mobileTitleClass?.(entry.record),
    to: entry.clickable && !props.rowAction && props.rowRoute ? fromTable(props.rowRoute(entry.record)) : undefined,
    action: entry.clickable && props.rowAction ? () => openRow(entry.record) : undefined,
  }));
});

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

  setSort(value);
}

function sortBy(column: TableColumn<T>) {
  if (sort.value?.key !== column.key) {
    updateSort({ key: column.key, direction: 'asc' });
  } else {
    updateSort(sort.value.direction === 'asc' ? { key: column.key, direction: 'desc' } : null);
  }
}

watch([() => sort.value?.key, () => sort.value?.direction, pageSize, showDeleted], () => {
  localPage.value = 1;
});

const exportColumnKeys = computed(() => savedHiddenColumns.value || props.initialHiddenColumns?.length
  ? visibleColumns.value.map((column) => column.key).join(',')
  : undefined,
);

watch(exportColumnKeys, (keys, previous) => {
  if (keys !== undefined || previous !== undefined) {
    emit('columnsChange', visibleColumns.value.map((column) => column.key));
  }
}, { immediate: true });

function updateColumns(hidden: string[]) {
  if (sort.value && hidden.includes(sort.value.key)) setSort(null);

  setHiddenColumns(hidden);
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
    :class="{
      'data-table-header--restorable': canRestore,
      'd-none d-md-flex': usesMobileList && !hasPrimaryActions && !hasHeading() && !$slots.filters && !canRestore,
    }"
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
        :class="{ 'd-none d-md-flex': usesMobileList && !hasPrimaryActions }"
      >
        <DataTableActions :actions="actions">
          <template
            v-if="showFilterReset || createAction"
            #default
          >
            <DataTableFilterReset
              v-if="showFilterReset"
              :label="filterResetLabel"
              @click="emit('resetFilters')"
            />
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
              <span class="d-md-none">
                {{ createAction.mobileText }}
              </span>
              <span class="d-none d-md-inline">
                {{ createAction.text ?? 'Добавить' }}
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
              <span class="d-md-none">
                {{ createAction.mobileText }}
              </span>
              <span class="d-none d-md-inline">
                {{ createAction.text ?? 'Добавить' }}
              </span>
            </button>
          </template>
          <template
            v-if="columnOptions.length"
            #columns
          >
            <DataTableColumns
              :class="{ 'd-none d-md-block': usesMobileList }"
              :columns="columnOptions"
              :sortable-columns="sortableColumns"
              :sort="sort"
              :busy="loading"
              @toggle="toggleColumn"
              @reset="updateColumns([])"
              @sort="updateSort"
            />
          </template>
        </DataTableActions>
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
  <div
    v-if="hasVisibleMobileList"
    class="d-md-none"
  >
    <slot
      v-if="$slots.mobile"
      name="mobile"
      :rows="visibleRows"
    />
    <template v-else>
      <ul
        class="list-group list-group-flush list-group-sm"
        :aria-label="caption"
        :aria-busy="loading"
      >
        <DataListItem
          v-for="entry in mobileRows"
          :key="entry.record.id"
          :title="entry.title"
          :title-class="entry.titleClass"
          :to="entry.to"
          :action="entry.action"
          :action-label="entry.label"
          :deleted="entry.record.isDeleted"
        >
          <template
            v-if="$slots.mobileTitle"
            #title
          >
            <slot
              name="mobileTitle"
              :row="entry.record"
            />
          </template>
          <template
            v-if="$slots.mobileMeta"
            #meta
          >
            <slot
              name="mobileMeta"
              :row="entry.record"
            />
          </template>
          <div
            v-if="$slots.mobileDetails"
            class="list-group-item-description small text-wrap text-break"
          >
            <slot
              name="mobileDetails"
              :row="entry.record"
            />
          </div>
          <template
            v-if="hasRowActions()"
            #actions
          >
            <slot
              v-if="!entry.record.isDeleted"
              name="rowActions"
              :row="entry.record"
            />
            <ActionMenu
              v-if="hasBuiltInRowMenu || entry.record.isDeleted"
              :label="rowMenuLabel"
              variant="ghost-secondary"
              :items="entry.actions"
              :disabled="loading"
              icon-only
              floating
              @select="selectRowAction(entry.actions, $event)"
            />
          </template>
        </DataListItem>
      </ul>
      <div
        v-if="loading"
        class="text-center text-secondary py-4"
        role="status"
      >
        Загрузка…
      </div>
    </template>
  </div>
  <div
    class="table-responsive data-table-container"
    :class="{ 'd-none d-md-block': hasVisibleMobileList }"
  >
    <table
      class="table table-vcenter card-table data-table"
      :aria-busy="loading"
      role="table"
    >
      <caption class="visually-hidden caption-top">
        {{ caption }}
      </caption>
      <thead role="rowgroup">
        <tr role="row">
          <th
            v-for="{ key, column, sortable, ariaSort, icon } in headerCells()"
            :key="key"
            scope="col"
            role="columnheader"
            :class="column.class"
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
            :data-table-action="column.key === 'actions' || undefined"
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
            data-table-action
            class="text-end"
          >
            <div class="d-inline-flex align-items-center gap-1 text-nowrap">
              <slot
                v-if="!entry.record.isDeleted"
                name="rowActions"
                :row="entry.record"
              />
              <ActionMenu
                v-if="hasBuiltInRowMenu || entry.record.isDeleted"
                :label="rowMenuLabel"
                variant="ghost-secondary"
                :items="entry.actions"
                :disabled="loading"
                icon-only
                floating
                @select="selectRowAction(entry.actions, $event)"
              />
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
        :class="{ 'data-table-desktop-summary': $slots.mobileSummary }"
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
  <div
    v-if="$slots.mobileSummary && !loading && !error"
    class="d-md-none"
  >
    <slot name="mobileSummary" />
  </div>
  <div
    v-if="!hidePagination"
    class="card-footer d-flex align-items-center justify-content-between flex-wrap gap-2"
  >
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
