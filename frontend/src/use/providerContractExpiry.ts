import { meterReadingDate } from './meterReading.ts';

export function providerContractExpiry(date: string | null): string {
  return date ? meterReadingDate(date) : 'Бессрочный';
}
