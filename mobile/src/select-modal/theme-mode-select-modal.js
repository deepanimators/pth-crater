import React from 'react';
import {SelectField} from '@/components';
import t from 'locales/use-translation';

export const ThemeModeSelectModal = props => (
  <SelectField
    {...props}
    items={[
      {code: 'light', name: t('tucbook.theme_light')},
      {code: 'dark', name: t('tucbook.theme_dark')},
      {code: 'system', name: t('tucbook.theme_system')}
    ]}
    label={t('tucbook.appearance')}
    icon="adjust"
    rightIcon="angle-right"
    displayName="name"
    searchFields={['name']}
    compareField="code"
    isInternalSearch
    placeholder={t('tucbook.appearance')}
    headerProps={{title: t('tucbook.appearance'), rightIconPress: null}}
    listViewProps={{hasAvatar: false}}
    emptyContentProps={{contentType: 'languages'}}
    baseSelectProps={{leftIconProps: {size: 14}}}
  />
);
