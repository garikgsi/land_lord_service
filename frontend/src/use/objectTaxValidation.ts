export function normalizeObjectTaxAmount(value: string): string {
  return value.trim().replace(',', '.');
}

export function objectTaxAmountError(value: string, positive = false): string {
  const normalized = normalizeObjectTaxAmount(value);

  if (!/^[0-9]{1,16}(?:\.[0-9]{1,2})?$/.test(normalized)) {
    return 'Укажите сумму в рублях с точностью до копеек.';
  }

  return positive && !/[1-9]/.test(normalized) ? 'Сумма оплаты должна быть больше нуля.' : '';
}
