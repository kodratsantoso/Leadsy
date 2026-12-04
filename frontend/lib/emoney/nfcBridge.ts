'use client';

/**
 * Leadsy Native NFC e-Money Bridge
 *
 * Connects the Leadsy Next.js frontend to the Capacitor Native Plugin (`LeadsyEmoneyNfc`)
 * implemented in `mobile/` for Android (Kotlin IsoDep) and iOS (Swift CoreNFC ISO-7816).
 *
 * When running inside a standard desktop or mobile browser (PWA), gracefully reports
 * native NFC as unavailable so the UI falls back to manual receipt / balance entry.
 */

export type EmoneyIssuerBank = 'mandiri' | 'bca_flazz' | 'bni_tapcash' | 'bri_brizzi' | 'other';

export interface EmoneyParsedTransaction {
  tx_type: 'debit' | 'topup' | 'unknown';
  amount_idr: number;
  balance_after_idr?: number | null;
  occurred_at?: string | null;
  terminal_code?: string | null;
  merchant_hint?: string | null;
}

export interface EmoneyScanResult {
  card_number: string;
  card_uid?: string | null;
  issuer_bank: EmoneyIssuerBank;
  balance_idr: number;
  device_platform: 'android' | 'ios' | 'web';
  transactions: EmoneyParsedTransaction[];
  raw_apdu_meta?: Record<string, unknown>;
}

export interface NfcHardwareStatus {
  available: boolean;
  supported: boolean;
  enabled: boolean;
  platform: 'android' | 'ios' | 'web';
}

interface CapacitorEmoneyNfcPlugin {
  checkStatus(): Promise<{ supported: boolean; enabled: boolean; platform?: string }>;
  scanCard(options?: { timeoutMs?: number; diagnostic?: boolean }): Promise<EmoneyScanResult>;
  cancelScan(): Promise<void>;
}

declare global {
  interface Window {
    Capacitor?: {
      isNativePlatform?: () => boolean;
      getPlatform?: () => string;
      Plugins?: {
        LeadsyEmoneyNfc?: CapacitorEmoneyNfcPlugin;
      };
    };
    LeadsyEmoneyNfc?: CapacitorEmoneyNfcPlugin;
  }
}

function getNativePlugin(): CapacitorEmoneyNfcPlugin | null {
  if (typeof window === 'undefined') return null;
  return window.Capacitor?.Plugins?.LeadsyEmoneyNfc ?? window.LeadsyEmoneyNfc ?? null;
}

export function getNfcPlatform(): 'android' | 'ios' | 'web' {
  if (typeof window === 'undefined') return 'web';
  const capPlatform = window.Capacitor?.getPlatform?.();
  if (capPlatform === 'android' || capPlatform === 'ios') {
    return capPlatform;
  }
  return 'web';
}

export function isNativeNfcAvailable(): boolean {
  if (typeof window === 'undefined') return false;
  return Boolean(getNativePlugin());
}

export async function checkNfcStatus(): Promise<NfcHardwareStatus> {
  const plugin = getNativePlugin();
  const platform = getNfcPlatform();

  if (!plugin) {
    return {
      available: false,
      supported: false,
      enabled: false,
      platform: 'web',
    };
  }

  try {
    const status = await plugin.checkStatus();
    return {
      available: Boolean(status.supported && status.enabled),
      supported: Boolean(status.supported),
      enabled: Boolean(status.enabled),
      platform: (status.platform === 'android' || status.platform === 'ios' ? status.platform : platform) as 'android' | 'ios' | 'web',
    };
  } catch {
    return {
      available: false,
      supported: false,
      enabled: false,
      platform,
    };
  }
}

export async function scanEmoneyCard(options?: {
  timeoutMs?: number;
  diagnostic?: boolean;
}): Promise<EmoneyScanResult> {
  const plugin = getNativePlugin();
  if (!plugin) {
    throw new Error(
      'Native NFC tidak tersedia di browser biasa. Buka Leadsy melalui aplikasi Leadsy Mobile (Android/iOS) untuk membaca kartu e-Money.'
    );
  }

  return plugin.scanCard({
    timeoutMs: options?.timeoutMs ?? 20000,
    diagnostic: options?.diagnostic ?? false,
  });
}

export async function cancelEmoneyScan(): Promise<void> {
  const plugin = getNativePlugin();
  if (!plugin) return;
  try {
    await plugin.cancelScan();
  } catch {
    // Ignore cancel errors
  }
}

export const BANK_LABELS: Record<string, string> = {
  mandiri: 'Mandiri e-Money',
  bca_flazz: 'BCA Flazz',
  bni_tapcash: 'BNI TapCash',
  bri_brizzi: 'BRI BRIZZI',
  other: 'e-Money Lainnya',
};
