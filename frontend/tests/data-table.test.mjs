import { createPinia } from 'pinia';
import test from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { build, createServer } from 'vite';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { createRouter, createMemoryHistory } from 'vue-router';

test('DataTable paginates complete lists by default and preserves server pages', async () => {
  const server = await createServer({ server: { middlewareMode: true }, logLevel: 'error' });

  try {
    const { default: DataTable } = await server.ssrLoadModule('/src/components/ui/DataTable.vue');

    async function render(props) {
      const router = createRouter({ history: createMemoryHistory(), routes: [] });
      const app = createSSRApp({
        render: () =>
          h(DataTable, { columns: [{ key: 'name', label: 'Name' }], caption: 'Records', ...props }),
      });

      app.use(createPinia());
      app.use(router);

      return renderToString(app);
    }

    const rows = Array.from({ length: 45 }, (_, i) => ({ id: i + 1, name: 'record-' + (i + 1) }));
    const client = await render({ rows });
    const remote = await render({ rows: rows.slice(20, 40), total: 100, page: 2 });
    const excel = { id: 'excel', type: 'export', endpoint: '/export', filename: 'report.xlsx' };
    const creation = { label: 'Добавить запись', run() {} };
    const direct = await render({ rows: [], createAction: creation, actions: [excel] });
    const grouped = await render({
      rows: [],
      createAction: creation,
      actions: [excel, { id: 'refresh', type: 'button', label: 'Обновить', title: 'Обновить таблицу', variant: 'primary', run() {} }],
    });

    assert.ok(direct.indexOf('title="Добавить запись"') < direct.indexOf('title="Скачать таблицу в Excel"'));
    assert.ok(grouped.indexOf('title="Добавить запись"') < grouped.indexOf('title="Действия"'));
    assert.match(grouped, /aria-haspopup="menu"/);
    assert.doesNotMatch(grouped, /title="Скачать таблицу в Excel"|title="Обновить таблицу"/);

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

test('the production table updates actions, columns, sorting and deleted visibility', async () => {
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
              const showDeleted = ref(false);
              const loading = ref(false);
              let visibilityChanges = 0;
              let selectedColumns;
              let requestedSort;
              const props = {
                columns: [{ key: 'name', label: 'Период' }, { key: 'amount', label: 'Начислено' }],
                rows: [{ id: 1, name: 'декабрь 2026', amount: '1200' }],
                total: 45,
                caption: 'Начисления',
                onColumnsChange: (columns) => { selectedColumns = columns; },
                onSortChange: (sort) => { requestedSort = sort; },
                onVisibilityChanged: () => { visibilityChanges++; },
                'onUpdate:showDeleted': (value) => { showDeleted.value = value; },
              };
              let createClicks = 0;
              const createAction = ref();
              const app = renderer.createApp({
                render: () => h(DataTable, {
                  ...props,
                  deleteEndpoint: deleteEndpoint.value,
                  createAction: createAction.value,
                  showDeleted: showDeleted.value,
                  loading: loading.value,
                }, canAct.value ? { rowActions: () => h('button', 'Действия') } : {}),
              });
              const pinia = createPinia();
              const auth = useAuthStore(pinia);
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
                const cells = all(root, (node) => node.tag === 'th');
                const [trigger, ...others] = all(root, (node) => node.tag === 'summary');

                return trigger?.['aria-label'] === 'Выбрать столбцы'
                  && trigger.class.split(' ').includes('btn-outline-secondary')
                  && others.length === 0
                  && all(cells.at(-1), (node) => node === trigger).length === 1
                  && all(trigger, (node) => !!node.text?.trim()).length === 0;
              }
              app.mount(root);
              const before = hasButton(root);
              const iconInDataHeading = hasTrailingColumnIcon();
              const [initialTrigger] = all(root, (node) => node.tag === 'summary');
              canAct.value = true;
              await nextTick();
              const after = hasButton(root);
              const iconInActionsHeading = hasTrailingColumnIcon();
              canAct.value = false;
              await nextTick();
              const revoked = hasButton(root);
              const [sortButton] = all(root, (node) => node.tag === 'button' && node.class === 'data-table-sort');
              sortButton.onClick();
              await nextTick();
              const firstSort = requestedSort;
              sortButton.onClick();
              await nextTick();
              const secondSort = requestedSort;
              const [firstColumn, lastColumn] = all(root, (node) => node.tag === 'input' && node.type === 'checkbox');
              firstColumn.onChange();
              await nextTick();
              firstColumn.onChange();
              await nextTick();
              lastColumn.onChange();
              await nextTick();
              const visible = selectedColumns;
              const finalSort = requestedSort;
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
              createAction.value = { label: 'Добавить начисление', variant: 'secondary', run: () => { createClicks++; } };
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
                node['aria-label'] === 'Удалить запись');
              const rowButtonClass = deleteButton?.class;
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
                headingsAfterHide, iconInDataHeading, iconInActionsHeading, iconAfterHide, stableTrigger,
                ribbonForLawyer, ribbonWhenHidden, ribbonWhenShown, ribbonAfterHide,
                disabledWhileLoading, ribbonWithoutRestore, visibilityChanges, rowButtonClass,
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
    firstSort: { key: 'name', direction: 'asc' },
    secondSort: { key: 'name', direction: 'desc' },
    visible: ['name'],
    finalSort: null,
    lastColumnDisabled: true,
    headingsAfterHide: 1,
    iconInDataHeading: true,
    iconInActionsHeading: true,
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
    visibilityChanges: 2,
    rowButtonClass: 'btn btn-outline-secondary btn-sm btn-icon',
  });
});
