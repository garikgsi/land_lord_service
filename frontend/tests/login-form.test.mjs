import { test, mock } from 'node:test';
import assert from 'node:assert/strict';
import useLoginForm, { offerPasswordSave } from '../src/use/loginForm.ts';

const credentials = { email: 'user@example.test', password: '  secret with spaces  ' };

function setup() {
  const login = mock.fn(async () => {});
  const manager = {
    pick: mock.fn(async () => credentials),
    save: mock.fn(async () => {}),
  };
  const form = useLoginForm(login, manager);

  return { form, manager, login };
}

test('manual login offers normalized email and unchanged password only after success', async () => {
  const { form, manager, login } = setup();

  form.email.value = ' USER@EXAMPLE.TEST ';
  form.password.value = credentials.password;
  login.mock.mockImplementationOnce(async () => {
    throw new Error('Invalid password');
  });
  await assert.rejects(form.signIn(), /Invalid password/);
  assert.equal(manager.save.mock.callCount(), 0);
  assert.equal(form.password.value, credentials.password);
  await form.signIn();
  assert.equal(form.password.value, '');
  assert.deepEqual(manager.save.mock.calls.map((call) => call.arguments), [[credentials]]);
});

test('picking fills both fields masked, without auto-login or a duplicate save', async () => {
  const { form, manager, login } = setup();

  form.visible.value = true;
  await form.pick();
  assert.equal(form.visible.value, false);
  assert.equal(form.email.value, credentials.email);
  assert.equal(form.password.value, credentials.password);
  assert.equal(login.mock.callCount(), 0);
  await form.signIn();
  assert.deepEqual(login.mock.calls[0].arguments, [credentials.email, credentials.password]);
  assert.equal(manager.save.mock.callCount(), 0);
});

test('editing either field after picking offers the corrected credentials', async () => {
  for (const [field, value] of [['email', 'other@example.test'], ['password', 'new password']]) {
    const { form, manager } = setup();

    await form.pick();
    form[field].value = value;
    await form.signIn();
    assert.deepEqual(manager.save.mock.calls[0].arguments, [{ ...credentials, [field]: value }]);
  }
});

test('cancel, empty list and provider failure leave the empty form ready for manual input', async () => {
  const { form, manager } = setup();

  manager.pick.mock.mockImplementationOnce(async () => undefined);
  await form.pick();
  assert.equal(form.hint.value, '');
  assert.equal(form.picking.value, false);

  for (const code of ['EMPTY', 'UNAVAILABLE']) {
    manager.pick.mock.mockImplementationOnce(async () => {
      throw { code };
    });
    await form.pick();
    assert.match(form.hint.value, code === 'EMPTY' ? /Нет сохранённых/ : /недоступен/);
    assert.equal(form.picking.value, false);
    assert.equal(form.email.value, '');
    assert.equal(form.password.value, '');
  }

  form.email.value = 'manual@example.test';
  form.password.value = 'manual password';
  assert.equal(form.hint.value, '');
  manager.save.mock.mockImplementation(async () => {
    throw new Error('Provider unavailable');
  });
  await form.signIn();
  assert.equal(form.password.value, '');
  await offerPasswordSave(credentials.email, 'changed password', manager);
  assert.equal(manager.save.mock.callCount(), 2);
});

test('refocusing while the picker is open does not start another request', async () => {
  const { form, manager } = setup();
  const first = form.pick();

  await form.pick();
  await first;
  assert.equal(manager.pick.mock.callCount(), 1);
});

test('refocusing a partially filled form leaves manual input intact', async () => {
  for (const [field, value] of Object.entries(credentials)) {
    const { form, manager } = setup();

    form[field].value = value;

    await form.pick();

    assert.equal(manager.pick.mock.callCount(), 0);
    assert.equal(form[field].value, value);
  }
});

test('manual input entered while looking up credentials takes precedence', async () => {
  const { form, manager, login } = setup();
  const pending = form.pick();

  form.email.value = 'manual@example.test';
  await pending;

  assert.equal(form.email.value, 'manual@example.test');
  assert.equal(form.password.value, '');
  assert.equal(form.picking.value, false);
  assert.equal(manager.pick.mock.callCount(), 1);
  assert.equal(login.mock.callCount(), 0);
});

test('web login does not require a native manager', async () => {
  const login = mock.fn(async () => {});
  const form = useLoginForm(login);

  await form.pick();
  assert.equal(form.picking.value, false);
  assert.equal(form.hint.value, '');
  form.email.value = credentials.email;
  form.password.value = credentials.password;
  await form.signIn();
  assert.deepEqual(login.mock.calls[0].arguments, [credentials.email, credentials.password]);
});
