import { Ionicons } from '@expo/vector-icons';
import { Image } from 'expo-image';
import { Pressable, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { ROLE_LABEL } from '@/local/session';
import { colors } from '@/lib/theme';
import { useAuth } from '@/store/auth';

/** The app bar: the restaurant on this device, who is signed in, and the menu. */
export function AppHeader({ onMenu }: { onMenu?: () => void }) {
  const insets = useSafeAreaInsets();
  const organization = useAuth((s) => s.me?.organization.name);
  const role = useAuth((s) => s.me?.user.role);

  return (
    <View className="bg-brand-logo" style={{ paddingTop: insets.top + 8 }}>
      <View className="flex-row items-center gap-3 px-3 pb-2.5">
        <Image source={require('../../assets/images/logo-light.png')} contentFit="contain" style={{ width: 32, height: 32 }} accessible={false} />
        <View className="flex-1">
          <Text className="text-base font-bold text-white" numberOfLines={1}>
            {organization ?? 'Bewe Miles Resto'}
          </Text>
          <Text className="text-xs text-brand-100" numberOfLines={1}>
            {role ? ROLE_LABEL[role] : 'On this device'}
          </Text>
        </View>
        {onMenu ? (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Open menu"
            onPress={onMenu}
            hitSlop={6}
            className="-mr-1 h-11 w-11 items-center justify-center active:bg-brand-800">
            <Ionicons name="menu" size={26} color={colors.white} />
          </Pressable>
        ) : null}
      </View>
    </View>
  );
}
