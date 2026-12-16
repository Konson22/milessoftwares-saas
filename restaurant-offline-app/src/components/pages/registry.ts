import { BillScreen, BillsScreen } from './screens/bills';
import { DayReportScreen } from './screens/day-report';
import { DeliveriesScreen, DeliveryFormScreen, DeliveryScreen } from './screens/deliveries';
import { FloorScreen } from './screens/floor';
import { HomeScreen } from './screens/home';
import { KitchenScreen } from './screens/kitchen';
import { MenuFormScreen, MenuScreen } from './screens/menu';
import { OrderScreen } from './screens/order';
import { OrdersScreen } from './screens/orders';
import { StockItemScreen, StockScreen } from './screens/stock';
import { AttendanceScreen } from './screens/attendance';
import { InventoryScreen } from './screens/inventory';
import { ExpensesScreen } from './screens/expenses';
import { StaffProfileScreen, StaffScreen } from './screens/staff';
import { TablesScreen } from './screens/tables';
import { TillScreen, TillsScreen } from './screens/tills';
import type { Screen } from './types';

/**
 * The web page (its Inertia component) each native screen draws. A page
 * without one here is shown by GenericScreen.
 */
export const screens: Record<string, Screen> = {
  home: HomeScreen,
  floor: FloorScreen,
  'orders/index': OrdersScreen,
  'orders/show': OrderScreen,
  kitchen: KitchenScreen,
  'bills/index': BillsScreen,
  'bills/show': BillScreen,
  'tills/index': TillsScreen,
  'tills/show': TillScreen,
  'reports/day': DayReportScreen,
  'menu/index': MenuScreen,
  'menu/form': MenuFormScreen,
  'tables/index': TablesScreen,
  'staff/index': StaffScreen,
  'staff/show': StaffProfileScreen,
  'expenses/index': ExpensesScreen,
  'attendance/index': AttendanceScreen,
  'inventory/index': InventoryScreen,
  'stock/index': StockScreen,
  'stock/show': StockItemScreen,
  'stock/deliveries/index': DeliveriesScreen,
  'stock/deliveries/create': DeliveryFormScreen,
  'stock/deliveries/show': DeliveryScreen,
};

