import { computed, toValue, watch } from 'vue';
import type { MaybeRefOrGetter } from 'vue';
import { useAuthStore } from '../store/auth.ts';
import { useUserPreferencesStore } from '../store/userPreferences.ts';
import type { TableSort } from '../types/components/ui/DataTable';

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
