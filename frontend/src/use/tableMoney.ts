import { formatMoney } from './moneyFormat.ts';

export function formatTableMoney(amount: string, signed = false) {
  const value = formatMoney(amount, signed);

  return {
    value,
    valueClass: value.startsWith('-') ? 'table-money-negative' : signed ? 'text-green' : undefined,
  };
}
