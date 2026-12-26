import { computed, toValue, watch } from 'vue';
import type { MaybeRefOrGetter } from 'vue';
import { useAuthStore } from '../store/auth.ts';
import { useUserPreferencesStore } from '../store/userPreferences.ts';
import type { TableColumn, TableRecord, TableSort } from '../types/components/ui/DataTable';

const defaultPageSize = 20;

export function useTablePreferences(name: MaybeRefOrGetter<string>) {
  const preferences = useUserPreferencesStore();
  const auth = useAuthStore();
  const prefix = computed(() => `table.${toValue(name)}` as const);
  const hiddenColumns = computed(() => preferences.values[`${prefix.value}.hidden-columns`]);
  const sortParameter = computed(() => preferences.values[`${prefix.value}.sort`] ?? '');
  const sort = computed<TableSort | null>(() => {
    const value = sortParameter.value;

    if (!value) return null;

    return value.startsWith('-')
      ? { key: value.slice(1), direction: 'desc' }
      : { key: value, direction: 'asc' };
  });
  const showDeleted = computed(() => auth.isAdmin && preferences.values[`${prefix.value}.show-deleted`] === true);
  const pageSize = computed(() => preferences.values[`${prefix.value}.page-size`] ?? defaultPageSize);

  function setHiddenColumns(columns: string[]) {
    preferences.set(`${prefix.value}.hidden-columns`, columns);
  }

  function setSort(value: TableSort | null) {
    const parameter = value ? (value.direction === 'desc' ? '-' : '') + value.key : '';

    if (parameter !== sortParameter.value) preferences.set(`${prefix.value}.sort`, parameter);
  }

  function toggleDeleted() {
    preferences.set(`${prefix.value}.show-deleted`, !showDeleted.value);
  }

  return { hiddenColumns, sortParameter, sort, showDeleted, pageSize, setHiddenColumns, setSort, toggleDeleted };
}

export function useTableColumns<T extends TableRecord>(
  name: MaybeRefOrGetter<string>,
  source: MaybeRefOrGetter<readonly TableColumn<T>[]>,
  initialHiddenColumns?: MaybeRefOrGetter<readonly string[] | undefined>,
) {
  const preferences = useTablePreferences(name);
  const hiddenColumns = computed(() => preferences.hiddenColumns.value ?? toValue(initialHiddenColumns) ?? []);
  const dataColumns = computed(() => toValue(source).filter((column) => column.key !== 'actions'));
  const visibleColumns = computed(() => {
    const columns = toValue(source);
    const visible = columns.filter((column) => !hiddenColumns.value.includes(column.key));

    return visible.some((column) => column.key !== 'actions') || !dataColumns.value.length ? visible : columns;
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
  const sort = computed(() => {
    const value = preferences.sort.value;

    return value && sortableColumns.value.some((column) => column.key === value.key) ? value : null;
  });

  function isSortable(column: TableColumn<T>) {
    return column.sortable !== false && column.key !== 'actions';
  }

  function updateSort(value: TableSort | null) {
    if (value && !sortableColumns.value.some((column) => column.key === value.key)) return;

    preferences.setSort(value);
  }

  function updateColumns(hidden: string[]) {
    if (sort.value && hidden.includes(sort.value.key)) preferences.setSort(null);

    preferences.setHiddenColumns(hidden);
  }

  function toggleColumn(key: string) {
    const column = columnOptions.value.find((option) => option.key === key);

    if (!column?.canHide) return;

    updateColumns(column.visible
      ? [...hiddenColumns.value, key]
      : hiddenColumns.value.filter((hidden) => hidden !== key));
  }

  return {
    savedHiddenColumns: preferences.hiddenColumns,
    showDeleted: preferences.showDeleted,
    pageSize: preferences.pageSize,
    toggleDeleted: preferences.toggleDeleted,
    dataColumns,
    visibleColumns,
    columnOptions,
    sortableColumns,
    sort,
    isSortable,
    updateSort,
    updateColumns,
    toggleColumn,
  };
}

export function useServerTablePreferences(
  name: MaybeRefOrGetter<string>,
  reload: () => void,
  options: { paginated?: MaybeRefOrGetter<boolean>; restorable?: boolean } = {},
) {
  const { sortParameter, pageSize, showDeleted } = useTablePreferences(name);
  const sortQuery = computed((): Record<string, string> => sortParameter.value ? { sort: sortParameter.value } : {});
  const serverPageSize = computed(() => toValue(options.paginated) ? pageSize.value : undefined);
  const pageQuery = computed((): Record<string, string> => {
    const size = serverPageSize.value;

    return size !== undefined && size !== defaultPageSize ? { pageSize: String(size) } : {};
  });
  const listQuery = computed(() => ({ ...sortQuery.value, ...pageQuery.value }));

  watch([
    sortParameter,
    serverPageSize,
    () => options.restorable ? showDeleted.value : undefined,
  ], reload);

  return { sortQuery, listQuery, pageSize, showDeleted };
}
