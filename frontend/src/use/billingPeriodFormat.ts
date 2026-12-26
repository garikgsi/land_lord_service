const month = new Intl.DateTimeFormat('ru-RU', { month: 'long', timeZone: 'UTC' });

export function formatBillingPeriod(value: string, months = 1): string {
  const year = value.slice(0, 4);

  if (months === 12) return year + ' год';

  if (months === 3) {
    const quarter = Math.ceil(Number(value.slice(5, 7)) / 3);

    return quarter + '-й квартал ' + year;
  }

  return month.format(new Date(value)) + ' ' + year;
}
