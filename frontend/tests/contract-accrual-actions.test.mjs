import test from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'vite';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { contractActionItems } from '../src/store/contracts.ts';
import { accrualCreationItems, contractAccrualMenuItems } from '../src/use/contractAccrualActions.ts';

test('accrual creation offers allowed types and locks unavailable periods', () => {
  const chosen = [];
  const select = (value) => { chosen.push(value); };

  const deposit = () => select('securityDeposit');

  const items = accrualCreationItems({ rent: ['2027-02-01'], utility: ['2027-02-01'], both: [] }, select, deposit);

  assert.deepEqual(items.map((item) => item.label), ['Аренда', 'Коммуналка', 'Аренда и коммуналка', 'Обеспечительный платёж']);
  assert.deepEqual(items.filter((item) => item.disabled).map((item) => item.value), ['both']);

  for (const item of items.filter((item) => !item.disabled)) item.run();

  assert.deepEqual(chosen, ['rent', 'utility', 'securityDeposit']);
  assert.deepEqual(accrualCreationItems(undefined, select, deposit).map((item) => item.value), ['securityDeposit']);
});

const accrual = {
  id: 1,
  periodMonth: '2026-12-01',
  amount: '10000.00',
  adjustment: null,
  fullAccrual: null,
  remainingAmount: '10000.00',
  payment: null,
  payments: [],
  deletablePayments: [],
};
const fullAccrual = { amount: '10000.00', correctionId: 2 };
const payment = { fullyPaid: true, amount: '8000.00', date: '2026-12-02' };

function menuState(row, canRecordPayment = true, canCorrect = true, deletablePaymentCount = 0) {
  return Object.fromEntries(
    contractAccrualMenuItems(row, canRecordPayment, canCorrect, deletablePaymentCount).map(
      (item) => [item.value, !item.disabled],
    ),
  );
}

test('manual amount correction remains available for paid rent and deposits only with permission', () => {
  for (const isSecurityDeposit of [true, false]) {
    const row = { ...accrual, payment, isSecurityDeposit, remainingAmount: '0' };

    assert.equal(menuState(row).manual, undefined);
    assert.equal(menuState({ ...row, canEditAmount: true }, false, false).manual, true);
  }
});

test('deleting a charge is a separate action from cancelling payments or utilities', () => {
  for (const utility of [null, { status: 'unpaid', canRecordPayment: false, canCancel: true }]) {
    const row = { ...accrual, utility, canDeleteAccrual: true };

    assert.equal(menuState(row).removeAccrual, true);
    assert.equal(menuState({ ...row, canDeleteAccrual: false }).removeAccrual, undefined);
  }
});

test('utility rows expose only status actions allowed by role and current status', () => {
  const utilityRow = (status, canRecordPayment, canCancel) => ({
    ...accrual,
    amount: null,
    utility: { status, canRecordPayment, canCancel },
  });

  assert.deepEqual(menuState(utilityRow('unpaid', false, false)), {});
  assert.deepEqual(menuState(utilityRow('unpaid', true, false)), {
    utilityFull: true,
    utilityPartial: true,
  });
  assert.deepEqual(menuState(utilityRow('unpaid', true, true)), {
    utilityFull: true,
    utilityPartial: true,
    utilityCancel: true,
  });
  assert.deepEqual(menuState(utilityRow('partial', true, true)), {
    utilityFull: true,
    utilityPartial: false,
    utilityCancel: false,
  });

  for (const status of ['paid', 'cancelled']) {
    assert.deepEqual(menuState(utilityRow(status, true, true)), {
      utilityFull: false,
      utilityPartial: false,
      utilityCancel: false,
    });
  }
});

test('existing holiday adjustments preserve full accrual and keep payment and discount disabled', () => {
  const holiday = { ...accrual, amount: '0', adjustment: 'holiday', fullAccrual };

  assert.deepEqual(menuState(holiday), {
    credit: false,
    payment: false,
    payments: false,
    discount: false,
    restore: true,
  });
});

test('full payment leaves the payment list and authorized deletion available', () => {
  const settled = {
    ...accrual,
    amount: '8000.00',
    adjustment: 'discount',
    fullAccrual,
    payment,
    payments: [{ id: 1, amount: payment.amount, date: payment.date }],
  };

  const actions = contractAccrualMenuItems(settled, true, true, 1);
  const actionIcons = actions.map(({ icon }) => icon);

  assert.ok(actionIcons.every(Boolean));
  assert.equal(new Set(actionIcons).size, actionIcons.length);
  assert.deepEqual(Object.fromEntries(actions.map(({ value, iconColor }) => [value, iconColor])), {
    full: 'success',
    credit: 'success',
    payment: 'success',
    payments: 'primary',
    discount: 'orange',
    restore: 'success',
    delete: 'secondary',
  });
  assert.ok(contractActionItems.every(({ icon }) => Boolean(icon)));
  assert.deepEqual(
    Object.fromEntries(contractActionItems.map(({ value, iconColor }) => [value, iconColor])),
    { amendment: 'primary', termination: 'danger', indexation: 'success' },
  );
  assert.deepEqual(menuState(settled, true, true, 1), {
    full: false,
    credit: false,
    payment: false,
    payments: true,
    discount: false,
    restore: false,
    delete: true,
  });
  assert.deepEqual(menuState({ ...settled, fullAccrual: null }, true, false), {
    full: false,
    credit: false,
    payment: false,
    payments: true,
  });
});

test('any active payment or deposit credit blocks discounts until the last cancellation', () => {
  for (const isDepositCredit of [false, true]) {
    const row = {
      ...accrual,
      payment: { ...payment, amount: '0.01', fullyPaid: false },
      payments: [{ id: 1, amount: '0.01', date: payment.date, isDepositCredit }],
      remainingAmount: '9999.99',
    };
    const actions = menuState(row, true, true, 1);

    assert.equal(actions.discount, false);
    assert.equal(actions.payment, true);
    assert.equal(actions.delete, true);
    assert.equal(menuState(row, true, false, 1).discount, undefined);
    assert.equal(menuState({ ...row, payment: null, payments: [] }).discount, true);
  }
});

test('payment actions end with deposit credit after deleting payments', () => {
  const partiallyPaid = {
    ...accrual,
    depositCreditAmount: '1000',
    payment: { ...payment, fullyPaid: false },
    payments: [{ id: 1, amount: payment.amount, date: payment.date }],
  };

  assert.deepEqual(
    contractAccrualMenuItems(partiallyPaid, true, true, 1).map(({ value }) => value),
    ['full', 'payment', 'payments', 'discount', 'delete', 'credit'],
  );
});

test('deposit credit is discoverable on rent and explains when it cannot be applied', () => {
  const depositCredit = (row) =>
    contractAccrualMenuItems({ ...accrual, ...row }, true, true, 0).find((item) => item.value === 'credit');
  const balance = { depositCreditAmount: '1000', remainingAmount: '1000' };

  assert.equal(depositCredit({ ...balance, isHoliday: true, adjustment: 'discount' }).disabled, false);
  assert.equal(depositCredit({ depositCreditAmount: '0' }).description, 'Нет доступного остатка обеспечения.');
  assert.equal(depositCredit({ remainingAmount: '0' }).description, 'Нет суммы к оплате.');
  assert.equal(depositCredit({ payment }).description, 'Начисление полностью оплачено.');
  assert.equal(depositCredit({ ...balance, isSecurityDeposit: true }), undefined);
  assert.equal(depositCredit({ ...balance, utility: { status: 'unpaid', canRecordPayment: true } }), undefined);
  assert.equal(menuState({ ...accrual, ...balance }, false).credit, undefined);
});

test('unpaid accrual still offers the permitted actions', () => {
  assert.deepEqual(menuState(accrual), {
    full: true,
    credit: false,
    payment: true,
    payments: false,
    discount: true,
  });
  assert.deepEqual(menuState(accrual, true, false), { full: true, credit: false, payment: true, payments: false });
  assert.deepEqual(menuState(accrual, false, false), {});

  const partiallyPaid = {
    ...accrual,
    payment: { fullyPaid: false, amount: '2000.00', date: payment.date },
    payments: [{ id: 2, amount: '2000.00', date: payment.date }],
  };

  assert.equal(menuState(partiallyPaid, true, false).payments, true);
  assert.equal(
    menuState(
      {
        ...partiallyPaid,
        payments: [...partiallyPaid.payments, { id: 3, amount: '1000.00', date: payment.date }],
      },
      true,
      false,
      1,
    ).delete,
    false,
  );
  assert.equal(menuState(partiallyPaid, false, false).payments, undefined);
});

test('missing deposits precede rent and disappear after charging', async () => {
  const server = await createServer({ server: { middlewareMode: true }, logLevel: 'error' });

  try {
    const { default: Cards } = await server.ssrLoadModule('/src/components/DashboardAccrualCards.vue');
    const render = (depositMissing) => renderToString(createSSRApp(Cards, {
      summary: {
        periodMonth: '2027-02-01', contractAmount: '10000', rent: '10000', difference: '0',
        rentPosted: 1, rentMissing: 2, depositMissing, utilityPosted: 1, utilityMissing: 1,
        previousRent: '0', rentChangePercent: null, tenantAccruals: [],
      },
    }));
    const missing = await render(1);

    assert.match(missing, /Не начислено.*?>\s*4\s*<\/div>.*?Обеспечительный платеж.*?Аренда.*?Коммуналка/s);
    assert.doesNotMatch(await render(0), /Обеспечительный платеж/);
  } finally {
    await server.close();
  }
});

test('accrual modals show the expected colors, amounts and bulk payment confirmation', async () => {
  const server = await createServer({ server: { middlewareMode: true }, logLevel: 'error' });

  try {
    const { default: Modal } = await server.ssrLoadModule(
      '/src/components/ContractAccrualActionModal.vue',
    );

    for (const [kind, expectedClass] of [
      ['manual', 'btn-info'],
      ['discount', 'btn-danger'],
      ['restore', 'btn-success'],
      ['payment', 'btn-info'],
      ['deleteAll', 'btn-danger'],
    ]) {
      const context = {};
      const app = createSSRApp({
        render: () =>
          h(Modal, {
            action: {
              kind,
              row: {
                ...accrual,
                amount: '8000.50',
                remainingAmount: '4500.05',
                fullAccrual,
                deletablePayments: [
                  { id: 1, amount: '2500.25', date: payment.date, deleteUntil: null },
                  { id: 2, amount: '1000.05', date: payment.date, deleteUntil: null },
                ],
              },
            },
            period: 'декабрь 2026',
            saving: false,
            error: '',
          }),
      });

      await renderToString(app, context);
      const submit = context.teleports.body.match(/<button[^>]*type="submit"[^>]*>/)?.[0];
      const classes = submit?.match(/class="([^"]+)"/)?.[1].split(' ') ?? [];

      assert.ok(classes.includes(expectedClass), kind);

      if (kind === 'manual') {
        assert.match(context.teleports.body, /id="accrual-manual-amount"[^>]*value="8000\.50"/);
        assert.match(context.teleports.body, /Новая итоговая сумма/);
      }

      if (kind === 'payment') {
        assert.match(context.teleports.body, /id="accrual-payment-amount"[^>]*value="4500\.05"/);
      }

      if (kind === 'deleteAll') {
        assert.match(
          context.teleports.body,
          /будут удалены 2 платежа на общую сумму 3\u00a0500,30 руб\./,
        );
        assert.doesNotMatch(context.teleports.body, /<select/);
      }
    }
  } finally {
    await server.close();
  }
});

test('payments list shows authors and amounts by date and disables unauthorized payment menus', async () => {
  const server = await createServer({ server: { middlewareMode: true }, logLevel: 'error' });

  try {
    const { default: PaymentsModal } = await server.ssrLoadModule(
      '/src/components/ContractAccrualPaymentsModal.vue',
    );
    const older = { id: 4, amount: '2500.25', date: '2026-12-01', createdByName: 'Анна Петрова' };
    const newer = { id: 2, amount: '1000.05', date: '2026-12-02', createdByName: 'Иван Иванов' };
    const context = {};
    const app = createSSRApp({
      render: () =>
        h(PaymentsModal, {
          period: 'декабрь 2026',
          payments: [older, newer],
          deletablePayments: [{ ...older, deleteUntil: null }],
        }),
    });

    await renderToString(app, context);
    const items = [
      ...context.teleports.body.matchAll(/<li class="list-group-item">([\s\S]*?)<\/li>/g),
    ].map(([, item]) => item);

    assert.equal(items.length, 2);
    assert.match(
      items[0],
      /list-group-item-title text-wrap text-break">\s*Внес Иван Иванов\s*<time class="text-nowrap" datetime="2026-12-02">\s*02\.12\.2026\s*<\/time>/,
    );
    assert.match(items[0], /list-group-item-description">\s*1\u00a0000,05(?:&nbsp;|\u00a0)руб\.\s*<\/div>/);
    assert.match(items[1], /Внес Анна Петрова\s*<time class="text-nowrap" datetime="2026-12-01">/);
    assert.match(items[1], /list-group-item-description">\s*2\u00a0500,25(?:&nbsp;|\u00a0)руб\.\s*<\/div>/);
    assert.match(items[0], /aria-label="Действия с оплатой от 02\.12\.2026[^"]*" disabled/);
    assert.match(items[0], /tabler-icon-dots-vertical/);
    assert.doesNotMatch(items[1], /<button[^>]*\sdisabled(?=\s|>)/);
    assert.match(items[1], /aria-label="Действия с оплатой от 01\.12\.2026/);
    assert.match(items[1], /tabler-icon-dots-vertical/);
  } finally {
    await server.close();
  }
});
