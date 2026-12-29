import test from 'node:test';
import assert from 'node:assert/strict';
import { dashboardMoneyPieSeries } from '../src/use/dashboardPie.ts';

const leaders = Array.from({ length: 7 }, (_, index) => ({
  name: `Категория ${index + 1}`,
  amount: String(20 - index),
}));
const color = () => 'var(--tblr-blue)';

test('the seven largest categories keep their slices and the remaining amounts are added exactly', () => {
  const categories = [
    { name: 'Малая категория 1', amount: '0.1' },
    ...leaders.toReversed(),
    { name: 'Малая категория 2', amount: '0.2' },
  ];

  assert.deepEqual(dashboardMoneyPieSeries(categories, color), [
    ...leaders.map(({ name, amount }) => ({ label: name, value: Number(amount), color: color() })),
    { label: 'Остальные', value: 0.3, color: 'var(--tblr-secondary)' },
  ]);
});

test('seven or fewer categories are displayed without an aggregate slice', () => {
  for (const size of [0, 1, 7]) {
    const slices = dashboardMoneyPieSeries(leaders.slice(0, size), color);

    assert.deepEqual(
      slices.map(({ label }) => label),
      leaders.slice(0, size).map(({ name }) => name),
    );
  }
});
