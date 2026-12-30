import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { build } from 'vite';

test('accrual modals guard backdrop clicks and require a matching overpayment confirmation', async () => {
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
          import { createRenderer, h, markRaw, nextTick } from 'vue';
          import Modal from '/src/components/ContractAccrualActionModal.vue';

          export async function check(kind, amountId, overpay = false) {
            const node = (tag) => markRaw({
              tag,
              children: [],
              props: {},
              addEventListener(type, handler) { this[type] = handler; },
              querySelector() { return null; },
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
              setElementText(child, text) { child.text = text; },
              patchProp(child, key, _, value) { child.props[key] = value; },
              querySelector: () => body,
            });
            let closed = 0;
            const payments = [];
            const app = renderer.createApp({
              render: () => h(Modal, {
                action: { kind, row: {
                  amount: '1000.00', remainingAmount: '750.00',
                  isSecurityDeposit: overpay === 'deposit', deletablePayments: [],
                } },
                period: 'декабрь 2026',
                monthlyPayment: '1000.00',
                saving: false, error: '',
                onClose: () => { closed++; },
                onSave: (payload) => payments.push(payload),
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
            if (overpay) {
              const submit = () => tree(dialog).find(el => el.tag === 'form').props.onSubmit(event(input, 0));
              const enter = async (el, value) => {
                el.value = value;
                el.input({ target: el });
                await nextTick();
              };
              const cancelPayment = (label) => {
                const cancel = tree(dialog).find(el => el.tag === 'button' && el.text === label);
                if (cancel?.props.type !== 'button') throw Error('Missing button: ' + label);
                cancel.props.onClick();
                app.unmount();
                return { closed, payments };
              };
              const checkButton = (label, color) => {
                const button = tree(dialog).find(el => el.props.type === 'submit');
                if (button.text !== label || !button.props.class.split(' ').includes(color)) {
                  throw Error('Unexpected payment action: ' + button.text + ' / ' + button.props.class);
                }
              };
              if (overpay === 'deposit') {
                await enter(input, '750,01');
                checkButton('ОК', 'btn-info');
                submit();
                if (!tree(dialog).find(el => el.props.type === 'submit').props.disabled || payments.length) {
                  throw Error('Accepted security deposit overpayment');
                }
                return cancelPayment('Отмена');
              }
              if (overpay === 'cancel-entry') {
                checkButton('ОК', 'btn-info');
                await enter(input, '750,01');
                checkButton('Подтвердить переплату', 'btn-danger');
                await enter(input, '750.00');
                checkButton('ОК', 'btn-info');
                await enter(input, '749,99');
                checkButton('ОК', 'btn-info');
              }
              await enter(input, '800,05');
              checkButton('Подтвердить переплату', 'btn-danger');
              const subtitle = tree(dialog).find(el => el.props.id === dialog.props['aria-describedby']);
              if (subtitle?.text?.replaceAll('\u00a0', ' ') !== 'Требуется за декабрь 2026 года - 750,00 руб') {
                throw Error('Incorrect remaining payment subtitle');
              }
              if (overpay === 'cancel-entry') return cancelPayment('Отмена');
              submit();
              await nextTick();
              checkButton('Подтвердить переплату', 'btn-info');
              if (dialog.props['aria-describedby']) throw Error('Unexpected confirmation subtitle');
              const repeat = tree(dialog).find(el => el.props.id === 'accrual-payment-confirmation');
              if (!repeat || repeat.value || payments.length) throw Error('Confirmation must start empty');
              await enter(repeat, '50.05');
              submit();
              if (payments.length) throw Error('Accepted excess instead of gross payment');
              await enter(repeat, '800.050');
              if (overpay === 'cancel') return cancelPayment('Отменить');
              submit();
              app.unmount();
              return payments;
            }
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
        await check('payment', 'accrual-payment-amount'),
        await check('discount', 'accrual-discount-amount'),
        await check('discount', 'accrual-discount-percent'),
      ],
      [
        [0, 0, 1, 2],
        [0, 0, 1, 2],
        [0, 0, 1, 2],
      ],
    );

    for (const step of ['cancel-entry', 'cancel', 'deposit']) {
      assert.deepEqual(await check('payment', 'accrual-payment-amount', step), {
        closed: 1,
        payments: [],
      });
    }

    const payments = await check('payment', 'accrual-payment-amount', true);

    assert.equal(payments.length, 1);
    assert.equal(payments[0].amount, '800.05');
    assert.equal(payments[0].confirmedAmount, '800.050');
  } finally {
    await rm(folder, { recursive: true, force: true });
  }
});
