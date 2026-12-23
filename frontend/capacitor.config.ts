import type { CapacitorConfig } from '@capacitor/cli';

export default {
  appId: 'io.tcu.landlordservice',
  appName: 'Land Lord Service',
  // Capacitor debug logs include plugin arguments, including passwords and session tokens.
  android: { loggingBehavior: 'none' },
  webDir: 'dist-mobile',
  plugins: { PushNotifications: { presentationOptions: ['alert'] } },
} satisfies CapacitorConfig;
