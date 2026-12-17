import { Capacitor, registerPlugin } from '@capacitor/core';
import type { AndroidSession } from '../types/use/AndroidSession';

export const androidSession =
  Capacitor.getPlatform() === 'android' ? registerPlugin<AndroidSession>('AndroidSession') : null;
