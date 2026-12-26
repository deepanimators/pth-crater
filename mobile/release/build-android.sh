#!/bin/bash
# Local signed Android build. Usage: mobile/release/build-android.sh [assembleRelease bundleRelease]
# Env (override as needed):
#   JAVA_HOME                    JDK 8 (Gradle 6.8 / AGP 4.1 / RN 0.63 era toolchain)
#   ANDROID_HOME                 Android SDK with platforms;android-30 + build-tools;29.0.3/30.0.3
#   TUCBOOK_SIGNING_PROPERTIES   properties file OUTSIDE the repo with TUCBOOK_UPLOAD_STORE_FILE,
#                                TUCBOOK_UPLOAD_KEY_ALIAS, TUCBOOK_UPLOAD_STORE_PASSWORD, TUCBOOK_UPLOAD_KEY_PASSWORD
set -euo pipefail
export JAVA_HOME="${JAVA_HOME:-/Library/Java/JavaVirtualMachines/jdk-1.8.jdk/Contents/Home}"
export ANDROID_HOME="${ANDROID_HOME:-/opt/homebrew/share/android-commandlinetools}"
export ANDROID_SDK_ROOT="$ANDROID_HOME"
export TUCBOOK_SIGNING_PROPERTIES="${TUCBOOK_SIGNING_PROPERTIES:-$HOME/Backups/tucbook-signing/signing.properties}"
MOBILE="$(cd "$(dirname "$0")/.." && pwd)"
export NODE_PATH="$MOBILE/node_modules"   # lets the expo autolinking gradle script `require("expo-modules-autolinking")`
cd "$MOBILE/android"
echo "sdk.dir=$ANDROID_HOME" > local.properties
./gradlew "${@:-assembleRelease}"
