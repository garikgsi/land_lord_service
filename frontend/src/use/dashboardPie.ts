import { addDecimal, compareDecimal } from './decimal.ts';

const topCategoryCount = 7;

export function dashboardMoneyPieSeries<T extends { name: string; amount: string }>(
  categories: readonly T[],
  color: (category: T, index: number) => string,
) {
  const ranked = categories.toSorted((left, right) => compareDecimal(right.amount, left.amount));
  const slices = ranked.slice(0, topCategoryCount).map((category, index) => ({
    label: category.name,
    value: Number(category.amount),
    color: color(category, index),
  }));
  const remaining = ranked.slice(topCategoryCount);

  if (remaining.length) {
    const total = remaining.reduce((sum, { amount }) => addDecimal(sum, amount), '0');

    slices.push({ label: 'Остальные', value: Number(total), color: 'var(--tblr-secondary)' });
  }

  return slices;
}
