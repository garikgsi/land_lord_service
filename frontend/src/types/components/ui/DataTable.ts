import type { RouteLocationRaw } from 'vue-router';

export interface TableRecord {
  id: number | string;
  isDeleted?: boolean;
}

export type TableSortDirection = 'asc' | 'desc';

export interface TableSort {
  key: string;
  direction: TableSortDirection;
}

export type TableSortValue = string | number | boolean | null | undefined;

export interface TableColumnOption {
  key: string;
  label: string;
  visible: boolean;
  canHide: boolean;
}

export interface TableColumn<T extends TableRecord> {
  key: Extract<keyof T, string> | 'actions';
  label: string;
  class?: string;
  value?: (row: T) => string | number;
  sortValue?: (row: T) => TableSortValue;
  sortable?: boolean;
}

export interface DataTableProps<T extends TableRecord> {
  rows: readonly T[];
  columns: readonly TableColumn<T>[];
  caption: string;
  hideHeading?: boolean;
  loading?: boolean;
  error?: boolean;
  emptyText?: string;
  rowRoute?: (row: T) => RouteLocationRaw;
  rowAction?: (row: T) => void;
  rowLabel?: (row: T) => string;
  total?: number;
  page?: number;
  pageSize?: number;
  clientPagination?: boolean;
  serverSorting?: boolean;
  deleteEndpoint?: string;
  deleteAllowed?: (row: T) => boolean;
}

export interface DataTableSlots<T extends TableRecord> {
  header?: () => unknown;
  actions?: () => unknown;
  cell?: (props: { row: T; column: TableColumn<T> }) => unknown;
  empty?: () => unknown;
  rowActions?: (props: { row: T }) => unknown;
}
