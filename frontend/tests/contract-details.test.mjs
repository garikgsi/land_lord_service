import test from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'vite';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { createRouter, createMemoryHistory } from 'vue-router';

test('contract preview formats rent and security payment as ruble amounts', async () => {
  const server = await createServer({ server: { middlewareMode: true }, logLevel: 'error' });

  try {
    const { default: ContractDetails } = await server.ssrLoadModule('/src/components/ContractDetails.vue');
    const contract = {
      contractNum: '1/СОЛ-2/4/5/6',
      contractType: { name: 'Аренда', usesArea: true },
      space: { id: 1, name: 'Помещение', square: '139.65', object: { id: 2, name: 'Солянка' } },
      landLord: { id: 3, name: 'Арендодатель', color: null },
      renter: { id: 4, name: 'Арендатор' },
      contractDate: '2026-06-24',
      expiryDate: '2031-09-30',
      utilityPayment: 'agent',
      status: 'active',
      isSigned: true,
      monthlyPayment: '1260000',
      securityPayment: '12345.6',
      increasePercent: null,
    };

    async function details(payment) {
      const app = createSSRApp({
        render: () => h(ContractDetails, { contract: { ...contract, securityPayment: payment } }),
      });

      app.use(createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/:pathMatch(.*)*', component: { render: () => null } }],
      }));
      const html = (await renderToString(app)).replaceAll(/<!--.*?-->/g, '');

      return Object.fromEntries(
        [...html.matchAll(/<dt[^>]*>([^<]+)<\/dt><dd[^>]*>([^<]+)<\/dd>/g)]
          .map(([, label, value]) => [label.trim(), value.trim()]),
      );
    }

    const fields = await details(contract.securityPayment);

    assert.equal(fields['Ежемесячный платёж'], '1\u00a0260\u00a0000,00\u00a0₽');
    assert.equal(fields['Обеспечительный платёж'], '12\u00a0345,60\u00a0₽');
    assert.equal((await details('0'))['Обеспечительный платёж'], '0,00\u00a0₽');
    assert.equal(fields['Площадь'], '139,65 м²');
  } finally {
    await server.close();
  }
});
