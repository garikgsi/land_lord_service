import { IconFileX, IconPencil, IconTrendingUp } from '@tabler/icons-vue';
import type { ContractAction } from '../types/components/ContractActions';
import type { ActionMenuItem } from '../types/components/ui/ActionMenu';
import type { ContractStatus } from '../types/models/Contract';
import type { ContractAccrualType } from '../types/models/ContractAccrual';

export const contractStatusLabels: Record<ContractStatus, string> = {
  active: 'Действует',
  upcoming: 'Аренда ещё не началась',
  finished: 'Завершён',
  cancelled: 'Отменён до начала',
};

export const contractSigningLabel = 'На подписании';

export const contractStatusColors: Record<ContractStatus, string> = {
  active: 'green',
  upcoming: 'blue',
  finished: 'secondary',
  cancelled: 'red',
};

export const contractActionItems: ActionMenuItem<ContractAction>[] = [
  { value: 'amendment', label: 'Изменение', icon: IconPencil, iconColor: 'primary' },
  { value: 'termination', label: 'Расторжение', icon: IconFileX, iconColor: 'danger' },
  { value: 'indexation', label: 'Индексация', icon: IconTrendingUp, iconColor: 'success' },
];

export const contractUtilityPaymentLabels = {
  agent: 'Агентский договор',
  variable: 'Переменная часть',
  independent: 'Самостоятельно',
  not_accrued: 'Не начисляется',
};

export const contractAccrualTypeLabels = {
  rent: 'Аренда',
  utility: 'Коммуналка',
  securityDeposit: 'Обеспечительный платёж',
} satisfies Record<ContractAccrualType, string>;
