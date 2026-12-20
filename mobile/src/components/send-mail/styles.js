import {StyleSheet} from 'react-native';
import {colors} from '@/styles';

export default styles = StyleSheet.create({
  loadingContainer: {
    marginTop: '50%'
  },
  chips: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    marginTop: 4,
    marginBottom: 10
  },
  chip: theme => ({
    borderWidth: 1,
    borderRadius: 16,
    paddingHorizontal: 10,
    paddingVertical: 5,
    marginRight: 8,
    marginBottom: 6,
    borderColor: theme?.input?.borderColor ?? colors.darkGray
  }),
  chipSelected: theme => ({
    backgroundColor: theme?.viewLabel?.thirdColor ?? colors.primaryLight,
    borderColor: theme?.viewLabel?.thirdColor ?? colors.primaryLight
  })
});
