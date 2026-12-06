/**
 * Signs local release builds with the petrol upload key instead of the
 * shared Expo debug key, so Google sign-in has a fingerprint of its own.
 *
 * The key and its password never enter the repo. Gradle reads them from
 * ~/.gradle/gradle.properties:
 *   PETROL_UPLOAD_STORE_FILE=C:/Users/<you>/.keys/petrol-android/petrol-upload.jks
 *   PETROL_UPLOAD_STORE_PASSWORD=...
 *   PETROL_UPLOAD_KEY_ALIAS=petrol
 *   PETROL_UPLOAD_KEY_PASSWORD=...
 * Without them the release build falls back to the debug key, as before.
 */
const { withAppBuildGradle } = require('expo/config-plugins');

const MARK = '// petrol upload signing';

module.exports = (config) =>
  withAppBuildGradle(config, (config) => {
    let gradle = config.modResults.contents;
    if (gradle.includes(MARK)) return config;

    gradle = gradle.replace(
      /signingConfigs \{\n(\s*)debug \{/,
      `signingConfigs {
$1${MARK}
$1if (findProperty('PETROL_UPLOAD_STORE_FILE')) {
$1    release {
$1        storeFile file(findProperty('PETROL_UPLOAD_STORE_FILE'))
$1        storePassword findProperty('PETROL_UPLOAD_STORE_PASSWORD')
$1        keyAlias findProperty('PETROL_UPLOAD_KEY_ALIAS')
$1        keyPassword findProperty('PETROL_UPLOAD_KEY_PASSWORD')
$1    }
$1}
$1debug {`,
    );
    gradle = gradle.replace(
      /(release \{\n\s*\/\/ Caution![^\n]*\n[^\n]*\n\s*)signingConfig signingConfigs\.debug/,
      `$1signingConfig findProperty('PETROL_UPLOAD_STORE_FILE') ? signingConfigs.release : signingConfigs.debug`,
    );
    config.modResults.contents = gradle;
    return config;
  });
