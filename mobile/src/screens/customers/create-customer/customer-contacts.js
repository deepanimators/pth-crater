import React from 'react';
import {TouchableOpacity, View as RNView} from 'react-native';
import {Field, change} from 'redux-form';
import t from 'locales/use-translation';
import {keyboardType} from '@/helpers/keyboard';
import {BaseButton, BaseInput, BaseLabel, CheckBox, Text} from '@/components';
import {emptyContact, isTrue} from 'stores/customer/helpers';
import {styles} from './customer-contacts-style';

const MAX_CONTACTS = 25;

/**
 * Repeatable "Contacts" rows for a customer (web: CustomerContactsEditor.vue).
 * Rendered through redux-form <FieldArray name="contacts" />.
 */
export const CustomerContacts = props => {
  const {fields, theme, disabled, dispatch, formName, meta} = props;

  const setField = (index, key, value) =>
    dispatch(change(formName, `${fields.name}[${index}].${key}`, value));

  const setPrimary = index =>
    fields.forEach((_, i) => setField(i, 'is_primary', i === index));

  const removeContact = index => {
    const removedPrimary = isTrue(fields.get(index)?.is_primary);
    fields.remove(index);
    // keep exactly one primary contact when rows remain
    if (removedPrimary && fields.length > 1) {
      const first = index === 0 ? 1 : 0;
      setTimeout(() => setField(first > index ? first - 1 : first, 'is_primary', true), 0);
    }
  };

  const addContact = () => {
    if (fields.length >= MAX_CONTACTS) return;
    fields.push(emptyContact(fields.length === 0));
  };

  const labelColor = theme?.viewLabel?.primaryColor;

  return (
    <RNView>
      <BaseLabel mt-10>{t('tucbook.contacts')}</BaseLabel>
      <Text h6 color={theme?.viewLabel?.secondaryColor} style={styles.help}>
        {t('tucbook.contacts_help')}
      </Text>

      {fields.map((member, index) => {
        const contact = fields.get(index) ?? {};
        return (
          <RNView key={member} style={styles.card(theme)}>
            <Field
              name={`${member}.name`}
              component={BaseInput}
              isRequired
              hint={t('tucbook.contact_person_name')}
              keyboardType={keyboardType.DEFAULT}
              disabled={disabled}
            />
            <Field
              name={`${member}.email`}
              component={BaseInput}
              isRequired
              hint={t('customers.email')}
              keyboardType={keyboardType.EMAIL}
              autoCapitalize="none"
              disabled={disabled}
            />
            <Field
              name={`${member}.phone`}
              component={BaseInput}
              hint={t('customers.phone')}
              keyboardType={keyboardType.PHONE}
              disabled={disabled}
            />
            <Field
              name={`${member}.position`}
              component={BaseInput}
              hint={t('tucbook.contact_position')}
              keyboardType={keyboardType.DEFAULT}
              disabled={disabled}
            />

            <RNView style={styles.row}>
              <TouchableOpacity
                activeOpacity={0.7}
                disabled={disabled}
                onPress={() => setPrimary(index)}
                style={styles.primary}
              >
                <RNView
                  style={[
                    styles.radio(theme),
                    isTrue(contact?.is_primary) && styles.radioChecked(theme)
                  ]}
                />
                <Text h5 color={labelColor}>
                  {t('tucbook.contact_primary')}
                </Text>
              </TouchableOpacity>

              {!disabled && (
                <TouchableOpacity
                  activeOpacity={0.7}
                  onPress={() => removeContact(index)}
                >
                  <Text h5 style={styles.remove}>
                    {t('button.remove')}
                  </Text>
                </TouchableOpacity>
              )}
            </RNView>

            <Field
              name={`${member}.receive_emails`}
              component={CheckBox}
              label={t('tucbook.contact_receives_emails')}
              disabled={disabled}
            />
          </RNView>
        );
      })}

      {meta?.error ? (
        <Text h6 style={styles.error}>
          {t(meta.error)}
        </Text>
      ) : null}

      {!disabled && (
        <BaseButton
          type="primary-btn-outline"
          onPress={addContact}
          disabled={fields.length >= MAX_CONTACTS}
          style={styles.add}
        >
          {t('tucbook.add_contact')}
        </BaseButton>
      )}
    </RNView>
  );
};
