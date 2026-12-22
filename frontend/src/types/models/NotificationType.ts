export const contractNotificationEvents = {
  'contract.expiry': 'Окончание договора',
  'contract.signing': 'Подписание договора',
  'contract.indexation': 'Индексация договора',
} as const;

export type ContractNotificationEvent = keyof typeof contractNotificationEvents;

export interface NotificationType {
  id: number;
  name: string;
  days: number;
  roles: string[];
  isActive: boolean;
  timing: 'lead' | 'repeat';
  contractTypeId: number | null;
  contractTypeName: string | null;
  event: ContractNotificationEvent | null;
}
