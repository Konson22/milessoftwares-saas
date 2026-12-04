import AsyncStorage from '@react-native-async-storage/async-storage';
import Constants from 'expo-constants';
import * as Crypto from 'expo-crypto';

/**
 * Who is speaking to the station, for its device register
 * (petrol-app OfflineRecords): one id per installation, the phone's clock
 * when it sends, how much it still holds, and the app version. The station
 * flags a clock that is far off and a phone that still holds sales when a
 * shift is approved. Nothing here identifies the person: that is the sign-in.
 */

const KEY = 'miles-petrol.device-id';
let id: string | null = null;

/** This installation's id, made once and kept. */
export async function deviceId(): Promise<string> {
  if (id) return id;
  const stored = await AsyncStorage.getItem(KEY);
  if (stored) {
    id = stored;
    return stored;
  }
  const made = Crypto.randomUUID();
  await AsyncStorage.setItem(KEY, made);
  id = made;
  return made;
}

/** Headers for a call to the station's outbox. */
export async function deviceHeaders(pending: number): Promise<Record<string, string>> {
  return {
    'X-Device-Id': await deviceId(),
    'X-Device-Time': new Date().toISOString(),
    'X-Pending-Count': String(Math.max(0, pending)),
    'X-App-Version': String(Constants.expoConfig?.version ?? ''),
  };
}
