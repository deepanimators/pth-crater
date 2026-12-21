import React from 'react';
import styles from './account-style';
import {Field, change, initialize} from 'redux-form';
import t from 'locales/use-translation';
import {APP_VERSION} from '../../../config';
import {keyboardType} from '@/helpers/keyboard';
import {IProps, IStates} from './account-type.d';
import {fetchCurrentUser, updateCurrentUser} from 'stores/user/actions';
import {ACCOUNT_FORM} from 'stores/user/types';
import {secondaryHeader} from '@/utils';
import {LanguageSelectModal, ThemeModeSelectModal} from '@/select-modal';
import {getThemeMode, setThemeMode} from '@/utils/theme-mode';
import {updateUserSettings} from 'stores/user/service';
import {
  Text,
  DefaultLayout,
  BaseInput,
  BaseDivider,
  FilePicker,
  BaseButtonGroup,
  BaseButton,
  View
} from '@/components';

export default class Account extends React.Component<IProps, IStates> {
  constructor(props) {
    super(props);

    this.state = {
      isFetchingInitialData: true,
      avatar: null,
      avatarUrl: null,
      fileLoading: false
    };
  }

  componentDidMount() {
    const {dispatch} = this.props;
    dispatch(fetchCurrentUser(this.setInitialData));
  }

  setInitialData = data => {
    const {dispatch} = this.props;
    const user = {
      name: data.name,
      email: data.email,
      language: data.language,
      themeMode: getThemeMode()
    };
    dispatch(initialize(ACCOUNT_FORM, user));
    this.setState({avatarUrl: data?.avatar, isFetchingInitialData: false});
  };

  setFormField = (field, value) => {
    this.props.dispatch(change(ACCOUNT_FORM, field, value));
  };

  onSave = values => {
    const {dispatch, isSaving} = this.props;
    const {isFetchingInitialData, fileLoading, avatar} = this.state;

    if (isSaving || isFetchingInitialData || fileLoading) {
      return;
    }

    // appearance is a device/profile preference saved on selection, not part of the account payload
    const {themeMode, ...accountValues} = values;

    dispatch(updateCurrentUser(accountValues, avatar));
  };

  render() {
    let accountRefs: any = {};
    const {handleSubmit, theme, isSaving, languages} = this.props;
    const {isFetchingInitialData, avatarUrl, fileLoading} = this.state;
    const headerProps = secondaryHeader({
      ...this.props,
      rightIconPress: handleSubmit(this.onSave),
      isAllowToEdit: true
    });
    const bottomAction = (
      <BaseButtonGroup>
        <BaseButton
          loading={isSaving}
          disabled={isFetchingInitialData || fileLoading}
          onPress={handleSubmit(this.onSave)}
        >
          {t('button.save')}
        </BaseButton>
      </BaseButtonGroup>
    );

    return (
      <DefaultLayout
        headerProps={headerProps}
        bottomAction={bottomAction}
        loadingProps={{is: isFetchingInitialData}}
        bodyStyle="px-20"
      >
        <Field
          name={'avatar'}
          component={FilePicker}
          hasAvatar
          onChangeCallback={val => this.setState({avatar: val})}
          uploadedFileUrl={avatarUrl}
          containerStyle={styles.avatarContainer}
          imageContainerStyle={styles.imageContainerStyle}
          style={styles.imageStyle}
          loadingContainerStyle={styles.loadingContainerStyle}
          fileLoading={val => this.setState({fileLoading: val})}
        />

        <Field
          name={'name'}
          component={BaseInput}
          isRequired
          hint={t('settings.account.name')}
          onSubmitEditing={() => accountRefs.email.focus()}
        />

        <Field
          name={'email'}
          component={BaseInput}
          isRequired
          hint={t('settings.account.email')}
          onSubmitEditing={() => accountRefs.password.focus()}
          keyboardType={keyboardType.EMAIL}
          refLinkFn={ref => (accountRefs.email = ref)}
        />

        <Field
          name={'password'}
          component={BaseInput}
          hint={t('settings.account.password')}
          onSubmitEditing={() => accountRefs.confirm.focus()}
          secureTextEntry
          refLinkFn={ref => (accountRefs.password = ref)}
          minCharacter={8}
        />

        <Field
          name={'confirmPassword'}
          component={BaseInput}
          hint={t('settings.account.confirm_password')}
          secureTextEntry
          refLinkFn={ref => (accountRefs.confirm = ref)}
        />

        <Field
          name="language"
          languages={languages}
          component={LanguageSelectModal}
          onSelect={val => this.setFormField('language', val.code)}
          isRequired
        />

        <Field
          name="themeMode"
          component={ThemeModeSelectModal}
          onSelect={val => {
            this.setFormField('themeMode', val.code);
            setThemeMode(val.code);
            // keep the web app in sync (user_settings.theme); a failed save never blocks the switch
            updateUserSettings({theme: val.code})?.catch?.(() => {});
          }}
        />

        <BaseDivider dividerStyle={styles.dividerLine} />

        <View class="my-17">
          <Text color={theme.viewLabel.secondaryColor} h4>
            {t('settings.account.version')}
            {'  '}
            <Text bold2 color={theme.viewLabel.secondaryColor}>
              {APP_VERSION}
            </Text>
          </Text>
        </View>
      </DefaultLayout>
    );
  }
}
