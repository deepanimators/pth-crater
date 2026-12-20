import React from 'react';
import {Field} from 'redux-form';
import {isEmpty} from '@/constants';
import {BaseDropdownPicker} from '@/components';

// A saved value that is no longer in the field's options (e.g. an old free-text
// GST No typed before the field became a dropdown fed by the company's
// `gst_numbers` setting) must still show up and survive a save.
const DropdownWithCurrentValue = props => {
  const current = props?.input?.value;
  const items = props.items ?? [];
  const hasCurrent =
    current && !items.some(item => `${item.value}` === `${current}`);

  return (
    <BaseDropdownPicker
      {...props}
      items={hasCurrent ? [{label: `${current}`, value: current}, ...items] : items}
    />
  );
};

export function DropdownType({field, name, disabled}) {
  const {
    label = null,
    is_required = false,
    placeholder = null,
    options = []
  } = field;

  const optionsFormat = () => {
    const items = [];
    if (isEmpty(options)) return [];

    options.map(option => {
      if (option && option.length !== 0)
        items.push({
          label: option,
          value: option
        });
    });

    return items;
  };

  return (
    <Field
      name={name}
      component={DropdownWithCurrentValue}
      label={label}
      fieldIcon="align-center"
      items={optionsFormat()}
      isRequired={is_required}
      defaultPickerOptions={{
        label: placeholder ?? 'Select an item...',
        value: null
      }}
      findValueByForm={false}
      disabled={disabled}
    />
  );
}
