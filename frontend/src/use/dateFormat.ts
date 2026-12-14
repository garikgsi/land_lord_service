const dateTimeOptions: Intl.DateTimeFormatOptions = {
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
  hour: '2-digit',
  minute: '2-digit',
  second: '2-digit',
  hourCycle: 'h23',
};
const localDateTime = new Intl.DateTimeFormat('ru-RU', dateTimeOptions);
const moscowDateTime = new Intl.DateTimeFormat('ru-RU', {
  ...dateTimeOptions,
  timeZone: 'Europe/Moscow',
});

export function formatDate(value: string | null | undefined): string {
  const isoDate = value?.match(/^(\d{4})-(\d{2})-(\d{2})(?=$|[T ])/);

  if (!isoDate) return '—';

  const [, year, month, day] = isoDate;

  return [day, month, year].join('.');
}

export function formatDateTime(
  value: string | null | undefined,
  timeZone?: 'Europe/Moscow',
): string {
  if (!value) return '—';

  const timestamp = new Date(value);

  if (!Number.isFinite(timestamp.getTime())) return '—';

  const formatter = timeZone === 'Europe/Moscow' ? moscowDateTime : localDateTime;
  const { day, month, year, hour, minute, second } = Object.fromEntries(
    formatter.formatToParts(timestamp).map(({ type, value }) => [type, value]),
  );

  return [day, month, year.padStart(4, '0')].join('.') + ' ' + [hour, minute, second].join(':');
}
