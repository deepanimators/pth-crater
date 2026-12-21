import React, {Component} from 'react';
import {View, BackHandler} from 'react-native';
import * as Linking from 'expo-linking';
import {styles, Container} from './update-app-version-styles';
import {Text, AssetImage, BaseButton} from '@/components';
import t from 'locales/use-translation';
import {isAndroidPlatform} from '@/helpers/platform';
import {ITheme} from '@/interfaces';
import {APP_VERSION} from '../../../config';

export default class UpdateAppVersion extends Component<IProps, IStates> {
  constructor(props) {
    super(props);
    this.state = {loading: false};
  }

  componentDidMount() {
    BackHandler.addEventListener(
      'hardwareBackPress',
      this.handleBackButtonClick
    );
  }

  componentWillUnmount() {
    BackHandler.removeEventListener(
      'hardwareBackPress',
      this.handleBackButtonClick
    );
  }

  /** Release published on the TUC Now marketplace (passed by the version-check saga). */
  getRelease = () => this.props.route?.params?.release ?? null;

  isMandatory = () => this.getRelease()?.mandatory !== false;

  handleBackButtonClick = () => {
    // A mandatory update cannot be dismissed with the hardware back button.
    return this.isMandatory();
  };

  getStoreUrl = () => {
    const release = this.getRelease();
    const platform = isAndroidPlatform ? 'android' : 'ios';
    const fromRelease =
      typeof release?.store_url === 'string'
        ? release.store_url
        : release?.store_url?.[platform] ?? release?.store_urls?.[platform];

    if (typeof fromRelease === 'string' && /^https:\/\//i.test(fromRelease)) {
      return fromRelease;
    }

    // TUC Book is a new store listing (com.tucbook.app). Set the numeric App
    // Store id here once the iOS listing exists; until then open the store search.
    const IOS_APP_STORE_ID = null;

    return isAndroidPlatform
      ? 'https://play.google.com/store/apps/details?id=com.tucbook.app'
      : IOS_APP_STORE_ID
      ? `https://apps.apple.com/app/id${IOS_APP_STORE_ID}`
      : 'https://apps.apple.com/search?term=TUC%20Book';
  };

  /** Markdown release notes -> short plain text (the app has no markdown renderer). */
  getNotes = () => {
    const md = String(
      this.getRelease()?.changelog_markdown ??
        this.getRelease()?.changelog_md ??
        ''
    );
    return md
      .replace(/```[\s\S]*?```/g, '')
      .replace(/^#{1,6}\s*/gm, '')
      .replace(/[*_`>]/g, '')
      .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
      .trim()
      .slice(0, 600);
  };

  onUpdateApp = async () => {
    await this.setState({loading: true});

    Linking.openURL(this.getStoreUrl());

    setTimeout(() => {
      this.setState({loading: false});
    }, 1000);
  };

  onLater = () => {
    this.props.navigation?.goBack?.();
  };

  render() {
    const {theme} = this.props;
    const release = this.getRelease();
    const mandatory = this.isMandatory();
    const notes = this.getNotes();

    return (
      <Container>
        <View style={styles.main}>
          <View style={styles.logoContainer}>
            <AssetImage
              source={AssetImage.images[(theme?.mode)].logo}
              style={styles.imgLogo}
            />
          </View>

          <View style={styles.bodyContainer}>
            <Text
              h5
              style={styles.title}
              bold2={theme?.mode === 'dark'}
              color={theme?.text?.primaryColor}
            >
              {mandatory ? t('update_app.title') : t('update_app.optional_title')}
            </Text>

            <Text
              h6
              center
              style={styles.description}
              medium={theme?.mode === 'dark'}
              color={theme?.text?.fourthColor}
            >
              {mandatory
                ? t('update_app.description')
                : t('update_app.optional_description')}
            </Text>

            {release?.version ? (
              <Text
                center
                style={styles.description}
                color={theme?.text?.fourthColor}
              >
                {`${t('update_app.current_version')}: ${APP_VERSION}  •  ${t(
                  'update_app.latest_version'
                )}: ${release.version}`}
              </Text>
            ) : null}

            {mandatory && release ? (
              <Text center bold2 color={theme?.text?.primaryColor}>
                {t('update_app.required_badge')}
              </Text>
            ) : null}

            {notes ? (
              <View style={styles.description}>
                <Text bold2 color={theme?.text?.primaryColor}>
                  {t('update_app.whats_new')}
                </Text>
                <Text color={theme?.text?.fourthColor}>{notes}</Text>
              </View>
            ) : null}
          </View>

          <BaseButton
            type="primary-gradient"
            base-class="mt-30 mx-5"
            onPress={this.onUpdateApp}
            loading={this.state.loading}
          >
            {t('button.update_capital')}
          </BaseButton>

          {!mandatory ? (
            <BaseButton
              type="primary-btn-outline"
              base-class="mt-10 mx-5"
              onPress={this.onLater}
            >
              {t('update_app.later')}
            </BaseButton>
          ) : null}
        </View>
      </Container>
    );
  }
}

interface IProps {
  /**
   * An active theme object.
   * @see ITheme
   */
  theme: ITheme;

  /** navigation route; `params.release` carries the marketplace release. */
  route?: any;
  navigation?: any;
}

interface IStates {
  /**
   * The loading indicator for the button.
   */
  loading?: Boolean;
}
