const fractionDigits = { minimumFractionDigits: 2, maximumFractionDigits: 2 };
const regularMoney = new Intl.NumberFormat('ru-RU', { ...fractionDigits, signDisplay: 'negative' });
const signedMoney = new Intl.NumberFormat('ru-RU', { ...fractionDigits, signDisplay: 'exceptZero' });

export function formatTableMoney(amount: string, signed = false) {
  const value = (signed ? signedMoney : regularMoney).format(amount as `${number}`);

  return {
    value,
    valueClass: value.startsWith('-') ? 'table-money-negative' : signed ? 'text-green' : undefined,
  };
}
