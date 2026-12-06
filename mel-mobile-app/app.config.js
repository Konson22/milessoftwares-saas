/**
 * app.json, plus native Google sign-in on iOS: its config plugin needs the
 * iOS client's URL scheme (the client ID reversed), so it is added only when
 * EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID is set. Android needs no plugin options:
 * Google finds its client by package name and signing key.
 */
const fs = require('fs');
const path = require('path');

/**
 * The Firebase project's google-services.json for Android (not committed;
 * EAS uploads it from this folder). Set GOOGLE_SERVICES_JSON (an EAS file
 * variable) or put the file here. Without it the app still builds.
 */
function withGoogleServices(config) {
  const file = process.env.GOOGLE_SERVICES_JSON ?? path.join(__dirname, 'google-services.json');
  if (!fs.existsSync(file)) return config;
  return { ...config, android: { ...config.android, googleServicesFile: file } };
}

module.exports = ({ config: base }) => {
  const config = withGoogleServices(base);
  const iosClientId = process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID;
  if (!iosClientId) return config;

  const iosUrlScheme = `com.googleusercontent.apps.${iosClientId.replace(/\.apps\.googleusercontent\.com$/, '')}`;
  return {
    ...config,
    plugins: [...(config.plugins ?? []), ['@react-native-google-signin/google-signin', { iosUrlScheme }]],
  };
};
