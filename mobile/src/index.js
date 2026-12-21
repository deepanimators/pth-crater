import React, {Component, useState, useEffect} from 'react';
import {AppState, LogBox} from 'react-native';
import {Provider} from 'react-redux';
import {PersistGate} from 'redux-persist/integration/react';
import {Appearance, AppearanceProvider} from 'react-native-appearance';
import {ThemeProvider} from 'styled-components/native';
import {SafeAreaProvider} from 'react-native-safe-area-context';
import {store, persistor} from '@/stores';
import {ApplicationNavigator} from './navigation';
import {switchTheme} from './constants';
import {colors, loadFonts} from './styles';
import {darkTheme} from './theme/dark';
import {lightTheme} from './theme/light';
import {FlashMessage, Loading} from '@/components';
import {
  loadThemeMode,
  resolveColorScheme,
  subscribeThemeMode
} from '@/utils/theme-mode';

console.warn = () => {};
LogBox.ignoreLogs(['Warning: ...']);
LogBox.ignoreAllLogs();

interface IState {
  theme: any;
}

class App extends Component<{}, IState> {
  constructor(props) {
    super(props);
    this.state = {theme: null};
  }

  componentDidMount() {
    loadThemeMode().then(() =>
      this.switchCurrentTheme(resolveColorScheme(Appearance.getColorScheme()))
    );
    this.unsubscribeThemeMode = subscribeThemeMode(() =>
      this.switchCurrentTheme(resolveColorScheme(Appearance.getColorScheme()))
    );
    AppState?.addEventListener?.('change', this.handleAppStateChange);
  }

  componentWillUnmount() {
    this.unsubscribeThemeMode?.();
    AppState?.removeEventListener?.('change', this.handleAppStateChange);
  }

  handleAppStateChange = nextAppState => {
    try {
      if (nextAppState !== 'active') {
        return;
      }

      const newColorScheme = resolveColorScheme(Appearance.getColorScheme());
      const oldColorScheme = this.state?.theme?.mode;

      newColorScheme !== oldColorScheme &&
        this.switchCurrentTheme(newColorScheme);
    } catch (e) {}
  };

  switchCurrentTheme = colorScheme => {
    const theme = colorScheme === 'dark' ? darkTheme : lightTheme;

    this.setState({theme});
    store?.dispatch?.(switchTheme(theme));
  };

  render() {
    const {theme} = this.state;

    if (!theme) {
      return <Loading color={colors.primaryLight} />;
    }

    return (
      <ThemeProvider theme={theme}>
        <SafeAreaProvider>
          <FlashMessage position="top" />
          <ApplicationNavigator />
        </SafeAreaProvider>
      </ThemeProvider>
    );
  }
}

export default () => {
  const [fontLoaded, setFontLoaded] = useState(false);
  useEffect(() => {
    loadFonts(() => setFontLoaded(true));
    return () => {};
  }, []);

  return (
    <Provider store={store}>
      <PersistGate persistor={persistor}>
        {fontLoaded && (
          <AppearanceProvider>
            <App />
          </AppearanceProvider>
        )}
      </PersistGate>
    </Provider>
  );
};
