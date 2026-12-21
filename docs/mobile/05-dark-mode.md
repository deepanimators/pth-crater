# Mobile dark mode

Findings
* The app already has a full dark palette: `src/theme/dark.js` / `light.js`, applied through styled-components'
  `ThemeProvider` and the redux `common.theme`. `app.json` has `userInterfaceStyle: automatic`.
* Before this change the scheme could only follow the device (`Appearance.getColorScheme()`); no manual switch.

Changes
* `src/utils/theme-mode.js`: stored mode (`light|dark|system`, AsyncStorage key `theme_mode`, default `system`),
  subscribe/notify, `resolveColorScheme()`.
* `src/index.js`: loads the stored mode on start, re-applies on change and when the app returns to the foreground.
* `src/select-modal/theme-mode-select-modal.js` + a field in Settings → Account (`screens/account/account.js`); choosing a mode
  applies it immediately and saves `theme` to `user_settings` (`PUT /me/settings`), the same key the web app uses.
* Strings: `tucbook.appearance|theme_light|theme_dark|theme_system` in all 15 mobile locales.

Gaps / not verified (no device or emulator was available)
* Screens that hard-code colours instead of `theme.*` will not flip: about 10 files contain hex literals (`grep -rln "#[0-9A-Fa-f]\{6\}" src`).
* The server theme is written but not read back on login (device value wins). Read `theme` from `/me/settings` after login if you want cross-device sync.
