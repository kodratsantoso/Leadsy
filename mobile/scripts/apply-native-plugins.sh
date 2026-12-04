#!/usr/bin/env bash
set -euo pipefail

# Injects Leadsy's custom native NFC e-Money plugin sources into generated Capacitor android/ and ios/ directories.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MOBILE_DIR="$(dirname "$SCRIPT_DIR")"

if [ -d "$MOBILE_DIR/android/app/src/main" ]; then
  echo "[Leadsy Mobile] Installing Android Kotlin NFC plugin..."
  mkdir -p "$MOBILE_DIR/android/app/src/main/java/tech/leadsy/mobile/nfc"
  cp "$MOBILE_DIR/native-src/android/tech/leadsy/mobile/MainActivity.kt" \
     "$MOBILE_DIR/android/app/src/main/java/tech/leadsy/mobile/MainActivity.kt"
  cp "$MOBILE_DIR/native-src/android/tech/leadsy/mobile/nfc/LeadsyEmoneyNfcPlugin.kt" \
     "$MOBILE_DIR/android/app/src/main/java/tech/leadsy/mobile/nfc/LeadsyEmoneyNfcPlugin.kt"
  cp "$MOBILE_DIR/native-src/android/tech/leadsy/mobile/nfc/IndonesianEmoneyParser.kt" \
     "$MOBILE_DIR/android/app/src/main/java/tech/leadsy/mobile/nfc/IndonesianEmoneyParser.kt"

  # Remove default Java MainActivity if present so Kotlin MainActivity is canonical
  rm -f "$MOBILE_DIR/android/app/src/main/java/tech/leadsy/mobile/MainActivity.java"

  # Ensure NFC permission exists in AndroidManifest.xml
  MANIFEST="$MOBILE_DIR/android/app/src/main/AndroidManifest.xml"
  if ! grep -q "android.permission.NFC" "$MANIFEST"; then
    sed -i.bak 's|<uses-permission android:name="android.permission.INTERNET" />|<uses-permission android:name="android.permission.INTERNET" />\n    <uses-permission android:name="android.permission.NFC" />\n    <uses-permission android:name="android.permission.ACCESS_FINE_LOCATION" />\n    <uses-feature android:name="android.hardware.nfc" android:required="false" />|' "$MANIFEST"
    rm -f "${MANIFEST}.bak"
  fi

  # Ensure Kotlin plugin is enabled in android/app/build.gradle if not yet present
  APP_GRADLE="$MOBILE_DIR/android/app/build.gradle"
  if [ -f "$APP_GRADLE" ] && ! grep -q "kotlin-android" "$APP_GRADLE"; then
    sed -i.bak "s|apply plugin: 'com.android.application'|apply plugin: 'com.android.application'\napply plugin: 'kotlin-android'|" "$APP_GRADLE"
    rm -f "${APP_GRADLE}.bak"
  fi
  ROOT_GRADLE="$MOBILE_DIR/android/build.gradle"
  if [ -f "$ROOT_GRADLE" ] && ! grep -q "kotlin-gradle-plugin" "$ROOT_GRADLE"; then
    sed -i.bak "s|dependencies {|dependencies {\n        classpath 'org.jetbrains.kotlin:kotlin-gradle-plugin:1.9.25'|" "$ROOT_GRADLE"
    rm -f "${ROOT_GRADLE}.bak"
  fi
  echo "[Leadsy Mobile] Android NFC plugin installed."
fi

if [ -d "$MOBILE_DIR/ios/App/App" ]; then
  echo "[Leadsy Mobile] Installing iOS Swift CoreNFC plugin..."
  mkdir -p "$MOBILE_DIR/ios/App/App/Plugins"
  cp "$MOBILE_DIR/native-src/ios/Plugins/LeadsyEmoneyNfcPlugin.swift" \
     "$MOBILE_DIR/ios/App/App/Plugins/LeadsyEmoneyNfcPlugin.swift"
  cp "$MOBILE_DIR/native-src/ios/Plugins/LeadsyEmoneyNfcPlugin.m" \
     "$MOBILE_DIR/ios/App/App/Plugins/LeadsyEmoneyNfcPlugin.m"
  echo "[Leadsy Mobile] iOS plugin copied. Merge native-src/ios/Info.plist.snippet.xml & App.entitlements.template in Xcode."
fi
