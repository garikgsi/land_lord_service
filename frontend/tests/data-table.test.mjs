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

test('the production table updates actions, visible columns and requests server sorting', async () => {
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
              let selectedColumns;
              let requestedSort;
              const props = {
                columns: [{ key: 'name', label: 'Период' }, { key: 'amount', label: 'Начислено' }],
                rows: [{ id: 1, name: 'декабрь 2026', amount: '1200' }],
                total: 45,
                caption: 'Начисления',
                onColumnsChange: (columns) => { selectedColumns = columns; },
                onSortChange: (sort) => { requestedSort = sort; },
              };
              const app = renderer.createApp({
                render: () => h(DataTable, props, canAct.value
                  ? { rowActions: () => h('button', 'Действия') }
                  : {}),
              });
              app.use(createPinia());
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
              app.unmount();
              return {
                before, after, revoked, firstSort, secondSort, visible, finalSort, lastColumnDisabled,
                headingsAfterHide, iconInDataHeading, iconInActionsHeading, iconAfterHide, stableTrigger,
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
  });
});
