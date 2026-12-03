import { computed, ref } from 'vue';
import { compareDecimal } from './decimal.ts';
import type { TableColumn, TableRecord, TableSort, TableSortDirection } from '../types/components/ui/DataTable';

const collator = new Intl.Collator('ru-RU', { numeric: true, sensitivity: 'base' });
const empty = new Set(['', '—', '–']);

function comparisonValue(value: unknown): string {
  if (typeof value === 'string') return value.trim();

  if (typeof value === 'number' && Number.isFinite(value)) return String(value);

  if (typeof value === 'boolean') return value ? '1' : '0';

  if (Array.isArray(value)) return value.map(comparisonValue).filter(Boolean).join(', ');

  if (value && typeof value === 'object' && 'name' in value) return comparisonValue(value.name);

  return '';
}

function decimal(value: string): string | undefined {
  const numeric = value.replace(/[\s\u00a0\u202f]/g, '').replace(/(?:₽|%|м²|руб\.)$/i, '');

  return /^[+-]?\d+(?:[.,]\d+)?$/.test(numeric) ? numeric : undefined;
}

function dateKey(value: string): string {
  return value.replace(/^(\d{2})\.(\d{2})\.(\d{4})(?=\s|$)/, '$3-$2-$1');
}

function sortKey<T extends TableRecord>(row: T, column: TableColumn<T>): string {
  if (column.sortValue) return comparisonValue(column.sortValue(row));

  const raw = column.key === 'actions' ? undefined : row[column.key];

  return comparisonValue(raw) || comparisonValue(column.value?.(row));
}

export function sortTableRows<T extends TableRecord>(
  rows: readonly T[],
  column: TableColumn<T>,
  direction: TableSortDirection,
): T[] {
  return rows
    .map((row) => ({ row, key: sortKey(row, column) }))
    .sort((left, right) => {
      const leftEmpty = empty.has(left.key);
      const rightEmpty = empty.has(right.key);

      if (leftEmpty || rightEmpty) return Number(leftEmpty) - Number(rightEmpty);

      const leftNumber = decimal(left.key);
      const rightNumber = decimal(right.key);
      const comparison = leftNumber !== undefined && rightNumber !== undefined
        ? compareDecimal(leftNumber, rightNumber)
        : collator.compare(dateKey(left.key), dateKey(right.key));

      return direction === 'asc' ? comparison : -comparison;
    })
    .map(({ row }) => row);
}

export function tableSortQuery(sort: TableSort | null): Record<string, string> {
  return sort ? { sort: (sort.direction === 'desc' ? '-' : '') + sort.key } : {};
}

export function useServerTableSort(reload: () => void) {
  const sort = ref<TableSort | null>(null);
  const sortQuery = computed(() => tableSortQuery(sort.value));

  function changeSort(value: TableSort | null) {
    sort.value = value;
    reload();
  }

  return { sortQuery, changeSort };
}
