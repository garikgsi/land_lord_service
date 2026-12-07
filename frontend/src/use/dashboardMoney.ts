const currencyOptions: Intl.NumberFormatOptions = {
  style: 'currency',
  currency: 'RUB',
  minimumFractionDigits: 0,
  maximumFractionDigits: 0,
};
const rubles = new Intl.NumberFormat('ru-RU', { ...currencyOptions, signDisplay: 'negative' });
const signedRubles = new Intl.NumberFormat('ru-RU', { ...currencyOptions, signDisplay: 'exceptZero' });

export function formatDashboardMoney(amount: number | `${number}`, signed = false): string {
  return (signed ? signedRubles : rubles).format(amount);
}
