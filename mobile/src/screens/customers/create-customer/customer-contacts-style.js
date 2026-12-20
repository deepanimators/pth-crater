import {StyleSheet} from 'react-native';
import {colors} from '@/styles';

export const styles = {
  help: {
    marginTop: 2,
    marginBottom: 8
  },
  card: theme => ({
    borderWidth: 1,
    borderRadius: 6,
    padding: 12,
    marginBottom: 14,
    borderColor: theme?.input?.borderColor ?? colors.veryLightGray
  }),
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    marginTop: 6
  },
  primary: {
    flexDirection: 'row',
    alignItems: 'center'
  },
  radio: theme => ({
    width: 18,
    height: 18,
    borderRadius: 9,
    borderWidth: 1.5,
    marginRight: 8,
    borderColor: theme?.input?.borderColor ?? colors.darkGray
  }),
  radioChecked: theme => ({
    borderWidth: 5,
    borderColor: theme?.viewLabel?.thirdColor ?? colors.primaryLight
  }),
  remove: {
    color: colors.danger
  },
  error: {
    color: colors.danger,
    marginBottom: 8
  },
  add: {
    marginBottom: 10
  }
};
