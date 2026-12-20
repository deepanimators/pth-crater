import React from 'react';
import {View as RNView} from 'react-native';
import {Text} from '@/components';
import t from 'locales/use-translation';
import {isBillOfSupply} from 'stores/customer/helpers';
import {colors} from '@/styles';

// One address as printable lines: name, street 1, street 2, city/state, zip
export const addressLines = address => {
  if (!address) return [];
  const {name, address_street_1, address_street_2, city, state, zip} = address;
  const cityState = [city, state].filter(Boolean).join(', ');
  return [
    name,
    address_street_1,
    address_street_2,
    cityState,
    zip
  ].filter(line => `${line ?? ''}`.trim().length > 0);
};

const Column = ({title, lines, theme}) => {
  if (!lines.length) return null;
  return (
    <RNView style={{flex: 1}}>
      <Text h6 color={theme?.viewLabel?.secondaryColor} style={{marginBottom: 2}}>
        {title}
      </Text>
      {lines.map((line, index) => (
        <Text key={`${title}-${index}`} h6 color={theme?.viewLabel?.primaryColor}>
          {line}
        </Text>
      ))}
    </RNView>
  );
};

/**
 * Read-only "Bill to / Ship to" block (incl. street lines, like the web
 * invoice screen) plus a "Bill of Supply" badge for BOS customers/numbers.
 */
export const CustomerAddressBlock = ({customer, number, theme}) => {
  if (!customer) return null;
  const billing = addressLines(customer?.billing);
  const shipping = addressLines(customer?.shipping);
  const bos = isBillOfSupply(customer, number);

  if (!bos && !billing.length && !shipping.length) return null;

  return (
    <RNView style={{marginTop: 4, marginBottom: 12}}>
      {bos && (
        <Text
          h6
          bold2
          style={{color: colors.primaryLight, marginBottom: 4}}
        >
          {t('tucbook.bill_of_supply_notice')}
        </Text>
      )}
      <RNView style={{flexDirection: 'row'}}>
        <Column title={t('tucbook.bill_to')} lines={billing} theme={theme} />
        <Column title={t('tucbook.ship_to')} lines={shipping} theme={theme} />
      </RNView>
    </RNView>
  );
};
