import { Capacitor, registerPlugin } from '@capacitor/core';
import { ref, watch } from 'vue';
import type { AndroidPasswords } from '../types/use/AndroidPasswords';

const passwords =
  Capacitor.getPlatform() === 'android' ? registerPlugin<AndroidPasswords>('AndroidPasswords') : null;

export async function offerPasswordSave(email: string, password: string, manager = passwords) {
  try {
    await manager?.save({ email: email.trim().toLowerCase(), password });
  } catch {
    // The server has already accepted the credentials. Saving is optional.
  }
}

export default function useLoginForm(
  login: (email: string, password: string) => Promise<void>,
  manager = passwords,
) {
  const email = ref('');
  const password = ref('');
  const visible = ref(false);
  const picking = ref(false);
  const hint = ref('');
  let fromManager = false;

  // A change to either field makes this a new pair. Never keep a copy for comparison.
  watch(
    [email, password],
    () => {
      fromManager = false;
      hint.value = '';
    },
    { flush: 'sync' },
  );

  async function pick() {
    if (!manager || picking.value || email.value || password.value) return;

    picking.value = true;
    hint.value = '';

    try {
      const saved = await manager.pick();

      if (!saved || email.value || password.value) return;

      visible.value = false;
      email.value = saved.email;
      password.value = saved.password;
      fromManager = true;
    } catch (error) {
      hint.value =
        error instanceof Object && 'code' in error && error.code === 'EMPTY'
          ? 'Нет сохранённых паролей для приложения. Введите почту и пароль.'
          : 'Менеджер паролей недоступен. Введите почту и пароль.';
    } finally {
      picking.value = false;
    }
  }

  async function signIn() {
    const username = email.value;
    const secret = password.value;
    const offerSave = manager && !fromManager;

    await login(username, secret);
    password.value = '';
    visible.value = false;

    if (offerSave) await offerPasswordSave(username, secret, manager);
  }

  return { email, password, visible, picking, hint, pick, signIn };
}
