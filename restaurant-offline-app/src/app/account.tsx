import { router } from 'expo-router';
import { useState } from 'react';
import { ScrollView, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Detail, ListRow, Panel } from '@/components/pages/kit';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { AppError, errorMessage } from '@/lib/errors';
import { ROLE_LABEL } from '@/local/session';
import { useAuth } from '@/store/auth';
import { toast } from '@/store/toast';

/** Who is signed in, a new password, this device's printer, and sign out. */
export default function AccountScreen() {
  const me = useAuth((s) => s.me);
  const signOut = useAuth((s) => s.signOut);
  const changePassword = useAuth((s) => s.changePassword);
  const insets = useSafeAreaInsets();
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const save = async () => {
    setBusy(true);
    setErrors({});
    try {
      await changePassword(current, next);
      setCurrent('');
      setNext('');
      toast('Password changed.');
    } catch (e) {
      if (e instanceof AppError && e.status === 422) {
        setErrors(Object.fromEntries(Object.entries(e.errors).map(([key, messages]) => [key, messages[0]])));
      }
      toast(errorMessage(e), 'error');
    } finally {
      setBusy(false);
    }
  };

  const leave = async () => {
    await signOut();
  };

  return (
    <View className="flex-1 bg-canvas">
      <ScreenHeader title="Account" icon="close" iconLabel="Close" onIcon={() => router.back()} />
      <ScrollView contentContainerStyle={{ paddingBottom: insets.bottom + 24 }} contentContainerClassName="w-full max-w-xl gap-4 self-center p-4">
        <Panel title="Signed in">
          <View className="px-4 py-2">
            <Detail label="Name" value={me?.user.name ?? '—'} />
            <Detail label="Username" value={me?.user.username ?? '—'} />
            <Detail label="Role" value={me ? ROLE_LABEL[me.user.role] : '—'} />
            <Detail label="Restaurant" value={me?.organization.name ?? '—'} />
            <Detail label="Currency" value={me?.organization.currency ?? '—'} />
          </View>
        </Panel>

        <Panel title="Password">
          <View className="gap-3 p-4">
            <Field label="Current password" value={current} onChangeText={setCurrent} secureTextEntry error={errors.current} />
            <Field label="New password" value={next} onChangeText={setNext} secureTextEntry error={errors.password} hint="At least 6 characters." />
            <Button title="Change password" icon="key-outline" loading={busy} onPress={() => void save()} />
          </View>
        </Panel>

        <Panel title="This device">
          <ListRow icon="print-outline" title="Printer" subtitle="Where bills and tickets print, what prints by itself, test pages" onPress={() => router.push('/printer')} />
        </Panel>

        <Button title="Sign out" icon="log-out-outline" variant="danger" size="lg" onPress={() => void leave()} />
      </ScrollView>
    </View>
  );
}
