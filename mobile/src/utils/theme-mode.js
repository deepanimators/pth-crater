import AsyncStorage from '@react-native-async-storage/async-storage';

// Light / dark / system appearance. The palettes live in src/theme/{light,dark}.js; this module only
// decides which one is active. 'system' (default) follows the device, like the web app's System mode.
const STORAGE_KEY = 'theme_mode';

export const THEME_MODES = ['light', 'dark', 'system'];

let mode = 'system';
const listeners = new Set();

export const getThemeMode = () => mode;

export const loadThemeMode = async () => {
  try {
    const stored = await AsyncStorage.getItem(STORAGE_KEY);
    if (THEME_MODES.includes(stored)) {
      mode = stored;
    }
  } catch (e) {}

  return mode;
};

export const setThemeMode = async next => {
  if (!THEME_MODES.includes(next)) {
    return mode;
  }

  mode = next;

  try {
    await AsyncStorage.setItem(STORAGE_KEY, next);
  } catch (e) {}

  listeners.forEach(listener => listener(mode));

  return mode;
};

export const subscribeThemeMode = listener => {
  listeners.add(listener);

  return () => listeners.delete(listener);
};

/** Map the device colour scheme to the scheme to render, honouring the user's choice. */
export const resolveColorScheme = systemScheme =>
  mode === 'system' ? systemScheme : mode;
