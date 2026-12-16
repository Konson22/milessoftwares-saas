import { Platform } from 'react-native';

/**
 * Brand colors for places className can't reach: icon tints, spinners, navigation options and
 * the status bar. Values mirror tailwind.config.js (sampled from the app icon: orange, red, pin yellow; warm neutrals).
 */
export const colors = {
  brand: {
      50: '#fff6ee',
      100: '#ffe8d5',
      200: '#ffcca6',
      300: '#ffa56b',
      400: '#fb7a2a',
      500: '#f25a0c',
      600: '#cf3a08',
      700: '#b52a07',
      800: '#921b08',
      900: '#6e1207',
      950: '#3e0904',
      logo: '#b30908',
  },
  accent: '#fec201',
  accentDark: '#d98a00',
  canvas: '#f8f4f1',
  white: '#ffffff',

  ink: '#1d1512',
  muted: '#74655c',
  faint: '#a8998f',
  line: '#e7dfd9',

  // Status colors keep their conventional meaning (green = ok, amber = attention, red = danger).
  success: '#059669',
  successDark: '#047857',
  warning: '#b45309',
  danger: '#dc2626',
  dangerDark: '#b91c1c',
} as const;

/**
 * For a TextInput whose container draws the focus state: drops the browser's own outline on web.
 * `outlineStyle: 'none'` is web-only and missing from RN's native style types, hence the cast.
 */
export const webNoOutline = Platform.OS === 'web' ? ({ outlineStyle: 'none' } as object) : undefined;
