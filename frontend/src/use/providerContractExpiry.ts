import { formatDate } from './dateFormat.ts';

export function providerContractExpiry(date: string | null): string {
  return date ? formatDate(date) : 'Бессрочный';
}
