import { createPinia } from 'pinia';
import test from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { build, createServer } from 'vite';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { createRouter, createMemoryHistory } from 'vue-router';
import { formatTableMoney } from '../src/use/tableMoney.ts';

test('table money uses exact decimal strings, two fractional digits and the correct signs', () => {
  assert.deepEqual(formatTableMoney('1000'), { value: '1\u00a0000,00', valueClass: undefined });
  assert.deepEqual(formatTableMoney('-1000.5'), { value: '-1\u00a0000,50', valueClass: 'table-money-negative' });
  assert.equal(formatTableMoney('9007199254740993.125').value, '9\u00a0007\u00a0199\u00a0254\u00a0740\u00a0993,13');
  assert.deepEqual(formatTableMoney('1000', true), { value: '+1\u00a0000,00', valueClass: 'text-green' });
  assert.deepEqual(formatTableMoney('-0.001', true), { value: '0,00', valueClass: 'text-green' });
});


test('DataTable paginates complete lists by default and preserves server pages', async () => {
  const server = await createServer({ server: { middlewareMode: true }, logLevel: 'error' });

  try {
    const { default: DataTable } = await server.ssrLoadModule('/src/components/ui/DataTable.vue');

    const { useUserPreferencesStore } = await server.ssrLoadModule('/src/store/userPreferences.ts');

    async function render(props, slots, values = {}) {
      const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/records/:id', component: { render: () => null } }],
      });
      const app = createSSRApp({
        render: () =>
          h(DataTable, { preferenceName: 'renters', columns: [{ key: 'name', label: 'Name' }], caption: 'Records', ...props }, slots),
      });

      const pinia = createPinia();

      app.use(pinia);
      app.use(router);
      useUserPreferencesStore(pinia).values = values;

      return renderToString(app);
    }

    const rows = Array.from({ length: 45 }, (_, i) => ({ id: i + 1, name: 'record-' + (i + 1) }));
    const createMenu = await render({
      rows: [],
      createAction: {
        label: 'Добавить начисление',
        mobileText: 'Начисление',
        text: 'Добавить начисление',
        variant: 'secondary',
        items: [{ value: 'securityDeposit', label: 'Обеспечительный платёж', run() {} }],
      },
    });

    assert.match(createMenu, /<button[^>]*btn-secondary dropdown-toggle[^>]*aria-label="Добавить начисление"[^>]*aria-haspopup="menu"/);
    assert.match(createMenu, /<span class="d-md-none">\s*Начисление\s*<\/span>/);

    const client = await render({ rows });
    const remote = await render({ rows: rows.slice(20, 40), total: 100, page: 2 });
    const mobile = await render({
      mobileList: true,
      rows: [rows[0], { ...rows[1], isDeleted: true }, rows[2]],
      rowRoute: (row) => '/records/' + row.id,
      deleteEndpoint: '/api/records',
    }, { mobileDetails: ({ row }) => 'Details for ' + row.name }, { 'table.renters.page-size': 2 });
    const list = mobile.match(/<ul[^>]*aria-label="Records"[\s\S]*?<\/ul>/)?.[0] ?? '';

    assert.match(list, /href="\/records\/1"/);
    assert.doesNotMatch(list, /href="\/records\/2"|record-3/);
    assert.match(list, /Details for record-1/);
    assert.match(list, /Удалено/);

    function actionButtonStates(markup) {
      return [...markup.matchAll(/<button\b[^>]*aria-label="Действия"[^>]*>/g)]
        .map(([button]) => /\sdisabled(?=\s|>)/.test(button));
    }

    assert.deepEqual(actionButtonStates(list), [false, true]);

    const mixedMenus = await render({
      rows: rows.slice(0, 3),
      mobileList: true,
      rowMenu: (row) => row.id === 2
        ? []
        : [{ value: 'edit', label: 'Изменить', disabled: row.id === 3, run() {} }],
    });
    const reservedMenu = await render({ rows: rows.slice(0, 1), mobileList: true, showRowMenu: true });

    assert.deepEqual(actionButtonStates(mixedMenus), [false, true, true, false, true, true]);
    assert.deepEqual(actionButtonStates(reservedMenu), [true, true]);

    const previewList = await render({
      rows: rows.slice(0, 1),
      mobileList: true,
      mobileTitleClass: () => 'text-danger',
      rowAction() {},
      rowLabel: (row) => 'Открыть ' + row.name,
    });

    assert.match(previewList, /class="(?=[^"]*\blist-group-item-title\b)(?=[^"]*\btext-danger\b)[^"]*"/);
    assert.match(previewList, /<button[^>]*stretched-link[^>]*aria-label="Открыть record-1">record-1<\/button>/);
    assert.deepEqual(actionButtonStates(client), []);

    const tableContainer = mobile.match(/<div[^>]*class="[^"]*data-table-container[^"]*"/)?.[0];
    const columnsMenu = mobile.match(/<details[^>]*class="[^"]*data-table-columns[^"]*"/)?.[0];

    for (const element of [tableContainer, columnsMenu]) {
      assert.ok(element);
      assert.match(element, /\bd-none\b/);
      assert.match(element, /\bd-md-block\b/);
    }

    const excel = { id: 'excel', type: 'export', endpoint: '/export', filename: 'report.xlsx' };
    const creation = { label: 'Добавить запись', mobileText: 'Запись', run() {} };
    const direct = await render({ rows: [], showFilterReset: true, createAction: creation, actions: [excel] });
    const labelledExport = await render({ rows: [], actions: [{ ...excel, label: 'Excel' }] });
    const refresh = { id: 'refresh', type: 'button', label: 'Обновить', title: 'Обновить таблицу', variant: 'primary', run() {} };
    const grouped = await render({
      rows: [],
      createAction: creation,
      actions: [excel, refresh, { ...refresh, id: 'another', label: 'Другая команда' }],
    });

    const primary = direct.match(/<div class="data-table-primary-actions">([\s\S]*?)<\/div>/)?.[1];

    assert.ok(primary);
    assert.match(primary, /<span class="d-md-none">Запись<\/span><span class="d-none d-md-inline">Добавить<\/span>/);
    assert.match(primary, /aria-label="Сбросить фильтры"[\s\S]*aria-label="Добавить запись"[\s\S]*aria-label="Скачать таблицу в Excel"[\s\S]*aria-label="Выбрать столбцы"/);
    assert.match(primary, /class="(?=[^"]*\bbtn-icon\b)(?=[^"]*\bbtn-success\b)[^"]*\bdata-table-export-button\b[^"]*"/);
    assert.match(labelledExport, /<button[^>]*data-table-export-button[^>]*>[\s\S]*?<span>\s*Excel\s*<\/span><\/button>/);
    assert.doesNotMatch(primary, />\s*Excel\s*</);
    assert.match(grouped, /title="Добавить запись"[\s\S]*title="Скачать таблицу в Excel"[\s\S]*title="Действия"/);
    assert.match(grouped, /aria-haspopup="menu"/);
    assert.doesNotMatch(grouped, /title="Обновить таблицу"/);

    for (const [value, valueClass] of [
      ['-100,00 ₽', 'table-money-negative'],
      ['+100,00 ₽', 'text-green'],
      ['0,00 ₽', 'text-green'],
    ]) {
      const summary = await render({
        rows: [],
        columns: [{ key: 'name', label: 'Арендатор' }, { key: 'debt', label: 'Долг' }],
        summary: { label: 'Итого', values: { debt: { value, valueClass } } },
      });

      assert.ok(summary.includes('<span class="' + valueClass + '">' + value + '</span>'), value);
      assert.match(summary, /data-label="Долг"/);
    }

    const withDifference = await render({
      rows: [],
      summary: { label: 'Итого', values: {}, action: { label: 'Разница', ...formatTableMoney('100', true) } },
    }, { rowActions: () => null });
    const differenceRow = withDifference.match(/<tfoot[\s\S]*?<\/tfoot>/)?.[0] ?? '';

    assert.match(differenceRow, /aria-label="Разница \+100,00"/);
    assert.match(differenceRow, /\+100,00/);
    assert.doesNotMatch(differenceRow, /data-label="Разница"|>\s*Разница\s*</);

    assert.deepEqual(
      [
        client.includes('record-20'),
        client.includes('record-21'),
        client.includes('Страница 3'),
        remote.includes('record-21'),
        remote.includes('record-40'),
        remote.includes('Страница 5'),
      ],
      [true, false, true, true, true, true],
    );
  } finally {
    await server.close();
  }
});

test('contract tables render the payment deadline and right-align the rent amount', async () => {
  const server = await createServer({ server: { middlewareMode: true }, logLevel: 'error' });

  try {
    const { default: ContractTable } = await server.ssrLoadModule('/src/components/ContractTable.vue');
    const { default: RentalContractsTable } = await server.ssrLoadModule('/src/components/RentalContractsTable.vue');
    const item = {
      id: 1,
      contractNum: 'Тестовый договор',
      contractType: { name: 'Аренда' },
      contractDate: '2026-12-01',
      effectiveEnd: '2027-11-30',
      paymentDueDate: '2027-01-05',
      monthlyPayment: '1000',
      renter: { name: 'Арендатор' },
      space: { name: 'Помещение', square: '12', object: { name: 'Объект' } },
      increasePercent: null,
      status: 'active',
      isSigned: true,
    };

    function renderTable(component, props) {
      const app = createSSRApp({ render: () => h(component, { items: [item], mobileList: true, ...props }) });

      app.use(createPinia());
      app.use(createRouter({ history: createMemoryHistory(), routes: [] }));

      return renderToString(app);
    }

    const html = await renderTable(ContractTable, { preferenceName: 'contracts' });
    const heading = html.match(/<th\b[^>]*class="text-end[^"]*"[^>]*>[\s\S]*?<\/th>/)?.[0];
    const amount = html.match(/<td\b[^>]*data-label="Аренда руб\/мес\."[^>]*>[\s\S]*?<\/td>/)?.[0];

    assert.match(heading ?? '', /Аренда руб\/мес\./);
    assert.match(amount ?? '', /class="text-end"/);
    assert.match(amount ?? '', /1\u00a0000,00/);
    assert.doesNotMatch(amount ?? '', /₽|1\u00a0000,00\s*руб/);
    const deadline = html.match(/<td\b[^>]*data-label="Оплатить до"[^>]*>[\s\S]*?<\/td>/)?.[0];

    assert.match(deadline ?? '', /05\.01\.2027/);
    assert.match(html, /Оплатить до 05\.01\.2027/);

    const objectTable = await renderTable(RentalContractsTable, {
      caption: 'Помещения', showObject: false, showPaymentDueDate: true,
    });
    const objectRent = objectTable.match(/<td\b[^>]*data-label="Аренда в месяц, руб"[^>]*>[\s\S]*?<\/td>/)?.[0];

    assert.match(objectRent ?? '', /1\u00a0000,00[\s\S]*?<div class="small text-secondary">\s*Оплатить до 05\.01\.2027<\/div>/);
  } finally {
    await server.close();
  }
});

test('table money displays inline details with the secondary text style by default', async () => {
  const server = await createServer({ server: { middlewareMode: true }, logLevel: 'error' });

  try {
    const { default: TableMoneyWithDetails } = await server.ssrLoadModule('/src/components/ui/TableMoneyWithDetails.vue');

    async function renderDetails(detailsClass) {
      const app = createSSRApp({
        render: () => h(TableMoneyWithDetails, {
          amount: '1000',
          details: 'СКИДКА (70 %) = 2\u00a0333,33',
          detailsClass,
        }, {
          icon: () => h('svg', { 'aria-hidden': 'true', stroke: 'currentColor' }),
        }),
      });

      return renderToString(app);
    }

    const html = await renderDetails();
    const [, classes, details] = html.match(/<div class="([^"]+)">([^]*?)<\/div>/) ?? [];

    assert.match(html, /<div><span[^>]*>1\u00a0000,00<\/span><\/div>/);
    assert.ok(classes?.split(' ').includes('text-secondary'));
    assert.ok(classes?.split(' ').includes('small'));
    assert.equal(details?.replace(/<!--[^]*?-->/g, ''), '<svg aria-hidden="true" stroke="currentColor"></svg> СКИДКА (70 %) = 2\u00a0333,33');

    const customHtml = await renderDetails('text-orange fw-semibold');
    const customClasses = customHtml.match(/<div class="([^"]+)">/)?.[1].split(' ');

    assert.ok(customClasses?.includes('text-orange'));
    assert.ok(customClasses?.includes('small'));
    assert.ok(!customClasses?.includes('text-secondary'));
  } finally {
    await server.close();
  }
});

test('the production table updates actions and saves columns, sorting and deleted visibility', async (t) => {
  const saved = new Map();

  t.mock.method(globalThis, 'fetch', async (path, options) => {
    if (path === '/api/me/preferences') return Response.json({ values: {} });

    saved.set(path.split('/').at(-1), JSON.parse(options.body).value);

    return new Response(null, { status: 204 });
  });

  const entry = fileURLToPath(new URL('./data-table-actions-test-entry.js', import.meta.url));
  const [{ output }] = await build({
    logLevel: 'silent',
    define: { 'process.env.NODE_ENV': JSON.stringify('production') },
    build: {
      write: false,
      manifest: false,
      lib: { entry, formats: ['es'], fileName: 'data-table-actions-test' },
    },
    plugins: [
      {
        name: 'data-table-actions-test',
        resolveId(id) {
          if (id === entry) return '\0' + entry;
        },
        load(id) {
          if (id !== '\0' + entry) return;

          return `
            import { createRenderer, h, nextTick, ref } from 'vue';
            import { createPinia } from 'pinia';
            import { createMemoryHistory, createRouter } from 'vue-router';
            import DataTable from '/src/components/ui/DataTable.vue';
            import { useAuthStore } from '/src/store/auth.ts';
            import { useUserPreferencesStore } from '/src/store/userPreferences.ts';

            export async function check() {
              const renderer = createRenderer({
                createElement: (tag) => ({ tag, children: [] }),
                createText: (text) => ({ text }),
                createComment: () => ({}),
                insert(node, parent, anchor) {
                  node.parent = parent;
                  const position = parent.children.indexOf(anchor);
                  parent.children.splice(position < 0 ? parent.children.length : position, 0, node);
                },
                remove(node) {
                  const { children } = node.parent;
                  children.splice(children.indexOf(node), 1);
                },
                parentNode: (node) => node.parent,
                nextSibling: (node) => node.parent.children[node.parent.children.indexOf(node) + 1],
                setText: (node, text) => { node.text = text; },
                setElementText: (node, text) => { node.text = text; },
                patchProp(node, key, previous, value) { node[key] = value; },
              });
              const canAct = ref(false);
              const deleteEndpoint = ref(undefined);
              const loading = ref(false);
              let selectedColumns;
              const props = {
                preferenceName: 'accruals',
                columns: [{ key: 'name', label: 'Период' }, { key: 'amount', label: 'Начислено' }],
                rows: [{ id: 1, name: 'декабрь 2026', amount: '1200' }],
                total: 45,
                caption: 'Начисления',
                onColumnsChange: (columns) => { selectedColumns = columns; },
              };
              let createClicks = 0;
              const createAction = ref();
              const app = renderer.createApp({
                render: () => h(DataTable, {
                  ...props,
                  deleteEndpoint: deleteEndpoint.value,
                  createAction: createAction.value,
                  loading: loading.value,
                }, canAct.value ? { rowActions: () => h('button', 'Действия') } : {}),
              });
              const pinia = createPinia();
              const auth = useAuthStore(pinia);
              const preferences = useUserPreferencesStore(pinia);
              preferences.bindUser(1);
              app.use(pinia);
              app.use(createRouter({ history: createMemoryHistory(), routes: [] }));
              const root = { children: [] };
              const hasButton = (node) => (
                (node.tag === 'button' && node.text === 'Действия') ||
                (node.children || []).some(hasButton)
              );
              function all(node, matches) {
                return [
                  ...(matches(node) ? [node] : []),
                  ...(node.children || []).flatMap((child) => all(child, matches)),
                ];
              }
              function hasTrailingColumnIcon() {
                const [toolbar] = all(root, (node) => node.class === 'data-table-primary-actions');
                const [trigger, ...others] = all(root, (node) => node.tag === 'summary');
                const last = toolbar?.children.filter((node) => node.tag).at(-1);

                return trigger?.['aria-label'] === 'Выбрать столбцы'
                  && trigger.class.split(' ').includes('btn-outline-secondary')
                  && others.length === 0
                  && last?.tag === 'details'
                  && all(last, (node) => node === trigger).length === 1
                  && all(trigger, (node) => !!node.text?.trim()).length === 0;
              }
              app.mount(root);
              const before = hasButton(root);
              const iconBeforeRowActions = hasTrailingColumnIcon();
              const [initialTrigger] = all(root, (node) => node.tag === 'summary');
              canAct.value = true;
              await nextTick();
              const after = hasButton(root);
              const iconWithRowActions = hasTrailingColumnIcon();
              canAct.value = false;
              await nextTick();
              const revoked = hasButton(root);
              const [sortButton] = all(root, (node) => node.tag === 'button' && node.class === 'data-table-sort');
              sortButton.onClick();
              await nextTick();
              const firstSort = preferences.values['table.accruals.sort'];
              sortButton.onClick();
              await nextTick();
              const secondSort = preferences.values['table.accruals.sort'];
              const [firstColumn, lastColumn] = all(root, (node) => node.tag === 'input' && node.type === 'checkbox');
              firstColumn.onChange();
              await nextTick();
              firstColumn.onChange();
              await nextTick();
              lastColumn.onChange();
              await nextTick();
              const visible = selectedColumns;
              const finalSort = preferences.values['table.accruals.sort'];
              const lastColumnDisabled = firstColumn.disabled;
              const headingsAfterHide = all(root, (node) => node.role === 'columnheader').length;
              const iconAfterHide = hasTrailingColumnIcon();
              const stableTrigger = all(root, (node) => node === initialTrigger).length === 1;
              const findRibbon = () => all(root, (node) => node.tag === 'button' &&
                node.class?.includes('data-table-deleted-ribbon'))[0];
              function ribbonState() {
                const button = findRibbon();
                const [label] = all(button, (node) => node.class === 'data-table-deleted-ribbon-label');
                return [button.type, button.class, button['aria-label'], button.title, label?.text, !!button.disabled];
              }
              deleteEndpoint.value = '/api/records';
              auth.user = { id: 1, roles: ['ROLE_LAWYER'] };
              await nextTick();
              const ribbonForLawyer = !!findRibbon();
              createAction.value = { label: 'Добавить начисление', mobileText: 'Начисление', variant: 'secondary', run: () => { createClicks++; } };
              await nextTick();
              const findCreateButton = () => {
                const [actions] = all(root, (node) => node.class === 'data-table-actions');
                return all(actions, (node) => node.tag === 'button' && node.title === 'Добавить начисление')[0];
              };
              const createForLawyer = findCreateButton()?.title;
              findCreateButton().onClick();
              auth.user = { id: 1, roles: ['ROLE_ADMIN'] };
              await nextTick();
              const ribbonWhenHidden = ribbonState();
              const ribbonTitles = all(root, (node) =>
                node.tag === 'button' && node.class?.split(' ').includes('ribbon')).map((node) => node.title);
              const createIsSecondary = findCreateButton().class.split(' ').includes('btn-secondary');
              createAction.value = { ...createAction.value, disabled: true };
              await nextTick();
              const createDisabled = !!findCreateButton().disabled;
              const [deleteButton] = all(root, (node) => node.tag === 'button' &&
                node['aria-label'] === 'Действия');
              const rowButtonClass = deleteButton?.class.split(' ').sort().join(' ');
              findRibbon().onClick();
              await nextTick();
              const ribbonWhenShown = ribbonState();
              findRibbon().onClick();
              await nextTick();
              const ribbonAfterHide = ribbonState();
              loading.value = true;
              await nextTick();
              const disabledWhileLoading = !!findRibbon().disabled;
              deleteEndpoint.value = undefined;
              await nextTick();
              const ribbonWithoutRestore = !!findRibbon();
              app.unmount();
              return {
                before, after, revoked, firstSort, secondSort, visible, finalSort, lastColumnDisabled,
                headingsAfterHide, iconBeforeRowActions, iconWithRowActions, iconAfterHide, stableTrigger,
                ribbonForLawyer, ribbonWhenHidden, ribbonWhenShown, ribbonAfterHide,
                disabledWhileLoading, ribbonWithoutRestore, rowButtonClass,
                createForLawyer, ribbonTitles, createIsSecondary, createDisabled, createClicks,
              };
            }
          `;
        },
      },
    ],
  });
  const { code } = output.find((asset) => asset.type === 'chunk' && asset.isEntry);
  const { check } = await import(
    'data:text/javascript;base64,' + Buffer.from(code).toString('base64')
  );

  assert.deepEqual(await check(), {
    before: false,
    after: true,
    revoked: false,
    firstSort: 'name',
    secondSort: '-name',
    visible: ['name'],
    finalSort: '',
    lastColumnDisabled: true,
    headingsAfterHide: 1,
    iconBeforeRowActions: true,
    iconWithRowActions: true,
    iconAfterHide: true,
    stableTrigger: true,
    ribbonForLawyer: false,
    createForLawyer: 'Добавить начисление',
    ribbonTitles: ['Показывать удаленные'],
    createIsSecondary: true,
    createDisabled: true,
    createClicks: 1,
    ribbonWhenHidden: ['button', 'ribbon data-table-deleted-ribbon bg-secondary', 'Показывать удаленные', 'Показывать удаленные', 'Показывать удаленные', false],
    ribbonWhenShown: ['button', 'ribbon data-table-deleted-ribbon bg-red', 'Скрыть удаленные', 'Скрыть удаленные', 'Скрыть удаленные', false],
    ribbonAfterHide: ['button', 'ribbon data-table-deleted-ribbon bg-secondary', 'Показывать удаленные', 'Показывать удаленные', 'Показывать удаленные', false],
    disabledWhileLoading: true,
    ribbonWithoutRestore: false,
    rowButtonClass: 'btn btn-ghost-secondary btn-icon',
  });

  await new Promise(setImmediate);
  assert.deepEqual(Object.fromEntries(saved), {
    'table.accruals.hidden-columns': ['amount'],
    'table.accruals.show-deleted': false,
    'table.accruals.sort': '',
  });
});
