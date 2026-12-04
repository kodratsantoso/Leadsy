import type { CapacitorConfig } from '@capacitor/cli';

const serverUrl = process.env.LEADSY_MOBILE_SERVER_URL || 'https://leadsy.tech';

const config: CapacitorConfig = {
  appId: 'tech.leadsy.mobile',
  appName: 'Leadsy Mobile',
  webDir: 'www',
  server: {
    url: serverUrl,
    cleartext: serverUrl.startsWith('http://'),
    androidScheme: 'https',
    allowNavigation: [
      'leadsy.tech',
      '*.leadsy.tech',
      'accounts.larksuite.com',
      '*.larksuite.com',
      '*.larkoffice.com',
    ],
  },
  android: {
    allowMixedContent: false,
    captureInput: true,
    webContentsDebuggingEnabled: false,
  },
  ios: {
    contentInset: 'automatic',
    allowsLinkPreview: false,
  },
};

export default config;
