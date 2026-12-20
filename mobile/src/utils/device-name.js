import {Platform} from 'react-native';
import * as Device from 'expo-device';
import {APP_NAME} from '../../config';

/**
 * Token name sent as `device_name` on login. It used to be the user's e-mail,
 * which made every Sanctum token indistinguishable; use the device instead.
 */
export const getDeviceName = () => {
  const device = Device.deviceName || Device.modelName || Platform.OS;
  return `${APP_NAME} - ${device}`.slice(0, 100);
};
