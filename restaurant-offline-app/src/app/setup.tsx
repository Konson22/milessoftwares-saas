import { useState } from 'react';
import { Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { ArtBackground, BrandMark } from '@/components/art-background';
import { KeyboardScroll } from '@/components/keyboard-scroll';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Banner } from '@/components/ui/misc';
import { useKeyboardHeight } from '@/hooks/use-keyboard';
import { CURRENCIES } from '@/lib/currencies';
import { AppError, errorMessage } from '@/lib/errors';
import { useAuth } from '@/store/auth';

import { Chips } from '@/components/pages/kit';

/** The first time the app opens: the restaurant, and the global admin who runs it. */
export default function SetupScreen() {
  const setup = useAuth((s) => s.setup);
  const insets = useSafeAreaInsets();
  const keyboard = useKeyboardHeight();
  const [restaurant, setRestaurant] = useState('');
  const [currency, setCurrency] = useState<string>(CURRENCIES[0][0]);
  const [name, setName] = useState('');
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const submit = async () => {
    if (password !== confirm) {
      setErrors({ password: 'The two passwords do not match.' });
      setError(null);
      return;
    }
    setBusy(true);
    setError(null);
    setErrors({});
    try {
      await setup({ restaurantName: restaurant, currency, name, username, password });
    } catch (e) {
      if (e instanceof AppError && e.status === 422) {
        setErrors(Object.fromEntries(Object.entries(e.errors).map(([key, messages]) => [key, messages[0]])));
      }
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <ArtBackground>
      <KeyboardScroll contentContainerStyle={{ flexGrow: 1 }} showsVerticalScrollIndicator={false} bounces={false}>
        {keyboard ? <View style={{ height: insets.top + 12 }} /> : (
          <View className="items-center pt-10">
            <BrandMark compact />
          </View>
        )}
        <View className="w-full max-w-xl gap-3 self-center px-6 pt-4" style={{ paddingBottom: insets.bottom + 24 }}>
          <View className="mb-1">
            <Text accessibilityRole="header" className="text-2xl font-bold text-white">
              Set up this device
            </Text>
            <Text className="text-base text-brand-100">The restaurant stays on this device. You will be its global admin.</Text>
          </View>
          {error && Object.keys(errors).length === 0 ? <Banner tone="error">{error}</Banner> : null}
          <Field dark label="Restaurant" value={restaurant} onChangeText={setRestaurant} error={errors.restaurant} placeholder="Bewe Miles" />
          <Text className="text-sm font-medium text-brand-100">Currency</Text>
          <Chips scroll options={CURRENCIES.map(([code, , label]) => ({ value: code, label: `${code} · ${label}` }))} value={currency} onChange={setCurrency} />
          {errors.currency ? <Text className="text-sm text-red-200">{errors.currency}</Text> : null}
          <Field dark label="Your name" value={name} onChangeText={setName} error={errors.name} />
          <Field dark label="Username" value={username} onChangeText={setUsername} autoCapitalize="none" autoCorrect={false} error={errors.username} />
          <Field dark label="Password" value={password} onChangeText={setPassword} secureTextEntry error={errors.password} hint="At least 6 characters." />
          <Field dark label="Password again" value={confirm} onChangeText={setConfirm} secureTextEntry />
          <Button title={busy ? 'Saving…' : 'Create restaurant'} size="lg" variant="accent" icon="checkmark" onPress={() => void submit()} loading={busy} />
        </View>
      </KeyboardScroll>
    </ArtBackground>
  );
}
