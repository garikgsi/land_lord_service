import test from 'node:test';
import assert from 'node:assert/strict';
import {
  amountAfterDiscount,
  discountAmount,
  discountPercent,
  isAccrualDecimal,
} from '../src/use/accrualDiscount.ts';

test('discount converts both directions without binary rounding', () => {
  assert.equal(amountAfterDiscount('10000.00', '12,5'), '8750');
  assert.equal(discountPercent('10000.00', '8750'), '12.5');
  assert.equal(discountAmount('10000.00', '8750'), '1250');
  assert.equal(amountAfterDiscount('100.01', '50'), '50.01');
  assert.equal(amountAfterDiscount('123456789012345678901.23', '50'), '61728394506172839450.62');
});

test('discount bounds retain the exact base, include zero, and reject invalid decimal input', () => {
  assert.equal(amountAfterDiscount('100.001', '0'), '100.001');
  assert.equal(amountAfterDiscount('100.001', '100'), '0');
  assert.equal(discountPercent('100.001', '0'), '100');
  assert.equal(discountPercent('0', '0'), '0');
  assert.equal(discountAmount('100.001', '100'), '0.001');
  assert.equal(isAccrualDecimal('0,25'), true);
  assert.equal(isAccrualDecimal('-0,25'), false);
  assert.equal(isAccrualDecimal('1e2'), false);
});
