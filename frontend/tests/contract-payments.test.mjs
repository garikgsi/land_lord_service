import assert from 'node:assert/strict';
import test from 'node:test';
import { reactive } from 'vue';
import useContractPayments from '../src/use/contractPayments.ts';

test('a new deposit follows every rent edit until the user unlocks it', () => {
  const form = reactive({ monthlyPayment: '', securityPayment: '' });
  const { monthlyPayment, securityMatchesMonthly } = useContractPayments(form);

  assert.equal(securityMatchesMonthly.value, true);
  monthlyPayment.value = '10500,55';
  assert.equal(form.securityPayment, '10500,55');

  securityMatchesMonthly.value = false;
  form.securityPayment = '0';
  monthlyPayment.value = '12000';
  assert.equal(form.securityPayment, '0');

  securityMatchesMonthly.value = true;
  assert.equal(form.securityPayment, '12000');
  monthlyPayment.value = '';
  assert.equal(form.securityPayment, '');
});

test('saved amounts determine the initial checkbox without rounding or changing their values', () => {
  const form = reactive({ monthlyPayment: '', securityPayment: '' });
  const { loadPayments, securityMatchesMonthly } = useContractPayments(form);

  loadPayments('9007199254740993.10', '9007199254740993.100');
  assert.equal(securityMatchesMonthly.value, true);
  assert.equal(form.securityPayment, '9007199254740993.10');

  loadPayments('9007199254740993.10', '9007199254740993.11');
  assert.equal(securityMatchesMonthly.value, false);
  assert.equal(form.securityPayment, '9007199254740993.11');

  loadPayments('800');
  assert.equal(securityMatchesMonthly.value, true);
  assert.equal(form.securityPayment, '800');
});
