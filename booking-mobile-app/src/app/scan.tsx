import { CameraView, useCameraPermissions } from 'expo-camera';
import { router, useLocalSearchParams } from 'expo-router';
import { useRef, useState } from 'react';
import { Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Banner } from '@/components/ui/misc';
import { errorMessage } from '@/lib/api/client';
import { scannedCode } from '@/logbook/field-actions';
import { field } from '@/logbook/transport';
import { useField } from '@/store/field';
import { toast } from '@/store/toast';

/**
 * Scan an asset label (ADR-0034 phase 4). The label holds only the scan
 * address with a random token; the phone sends it as read and the server
 * opens the asset if it belongs to the signed-in workspace and the person
 * may see it. In a count (?count=id), each scan marks that asset found and
 * the camera stays open; that works offline and is sent later.
 */
export default function ScanScreen() {
  const { count } = useLocalSearchParams<{ count?: string }>();
  const insets = useSafeAreaInsets();
  const [permission, requestPermission] = useCameraPermissions();
  const [typed, setTyped] = useState('');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const last = useRef<{ code: string; at: number } | null>(null);
  const record = useField((s) => s.record);

  const handle = async (raw: string) => {
    const code = scannedCode(raw);
    if (!code || busy) return;
    // The camera reports the same label many times a second.
    if (last.current && last.current.code === code && Date.now() - last.current.at < 3000) return;
    last.current = { code, at: Date.now() };
    if (count) {
      await record({ kind: 'found', target: count, item: null, body: { code }, label: 'Scanned in the count' });
      setMessage('Scanned. Keep going, or go back to the count.');
      return;
    }
    setBusy(true);
    setMessage(null);
    try {
      const asset = await field.scan(code);
      router.replace({ pathname: '/asset/[id]', params: { id: asset.id } });
    } catch (e) {
      setMessage(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <View className="flex-1 bg-canvas">
      <ScreenHeader title={count ? 'Scan for the count' : 'Scan a label'} subtitle="Point the camera at the QR label" icon="arrow-back" onIcon={() => router.back()} />
      <View style={{ flex: 1, padding: 16, gap: 16, paddingBottom: insets.bottom + 16 }}>
        {!permission ? null : permission.granted ? (
          <View className="flex-1 overflow-hidden rounded-2xl bg-slate-900">
            <CameraView
              style={{ flex: 1 }}
              facing="back"
              barcodeScannerSettings={{ barcodeTypes: ['qr', 'code128', 'code39', 'ean13'] }}
              onBarcodeScanned={busy ? undefined : (result) => void handle(result.data)}
            />
          </View>
        ) : (
          <View className="gap-3">
            <Banner tone="info">Logbook needs the camera to read labels.</Banner>
            {permission.canAskAgain ? (
              <Button title="Allow the camera" icon="camera-outline" onPress={() => void requestPermission()} />
            ) : (
              <Text className="text-sm text-slate-600">The camera is turned off for Logbook in the phone settings. Type the code below instead.</Text>
            )}
          </View>
        )}
        {message ? <Banner tone={count ? 'success' : 'warning'}>{message}</Banner> : null}
        <View className="flex-row items-end gap-2">
          <Field label="Or type the asset code" value={typed} onChangeText={setTyped} autoCapitalize="characters" className="flex-1" />
          <Button
            title="Open"
            loading={busy}
            disabled={typed.trim() === ''}
            onPress={() => {
              void handle(typed).then(() => {
                if (count) {
                  setTyped('');
                  toast('Marked found.');
                }
              });
            }}
          />
        </View>
      </View>
    </View>
  );
}
