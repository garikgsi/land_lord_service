import type { TableCreateAction } from './ui/DataTable';
import type { Contract } from '../models/Contract';

export interface ContractTableProps {
  preferenceName: string;
  items: Contract[];
  mobileList?: boolean;
  createAction?: TableCreateAction;
  showFilterReset?: boolean;
  total?: number;
  page?: number;
  loading?: boolean;
  error?: boolean;
}

export interface ContractTableRow extends Contract {
  period: string;
  payment: string;
  statusLabel: string;
  statusColor: string;
}
