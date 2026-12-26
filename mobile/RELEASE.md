# TUC Book mobile: local Android release build

Builds a signed release APK (and AAB) of the current app on a Mac, without Expo cloud / EAS.
No secrets live in this repo. Signing material is kept outside it (see "Signing").

Current build: `com.tucbook.app`, versionName 6.0.3, versionCode 24 (the first reference build was 6.0.2 / 23), minSdk 21, targetSdk 30,
universal APK (arm64-v8a, armeabi-v7a, x86, x86_64) about 33 MB, JSC engine (no Hermes).

## Toolchain used (all required: the stack is from 2021)

| Piece | Version |
|---|---|
| Node / Yarn | 16.13.0 (nvm) / 1.22.x (classic) |
| Expo SDK / RN | 42 / react-native 0.63.4 from npm (see "Patches") |
| Gradle / Android Gradle Plugin | 6.8 (wrapper) / 4.1.0 |
| JDK | 8 (Oracle 1.8.0_441 arm64). JDK 17+ will NOT work with Gradle 6.8 / AGP 4.1 |
| Android SDK | `platforms;android-30`, `build-tools;29.0.3` and `30.0.3`, `platform-tools` |
| Verification tools | `apksigner` / `aapt` from build-tools 36.0.0, `jarsigner` / `keytool` from JDK 17 |
| Native project generator | `npx expo-cli@4.13.0 prebuild --platform android --no-install` (already run; output committed in `mobile/android`) |

Install SDK parts: `sdkmanager "platforms;android-30" "build-tools;29.0.3" "build-tools;30.0.3" "platform-tools"` (accept licences first).

## Reproduce

```bash
export PATH=$HOME/.nvm/versions/node/v16.13.0/bin:$PATH
export JAVA_HOME=/Library/Java/JavaVirtualMachines/jdk-1.8.jdk/Contents/Home
export ANDROID_HOME=/opt/homebrew/share/android-commandlinetools      # your SDK path

cd mobile
yarn install --ignore-engines          # NOT --frozen-lockfile: the committed lock had drifted from package.json
                                       # (yarn.lock now updated); ~3-5 min, ~420 MB node_modules (untracked)
./release/build-android-image-cropper.sh   # once per machine: rebuilds a dependency that vanished from jcenter (see Patches)
./release/build-android.sh assembleRelease bundleRelease
# outputs
#   android/app/build/outputs/apk/release/app-release.apk
#   android/app/build/outputs/bundle/release/app-release.aab
```

`release/build-android.sh` sets JAVA_HOME / ANDROID_HOME defaults, `NODE_PATH`, writes `android/local.properties`
(untracked) and runs Gradle. First build takes 10-15 min (downloads, Metro bundle); later ones 2-5 min.
Keep >= 5 GB free disk: a full disk surfaces as a Metro `ENOSPC` error in `bundleReleaseJsAndAssets`.

API base URL: not changed. It is read from `app.json` `extra.apiBaseUrl` (`https://crmapp.pthapp.co.in`) and baked into
`assets/app.config` of the APK (verify: `unzip -p app-release.apk assets/app.config`).

## Signing

`android/app/build.gradle` `signingConfigs.release` reads, from environment variables or from the properties file named by
`TUCBOOK_SIGNING_PROPERTIES` (default in `build-android.sh`: `~/Backups/tucbook-signing/signing.properties`):

```
TUCBOOK_UPLOAD_STORE_FILE=/abs/path/tucbook-release.keystore
TUCBOOK_UPLOAD_KEY_ALIAS=tucbook
TUCBOOK_UPLOAD_STORE_PASSWORD=...
TUCBOOK_UPLOAD_KEY_PASSWORD=...
```

The keystore (RSA 2048, valid 10000 days, `CN=TUC Book, O=TUC Now Solutions`) and `credentials.txt` live in
`~/Backups/tucbook-signing/` (mode 600). **Back them up somewhere safe and private. If the keystore is lost, installed
users cannot be updated by an APK signed with a different key** (for Play, use Play App Signing and treat this as the upload key).
Without those variables the release build is unsigned and will fail to install.

Create a new keystore only if none exists: `keytool -genkeypair -keystore tucbook-release.keystore -alias tucbook -keyalg RSA -keysize 2048 -validity 10000`.

## Bump the version

Edit both places, they are not linked after prebuild:

1. `mobile/app.json`: `expo.version` (shown to users) and `expo.android.versionCode` (integer, must increase every release; `ios.buildNumber` for iOS).
2. `mobile/android/app/build.gradle`: `defaultConfig { versionCode N; versionName "X.Y.Z" }`.
3. `mobile/config/index.js`: the `APP_VERSION` fallback string (only used when Expo constants are missing).
Last bump: 6.0.2/23 -> 6.0.3/24 (all three places). Output names: `tucbook-<version>-<code>.apk|.aab` in `~/Downloads/TUCBook-release/` with `SHA256SUMS`.

The app's own update check (`enforceAppVersion`, `compare-version`) uses `expo.version`, so keep them equal.
Re-running `expo prebuild` regenerates `android/` from `app.json` and would erase the patches below; do not re-run it without re-applying them.

## Install on a device

```bash
adb devices                                   # enable USB debugging; accept the RSA prompt on the phone
adb install -r tucbook-6.0.3-24.apk           # -r replaces a same-signature install
adb uninstall com.tucbook.app                 # needed first if an install with a different signing key exists
```

Or copy the APK to the phone and open it (allow "install unknown apps" for the file manager/browser).
The AAB cannot be installed directly; `bundletool build-apks --bundle=app-release.aab --ks=... --connected-device` generates device APKs.

## Patches made to the generated project / dependencies

1. `package.json`: `main` -> `index.js` (+ new `index.js`, `metro.config.js`), added `react-native-unimodules`, `expo-splash-screen`,
   `expo-status-bar`, `@babel/core` (what `expo prebuild` adds). **`react-native` changed** from the
   `github.com/expo/react-native/archive/sdk-42.0.0.tar.gz` source tarball to npm `0.63.4`, because the tarball contains no prebuilt
   Android maven artifacts (`node_modules/react-native/android`), so Gradle cannot resolve `com.facebook.react:react-native`.
   `scripts` were rewritten by prebuild to `expo run:*` / `--dev-client`; restore them if you rely on `expo start`/Expo Go.
2. `android/build.gradle`: `jcenter()` -> `mavenCentral()` (jcenter is dead); resolution rule mapping `com.facebook.fresco:* 2.2.0`
   (debug-only flipper dependency, only ever on jcenter) to `2.0.0`.
3. `android/app/build.gradle`: `signingConfigs.release` from env/properties file; release buildType uses it;
   `lintOptions.checkReleaseBuilds false` (lintVital pulls the unresolvable debug classpath).
4. `android/app/src/main/AndroidManifest.xml`: `expo.modules.updates.ENABLED` set to `false`. prebuild enables OTA pointing at
   `exp.host/@deepanimators/tucbook`, which would make the APK silently replace its bundled JS with whatever is published there
   (and checks on every launch). For a self-contained build keep it `false`. Side effect: `Updates.reloadAsync()` (used after switching to
   Arabic/RTL) does nothing, so the user must restart the app manually.
5. `com.theartofdev.edmodo:android-image-cropper:2.8.0` (needed by `expo-image-picker`) no longer exists on any maintained repository.
   `release/build-android-image-cropper.sh` builds it from the upstream source tag 2.8.0 into `~/.m2` (mavenLocal), with `exifinterface` exposed
   as `api` (as in the original POM). Do not substitute the CanHub fork: it renamed the package, which breaks expo-image-picker.
6. Running Gradle needs `NODE_PATH=mobile/node_modules`: `@unimodules/react-native-adapter` shells out to
   `node --eval "require('expo-modules-autolinking')"` from the Gradle daemon's directory (set by `build-android.sh`).

Not changed (flagged): `usesCleartextTraffic="true"` and `allowBackup="true"` from the template; extra permissions
(RECORD_AUDIO, SYSTEM_ALERT_WINDOW) are added by Expo modules' manifests; see `docs/enterprise-platform/04-mobile-audit.md` M11.

## Tests

`cd tests/mobile-jest && npm install --legacy-peer-deps && npm test` runs the standalone jest suite
(`mobile/jest.standalone.config.js`). Last result (6.0.3): 12 suites, 493 tests, all pass. `mobile/package.json` has no `jest` script.

## 6.0.3 app changes (besides the merged GST calculator fixes)

* **Idempotency-Key**: `src/utils/request.js` + `src/utils/idempotency.js` send `Idempotency-Key` on `POST /invoices|/estimates|/payments|/expenses`
  (the API replays the stored answer for 24 h, see `app/Http/Middleware/IdempotencyKey.php`). One key per submit attempt, keyed by
  path + body (+ image uri): a retry of the same form reuses it, it is dropped after a success. The server middleware currently covers
  invoices, payments, customers, expenses only; `/estimates` is sent too but ignored until the server list includes it. Customers are
  also covered client-side. An explicit `headers['Idempotency-Key']` wins.
* **Open PDF**: `src/utils/pdf.js` replaces `Linking.openURL` in create-invoice / create-estimate. The routes
  `/invoices|estimates|payments/pdf/{hash}` (routes/web.php, `pdf-auth`) accept a Sanctum bearer token, so the app downloads the file with
  `expo-file-system` (bearer + `company` header, host forced to the configured API endpoint, path validated) into the cache, then on Android opens it via
  `FileSystem.getContentUriAsync` + `expo-intent-launcher` (VIEW, application/pdf) and on iOS shows the share sheet (`Share.share({url})`).
  `expo-sharing` is not a dependency and was not added (new native module, not required); Android therefore opens a PDF viewer instead of a share sheet
  (the viewer's own share works). Failure shows the existing `validation.wrong` message. No payment PDF screen exists yet (nothing to wire).
* Tests: `__tests__/idempotency-pdf.test.js`.

## Hard blockers for store publishing

* **Google Play**: new apps and updates must target API 35 or higher (rising each year around August; check Play Console for the
  current number). This build targets 30 (RN 0.63 / AGP 4.1 / compileSdk 30). Play will reject the upload. Raising `targetSdkVersion`
  alone is not viable: RN 0.63 and its native modules do not build or behave correctly on API 34+ (foreground service types,
  exported-component rules, scoped storage, Java 17 requirement of AGP 8). Play also requires AAB, 64-bit libs (present), and a
  privacy policy / data-safety form.
* **Apple App Store / TestFlight**: needs an Apple Developer Program account (USD 99/year), a distribution certificate and provisioning
  profile, and Xcode. SDK 42 / RN 0.63 does not build with current Xcode (arm64 simulator, Flipper/Folly/boost pod breakages, missing
  deployment-target fixes). Realistically only feasible after the SDK upgrade below. Local iOS build is not possible in this repo today
  (no `ios/` generated, no account, no certificates). EAS Build is the usual path.
* Sideloaded APK distribution (direct link, MDM) works today with this build; the key must be kept stable.

## Upgrading Expo SDK 42 -> current (what it entails)

Expo supports one SDK at a time with `expo upgrade`; the safe path is stepwise, with a smoke test of each hop:
42 -> 43 -> 44 -> 45 -> 46 -> 47 -> 48 -> 49 -> 50 -> then each current release (about 10-14 hops). Alternatively create a fresh
project on the latest SDK and port `src/`, which is usually faster than hopping.

Work items:
* React Native 0.63 -> 0.7x/0.8x (New Architecture default, Hermes default, Gradle 8, AGP 8, JDK 17, compileSdk 35/36, Kotlin 1.9+, Xcode 16).
* React 16.13 -> 18/19; react-navigation v5 -> v6/v7 (API changes in stack/tabs, `@react-navigation/compat` removed);
  `react-native-appearance`, `expo-app-loading`, `react-native-unimodules`, `@react-native-community/masked-view`,
  `react-native-toolbar-android`, `react-native-modal-datetime-picker`, `react-native-render-html` v4 -> v6 (rewrite of HTML rendering),
  `react-native-elements` v1 -> v4+, `redux-form` + `redux-storage` + redux 3 (unmaintained; replace/modernise), `react-native-web` 0.13.
* expo-updates / expo-image-picker / expo-file-system / expo-document-picker APIs changed (async/`assets` results, scoped storage on Android 13+).
* Android 13/14/15 behaviour: runtime permission changes (READ_MEDIA_*, no WRITE_EXTERNAL_STORAGE), edge-to-edge on 15, exported flag
  rules, predictive back.
* Add EAS (or keep this local flow updated), Sentry, CI, and a real jest script.
* Effort estimate: 2-4 engineer-weeks for a straight port of this app size (rough estimate, not measured) if done by someone
  fluent in RN, plus 1-2 weeks of device QA on Android and iOS; 6+ weeks if the redux-form/redux-storage and html-rendering stacks are rewritten.
  The risk is regressions across forms, PDF/share, biometrics and image upload (hosting limit of ~64 KB bodies, see README).
