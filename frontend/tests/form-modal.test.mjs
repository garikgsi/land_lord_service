import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { build } from 'vite';

test('selecting an amount in the payment or discount form does not dismiss the dialog', async () => {
  const entry = fileURLToPath(new URL('./form-modal-test-entry.js', import.meta.url));
  const [{ output }] = await build({
    logLevel: 'silent',
    define: { 'process.env.NODE_ENV': JSON.stringify('production') },
    build: { write: false, manifest: false, lib: { entry, formats: ['es'] } },
    plugins: [
      {
        name: 'form-modal-test',
        resolveId: (id) => (id === entry ? '\0' + entry : undefined),
        load: (id) =>
          id === '\0' + entry
            ? `
          import { createRenderer, h, markRaw } from 'vue';
          import Modal from '/src/components/ContractAccrualActionModal.vue';

          export function check(kind, amountId) {
            const node = (tag) => markRaw({
              tag,
              children: [],
              props: {},
              addEventListener() {},
              removeEventListener() {},
              showModal() {},
              close() {},
              getBoundingClientRect: () => ({ left: 100, top: 100, right: 500, bottom: 400 }),
            });
            const root = node('root');
            const body = node('body');
            const renderer = createRenderer({
              createElement: node, createText: node, createComment: node,
              insert(child, parent, anchor) {
                child.parent = parent;
                const index = parent.children.indexOf(anchor);
                parent.children.splice(index < 0 ? parent.children.length : index, 0, child);
              },
              remove(child) { child.parent.children.splice(child.parent.children.indexOf(child), 1); },
              parentNode: (child) => child.parent,
              nextSibling: (child) => child.parent.children[child.parent.children.indexOf(child) + 1],
              setText() {},
              setElementText() {},
              patchProp(child, key, _, value) { child.props[key] = value; },
              querySelector: () => body,
            });
            let closed = 0;
            const app = renderer.createApp({
              render: () => h(Modal, {
                action: { kind, row: { amount: '1000.00', remainingAmount: '750.00', deletablePayments: [] } },
                period: 'декабрь 2026',
                monthlyPayment: '1000.00',
                saving: false, error: '',
                onClose: () => { closed++; },
              }),
            });
            const tree = (element) => [element, ...element.children.flatMap(tree)];
            app.mount(root);
            const dialog = tree(body).find((element) => element.tag === 'dialog');
            const input = tree(dialog).find((element) => element.props.id === amountId);
            if (!input) throw Error('Amount input missing: ' + amountId);

            const event = (target, clientX) => ({
              target, currentTarget: dialog, clientX, clientY: 200, pointerId: 1,
              isPrimary: true, button: 0, preventDefault() {},
            });
            const press = (target, x) => dialog.props.onPointerdownCapture?.(event(target, x));
            const click = (x) => dialog.props.onClick(event(dialog, x));

            // A click after a drag can be retargeted to the dialog by the browser.
            press(input, 250);
            click(50);
            const selectedAmount = closed;

            press(dialog, 50);
            click(250);
            const draggedIn = closed;

            press(dialog, 50);
            click(50);
            const clickedBackdrop = closed;

            dialog.props.onCancel(event(dialog, 250));
            const escaped = closed;
            app.unmount();

            return [selectedAmount, draggedIn, clickedBackdrop, escaped];
          }
        `
            : undefined,
      },
    ],
  });
  const { code } = output.find((asset) => asset.type === 'chunk' && asset.isEntry);
  const folder = await mkdtemp(join(tmpdir(), 'form-modal-test-'));

  try {
    const bundle = join(folder, 'client.mjs');

    await writeFile(bundle, code);
    const { check } = await import(pathToFileURL(bundle).href);

    assert.deepEqual(
      [
        check('payment', 'accrual-payment-amount'),
        check('discount', 'accrual-discount-amount'),
        check('discount', 'accrual-discount-percent'),
      ],
      [
        [0, 0, 1, 2],
        [0, 0, 1, 2],
        [0, 0, 1, 2],
      ],
    );
  } finally {
    await rm(folder, { recursive: true, force: true });
  }
});
