import { Ionicons } from '@expo/vector-icons';
import { useRef, useState, type ComponentRef } from 'react';
import { Pressable, Text, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { ArtBackground, BrandMark } from '@/components/art-background';
import { KeyboardScroll } from '@/components/keyboard-scroll';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Banner } from '@/components/ui/misc';
import { useKeyboardHeight } from '@/hooks/use-keyboard';
import { errorMessage } from '@/lib/errors';
import { colors } from '@/lib/theme';
import { useAuth } from '@/store/auth';

/** Sign in with a username and password kept on this device. */
export default function LoginScreen() {
  const signIn = useAuth((s) => s.signIn);
  const insets = useSafeAreaInsets();
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const passwordRef = useRef<ComponentRef<typeof TextInput>>(null);
  const keyboard = useKeyboardHeight();

  const submit = async () => {
    if (!username.trim() || !password) return setError('Enter your username and password.');
    setBusy(true);
    setError(null);
    try {
      await signIn(username, password);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <ArtBackground>
      <KeyboardScroll contentContainerStyle={{ flexGrow: 1 }} showsVerticalScrollIndicator={false} bounces={false}>
        {keyboard ? <View style={{ height: insets.top + 12 }} /> : (
          <View className="flex-1 justify-center">
            <BrandMark compact />
          </View>
        )}
        <View className={`w-full max-w-xl gap-3 self-center px-6 ${keyboard ? 'mt-auto pt-4' : 'pt-2'}`} style={{ paddingBottom: (keyboard ? 0 : insets.bottom) + 16 }}>
          <View className="mb-1">
            <Text accessibilityRole="header" className="text-2xl font-bold text-white">
              Welcome back
            </Text>
            <Text className="text-base text-brand-100">Sign in on this device.</Text>
          </View>
          {error ? <Banner tone="error">{error}</Banner> : null}
          <Field
            dark
            icon="person-outline"
            accessibilityLabel="Username"
            value={username}
            onChangeText={setUsername}
            autoCapitalize="none"
            autoCorrect={false}
            textContentType="username"
            autoComplete="username"
            returnKeyType="next"
            submitBehavior="submit"
            onSubmitEditing={() => passwordRef.current?.focus()}
            placeholder="Username"
          />
          <Field
            dark
            ref={passwordRef}
            icon="lock-closed-outline"
            accessibilityLabel="Password"
            value={password}
            onChangeText={setPassword}
            secureTextEntry={!showPassword}
            autoCapitalize="none"
            autoCorrect={false}
            textContentType="password"
            autoComplete="current-password"
            returnKeyType="go"
            onSubmitEditing={() => void submit()}
            placeholder="Password"
            trailing={
              <Pressable
                accessibilityRole="button"
                accessibilityLabel={showPassword ? 'Hide password' : 'Show password'}
                onPress={() => setShowPassword(!showPassword)}
                className="h-11 w-11 items-center justify-center active:bg-brand-800">
                <Ionicons name={showPassword ? 'eye-off-outline' : 'eye-outline'} size={20} color={colors.brand[100]} />
              </Pressable>
            }
          />
          <Button title={busy ? 'Signing in…' : 'Sign in'} size="lg" variant="accent" icon="log-in-outline" onPress={() => void submit()} loading={busy} />
        </View>
      </KeyboardScroll>
    </ArtBackground>
  );
}
