import assert from 'node:assert/strict';
import test from 'node:test';
import { objectTaxBadge } from '../src/use/objectTaxBadge.ts';

function period(status, expectedOn = '2026-12-26') {
  return { expectedOn, status };
}

test('an unrecorded obligation gets a badge once its accrual is due', () => {
  assert.equal(objectTaxBadge([]), undefined);
  assert.equal(objectTaxBadge([period('expected', '2027-01-01')]), undefined);
  assert.equal(objectTaxBadge([period('missing')])?.label, 'Не начислено');
});

test('a credit accrual counts as soon as it is recorded, before its expected date', () => {
  assert.deepEqual(objectTaxBadge([period('awaitingPayment', '2027-01-01')]), {
    label: 'Начислено', color: 'green',
  });
  assert.equal(objectTaxBadge([period('paid', '2027-01-01')])?.label, 'Оплачено');
  assert.equal(objectTaxBadge([period('paidLate', '2027-01-01')])?.label, 'Оплачено с просрочкой');
});

test('a missed payment deadline takes priority across the displayed periods', () => {
  assert.equal(objectTaxBadge([period('paid'), period('awaitingPayment')])?.label, 'Начислено');
  assert.equal(objectTaxBadge([period('paid'), period('missing')])?.label, 'Не начислено');
  assert.equal(objectTaxBadge([period('missing'), period('overdue')])?.label, 'Не оплачено');
  assert.equal(objectTaxBadge([period('paidLate'), period('overdue')])?.label, 'Не оплачено');
  assert.equal(objectTaxBadge([period('paidLate'), period('missing')])?.label, 'Не начислено');
  assert.equal(objectTaxBadge([period('paidLate'), period('awaitingPayment')])?.label, 'Начислено');
  assert.deepEqual(objectTaxBadge([period('paidLate'), period('paid')]), {
    label: 'Оплачено с просрочкой', color: 'orange',
  });
});
