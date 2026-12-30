import assert from 'node:assert/strict';
import test from 'node:test';
import { createServer } from 'vite';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';

test('utility debt controls card highlights and mobile labels independently of payment progress', async () => {
  const server = await createServer({ server: { middlewareMode: true, hmr: false }, logLevel: 'error' });

  try {
    const { default: Day } = await server.ssrLoadModule('/src/components/ui/PaymentDueDay.vue');
    const { default: Order } = await server.ssrLoadModule('/src/components/ui/PaymentOrderSelect.vue');
    const { default: Cards } = await server.ssrLoadModule('/src/components/DashboardDebtCards.vue');
    const { default: Item } = await server.ssrLoadModule('/src/components/ContractAccrualListItem.vue');
    const render = (component, props) => renderToString(createSSRApp({ render: () => h(component, props) }));
    const day = (lastDay) => render(Day, { id: 'day', modelValue: '18', lastDay });

    assert.doesNotMatch(await day(false), / disabled/);
    assert.match(await day(true), /<input(?=[^>]*type="checkbox")[^>]* checked/);
    assert.match(await day(true), /id="day"[^>]*disabled/);
    assert.match(await render(Order, { id: 'order', modelValue: 'credit' }), /<option(?=[^>]*value="credit")[^>]* selected/);

    const summary = {
      periodMonth: '2027-01-01', paymentMonth: '2027-01-01', rentDue: '0', depositDue: '0',
      charged: '100', paid: '100', remaining: '0', utilityUnpaid: 0, utilityPartial: 1, utilityPaid: 1,
      received: '0', previousReceived: '0', receivedChangePercent: null, days: [], objectDebts: [],
    };
    const before = await render(Cards, { summary: { ...summary, utilityDebt: 0 } });
    const after = await render(Cards, { summary: { ...summary, utilityDebt: 1 } });

    assert.doesNotMatch(before, /data-dashboard-accent="red"/);
    assert.equal(after.match(/data-dashboard-accent="red"/g)?.length, 2);

    for (const html of [before, after]) assert.match(html, /Коммуналка 50,0/);

    const item = (hasDebt) => render(Item, {
      withinContract: true, period: 'январь 2027', showDueDate: true,
      accrual: {
        accrualType: 'utility', utility: { status: 'partial', hasDebt }, amount: null,
        paymentDueDate: '2027-02-18', paymentDueReached: hasDebt,
      },
    });

    assert.match(await item(false), /Частично оплачено/);
    assert.match(await item(true), /Долг · частично оплачено/);
  } finally {
    await server.close();
  }
});
