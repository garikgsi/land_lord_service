const fractionDigits = { minimumFractionDigits: 2, maximumFractionDigits: 2 };
const regularMoney = new Intl.NumberFormat('ru-RU', { ...fractionDigits, signDisplay: 'negative' });
const signedMoney = new Intl.NumberFormat('ru-RU', { ...fractionDigits, signDisplay: 'exceptZero' });

export function formatMoney(amount: string | number, signed = false): string {
  const value = typeof amount === 'string' ? amount as `${number}` : amount;

  return (signed ? signedMoney : regularMoney).format(value);
}

export function formatRubles(amount: string | number, signed = false): string {
  return formatMoney(amount, signed) + '\u00a0₽';
}
