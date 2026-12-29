import type { RouteLocationRaw } from 'vue-router';
import type { ActionMenuItem } from './ActionMenu';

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
  hideHeaderLabel?: boolean;
  class?: string;
  value?: (row: T) => string | number;
  sortValue?: (row: T) => TableSortValue;
  sortable?: boolean;
}

export type TableCreateAction = {
  label: string;
  mobileText: string;
  text?: string;
  variant?: 'primary' | 'secondary';
} & (
  | { to: RouteLocationRaw }
  | { run: () => void; disabled?: boolean }
  | { items: readonly TableRowAction[]; disabled?: boolean }
);

export type TableAction = {
  id: string;
  disabled?: boolean;
} & (
  | { type: 'export'; endpoint: string; filename: string; label?: string; mobileLabel?: string }
  | { type: 'button'; label: string; title: string; variant: 'primary' | 'outline-secondary'; run: () => void }
);

export interface TableRowAction extends ActionMenuItem<string> {
  run: () => void | Promise<void>;
}

interface TableSummaryValue {
  value: string;
  valueClass?: string;
}

export interface DataTableProps<T extends TableRecord> {
  preferenceName: string;
  rows: readonly T[];
  columns: readonly TableColumn<T>[];
  initialHiddenColumns?: readonly TableColumn<T>['key'][];
  summary?: {
    label: string;
    values: Partial<Record<TableColumn<T>['key'], string | TableSummaryValue>>;
    action?: TableSummaryValue & { label: string };
  };
  caption: string;
  hideHeading?: boolean;
  hideColumnPicker?: boolean;
  hidePagination?: boolean;
  mobileList?: boolean;
  mobileTitle?: (row: T) => string;
  mobileTitleClass?: (row: T) => string | undefined;
  createAction?: TableCreateAction;
  showFilterReset?: boolean;
  filterResetLabel?: string;
  actions?: readonly TableAction[];
  loading?: boolean;
  error?: boolean;
  emptyText?: string;
  rowRoute?: (row: T) => RouteLocationRaw;
  rowAction?: (row: T) => void;
  rowLabel?: (row: T) => string;
  total?: number;
  page?: number;
  clientPagination?: boolean;
  serverSorting?: boolean;
  deleteEndpoint?: string;
  deleteAllowed?: (row: T) => boolean;
  restoreEndpoint?: (row: T) => string | undefined;
  showRowMenu?: boolean;
  rowMenu?: (row: T) => readonly TableRowAction[];
  rowMenuLabel?: string;
}

export interface DataTableSlots<T extends TableRecord> {
  header?: () => unknown;
  filters?: () => unknown;
  cell?: (props: { row: T; column: TableColumn<T> }) => unknown;
  empty?: () => unknown;
  mobile?: (props: { rows: readonly T[] }) => unknown;
  mobileSummary?: () => unknown;
  mobileTitle?: (props: { row: T }) => unknown;
  mobileMeta?: (props: { row: T }) => unknown;
  mobileDetails?: (props: { row: T }) => unknown;
  rowActions?: (props: { row: T }) => unknown;
}
