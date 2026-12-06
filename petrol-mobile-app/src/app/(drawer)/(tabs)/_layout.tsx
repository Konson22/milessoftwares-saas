import { Ionicons } from '@expo/vector-icons';
import { Tabs } from 'expo-router';
import type { ColorValue } from 'react-native';

import { BottomNav } from '@/components/bottom-nav';
import type { IconName } from '@/components/ui/button';
import { useAccess } from '@/hooks/use-page';
import { allowed, navItem } from '@/lib/navigation';
import { colors } from '@/lib/theme';

export const unstable_settings = { initialRouteName: 'home' };

/** Outline icon at rest, filled when the tab is active; BottomNav draws the pill behind it. */
function tabIcon(outline: IconName, filled: IconName) {
  return function TabIcon({ color, size, focused }: { color: ColorValue; size: number; focused: boolean }) {
    return <Ionicons name={focused ? filled : outline} size={size} color={color as string} />;
  };
}

/**
 * The station's everyday screens, a tap away: those this member may use
 * (an attendant sells, a supervisor sees shifts and tanks too). The rest
 * is in the drawer.
 */
export default function TabsLayout() {
  const shared = useAccess((s) => s.shared);
  const crew = shared?.crew ?? null;
  const shown = (path: string) => {
    const item = navItem(path);
    return item !== null && allowed(item, shared) ? undefined : null;
  };
  // An attendant: Bill, My bills, My cash; the desk, shifts and tanks are the office's.
  const office = (path: string) => (crew ? null : shown(path));
  // The cashier's (and manager's) place to receive the attendants' cash.
  const desk = office('cash/desk');

  return (
    <Tabs tabBar={(props) => <BottomNav {...props} />} screenOptions={{ headerShown: false, sceneStyle: { backgroundColor: colors.canvas } }}>
      <Tabs.Screen name="home" options={{ title: 'Home', tabBarIcon: tabIcon('home-outline', 'home') }} />
      <Tabs.Screen
        name="sell"
        options={
          crew?.billsOnly
            ? { title: 'Bill', tabBarIcon: tabIcon('document-text-outline', 'document-text'), href: shown('sales/create') }
            : { title: 'Sell', tabBarIcon: tabIcon('add-circle-outline', 'add-circle'), href: shown('sales/create') }
        }
      />
      <Tabs.Screen name="sales" options={{ title: crew ? 'My bills' : 'Sales', tabBarIcon: tabIcon('receipt-outline', 'receipt'), href: shown('sales') }} />
      <Tabs.Screen
        name="cash"
        options={
          crew
            ? { title: 'My cash', tabBarIcon: tabIcon('wallet-outline', 'wallet'), href: shown('cash/mine') }
            : { title: 'Cash desk', tabBarIcon: tabIcon('cash-outline', 'cash'), href: desk }
        }
      />
      <Tabs.Screen name="shifts" options={{ title: 'Shifts', tabBarIcon: tabIcon('time-outline', 'time'), href: office('shifts') }} />
      {/* Five tabs at most: with the cash desk here, Tanks is in the drawer. */}
      <Tabs.Screen name="tanks" options={{ title: 'Tanks', tabBarIcon: tabIcon('water-outline', 'water'), href: desk === undefined ? null : office('tanks') }} />
    </Tabs>
  );
}
