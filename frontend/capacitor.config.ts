import type { CapacitorConfig } from '@capacitor/cli';

export default {
  appId: 'io.tcu.landlordservice',
  appName: 'Land Lord Service',
  webDir: 'dist-mobile',
  plugins: { PushNotifications: { presentationOptions: ['alert'] } },
} satisfies CapacitorConfig;
