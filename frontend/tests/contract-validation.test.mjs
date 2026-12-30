import test from 'node:test';
import assert from 'node:assert/strict';
import useContractValidation from '../src/use/contractValidation.ts';

import { signedAreaLimit } from '../src/use/decimal.ts';

const { contract, nextDay } = useContractValidation();
const valid = {
  objectId: 1,
  renterId: 1,
  contractTypeId: 1,
  contractNum: 'N1',
  contractDate: '2026-11-21',
  expiryDate: '2026-12-31',
  monthlyPayment: '123.12345678901234567890123456789',
  securityPayment: '0',
  square: '40.0001',
  spaceName: '',
  increaseDate: '',
  increasePercent: '',
};

test('payment days run from 1 to 28 unless the actual last day is selected', () => {
  const check = (paymentDueDay, paymentDueLastDay = false) =>
    contract({ ...valid, paymentDueDay, paymentDueLastDay }, true).paymentDueDay;

  for (const day of ['1', '18', '28']) assert.equal(check(day), undefined);

  for (const day of ['', '0', '29', '30', '31', '32']) assert.ok(check(day));

  assert.equal(check('', true), undefined);
});

test('exact decimal strings remain valid without converting to float', () => {
  assert.deepEqual(contract(valid, true), {});
});

test('required fields, dates, paired indexation and new space area are validated', () => {
  assert.deepEqual(
    Object.keys(
      contract(
        {
          ...valid,
          contractNum: ' ',
          contractDate: '2026-02-30',
          square: '0',
          monthlyPayment: '-1',
          increaseDate: '2026-12-01',
        },
        true,
      ),
    ).sort(),
    ['contractNum', 'contractDate', 'square', 'monthlyPayment', 'increasePercent'].sort(),
  );
});

test('a draft with a new renter and holidays requires a date when indexation is entered', () => {
  const values = {
    ...valid,
    renterId: 37,
    contractDate: '2026-11-01',
    expiryDate: '2027-12-31',
    hasHoliday: true,
    holidayUntil: '2027-01-30',
    indexationOnRenewal: false,
    increasePercent: '10',
  };

  assert.deepEqual(contract(values, true), { increaseDate: 'Укажите дату индексации.' });
  assert.deepEqual(contract({ ...values, increaseDate: '2027-11-01' }, true), {});
  assert.deepEqual(contract({ ...values, increasePercent: '' }, true), {});
});

test('renewal indexation permits an optional percentage without a scheduled date', () => {
  const renewal = { ...valid, indexationOnRenewal: true };

  assert.deepEqual(contract(renewal, true), {});
  assert.deepEqual(contract({ ...renewal, increasePercent: '10' }, true), {});
  assert.deepEqual(contract({ ...renewal, increaseDate: '2026-12-01', increasePercent: '10' }, true), {});
  assert.deepEqual(contract({ ...renewal, increasePercent: '-10' }, true), {
    increasePercent: 'Укажите неотрицательный процент.',
  });
});

test('a new holiday requires an end date within the lease', () => {
  const holiday = { ...valid, hasHoliday: true };

  assert.equal(contract({ ...holiday, holidayUntil: '' }, true).holidayUntil, 'Укажите дату окончания каникул.');
  const outside = { ...holiday, holidayUntil: '2027-01-01' };

  assert.equal(contract({ ...outside, expiryDate: '' }, true).holidayUntil, undefined);
  assert.equal(contract({ ...outside, contractDate: '' }, true).holidayUntil, undefined);
  assert.equal(contract({ ...outside, expiryDate: '2026-02-01' }, true).holidayUntil, undefined);
  assert.equal(contract(outside, true).holidayUntil, 'Дата окончания каникул должна быть в пределах срока аренды.');
  assert.deepEqual(contract({ ...holiday, holidayUntil: '2026-12-31' }, true), {});
});

test('existing Space does not require a newly entered area', () => {
  assert.deepEqual(contract({ ...valid, square: '' }, false), {});
});

test('same-day end is allowed and next contract starts the following day across leap day', () => {
  assert.deepEqual(
    [
      contract({ ...valid, expiryDate: valid.contractDate }, true),
      nextDay('2028-02-28'),
      nextDay('2028-02-29'),
      nextDay('2026-12-31'),
    ],
    [{}, '2028-02-29', '2028-03-01', '2027-01-01'],
  );
});

test('draft area is required and exact capacity allows zero remainder but rejects any excess', () => {
  assert.deepEqual(
    [
      contract({ ...valid, square: '' }, true),
      contract({ ...valid, square: '60.0000000000000000001' }, true, '60'),
      contract({ ...valid, square: '60' }, true, '60'),
      contract({ ...valid, square: '0.1' }, true, '-0.0000000000000000001'),
    ].map((errors) => Object.keys(errors)),
    [['square'], ['square'], [], ['square']],
  );
});

test('new contract area error shows the exact maximum and handles an exhausted object', () => {
  assert.equal(
    contract(valid, true, '32.1234567890123456789', true).square,
    'Недостаточно свободной площади на объекте (макс 32,1234567890123456789 кв.м)',
  );
  assert.equal(
    contract(valid, true, '0', true).square,
    'Недостаточно свободной площади на объекте (макс 0 кв.м)',
  );
  assert.equal(
    contract(valid, true, '-0.1', true).square,
    'Недостаточно свободной площади на объекте (макс 0 кв.м)',
  );
});

test('signed space can use its own area plus precisely the remaining square metres', () => {
  assert.equal(signedAreaLimit('40.001', '0.009'), '40.010');
  assert.equal(signedAreaLimit('40', '-1'), '40');
  assert.equal(signedAreaLimit('40', '0'), '40');
});
