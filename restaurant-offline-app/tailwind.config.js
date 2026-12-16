/** @type {import('tailwindcss').Config} */
module.exports = {
  // Class mode so the web runtime does not throw when NativeWind applies the scheme.
  // The app has no dark: utilities, so the screen stays light.
  darkMode: 'class',
  content: ['./src/**/*.{js,jsx,ts,tsx}'],
  presets: [require('nativewind/preset')],
  theme: {
    extend: {
      colors: {
        // Miles Resto Offline palette, sampled from the app icon (chef hat on an orange-to-red tile):
        // 500 its bright orange, 600 the main hue (white text passes AA), 700-800 the red lower corner,
        // 900-950 the same red deepened for the dark backdrops (login, splash, loading).
        // Keep src/lib/theme.ts in sync — it carries the same values for icons and navigation.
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
          // The deep red in the icon tile's lower corner: the app bars, so the orange logo stands out on them.
          logo: '#b30908',
        },
        // The icon's yellow map pin: the second brand colour, for payment actions and markers.
        // Dark text on it (brand-950); DEFAULT for buttons, bars and borders on white or red.
        accent: {
          50: '#fff9e6',
          100: '#fff0bf',
          300: '#ffd95c',
          DEFAULT: '#fec201',
          600: '#f5a800',
          700: '#d98a00',
        },
        canvas: '#f8f4f1',
        // Warm neutrals (stone tuned toward the icon's red), so greys sit with the brand instead of against it.
        slate: {
          50: '#faf7f5',
          100: '#f3eeea',
          200: '#e7dfd9',
          300: '#d3c7bf',
          400: '#a8998f',
          500: '#74655c',
          600: '#5f5149',
          700: '#463a34',
          800: '#2e2420',
          900: '#1d1512',
        },
        ink: {
          DEFAULT: '#1d1512',
          muted: '#74655c',
          faint: '#a8998f',
        },
      },
    },
  },
  plugins: [],
};
