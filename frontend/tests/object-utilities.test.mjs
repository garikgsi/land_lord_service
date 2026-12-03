import test from 'node:test';
import assert from 'node:assert/strict';
import { presentObjectUtilityRow } from '../src/use/objectUtilities.ts';

test('meter badges distinguish submitted, required and not yet due readings', () => {
  const meters = [
    { id: 1, readingSubmitted: true },
    { id: 2, readingAttention: true },
    { id: 3 },
    { id: 4, readingSubmitted: true, verificationExpired: true },
  ];
  const row = { meters, contract: null };

  assert.deepEqual(
    presentObjectUtilityRow(row).meters.map((meter) => meter.badgeColor),
    ['green', 'orange', 'secondary', 'orange'],
  );
  assert.deepEqual(
    presentObjectUtilityRow(row, false).meters.map((meter) => meter.badgeColor),
    ['secondary', 'secondary', 'secondary', 'orange'],
  );
});

test('server rows display expired and open-ended contracts with their labels', () => {
  const finished = presentObjectUtilityRow({
    meters: [],
    contract: { contractNum: 'A-4', expiryDate: '2025-12-31', status: 'finished' },
  });
  const open = presentObjectUtilityRow({
    meters: [],
    contract: { expiryDate: null, status: 'active' },
  });

  assert.deepEqual([finished.contractNumLabel, finished.expiryLabel, finished.statusLabel], ['A-4', '31.12.2025', 'Завершён']);
  assert.equal(open.expiryLabel, 'Бессрочный');
});
