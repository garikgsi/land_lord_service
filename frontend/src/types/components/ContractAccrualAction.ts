import type { MonetaryContractAccrual } from '../models/ContractAccrual';

export type ContractAccrualAction =
  | 'full'
  | 'payment'
  | 'payments'
  | 'discount'
  | 'restore'
  | 'delete'
  | 'credit'
  | 'utilityFull'
  | 'utilityPartial'
  | 'utilityCancel';

export interface ContractAccrualModalState {
  row: MonetaryContractAccrual;
  kind: Exclude<ContractAccrualAction, 'full' | 'payments' | 'credit' | 'utilityFull' | 'utilityPartial' | 'utilityCancel'> | 'deleteAll';
}

export type ContractAccrualRequest =
  | { kind: 'full' }
  | { kind: 'credit' }
  | { kind: 'payment'; amount: string; paymentDate: string }
  | { kind: 'discount'; amount: string }
  | { kind: 'restore'; amount: string; expectedCorrectionId: number }
  | { kind: 'delete'; paymentId: number }
  | { kind: 'deleteAll'; paymentIds: number[] };
