import {StyleProp, ViewStyle} from 'react-native';
import {ITheme} from '@/interfaces';

export interface IProps {
  /**
   * Label of file picker view.
   */
  label?: string;

  /**
   * Styling for main container.
   */
  containerStyle?: StyleProp<ViewStyle> | any;

  /**
   * Invoked with the the change event as an argument when the value changes.
   */
  onChangeCallback?: (callback: any) => void;

  /**
   * Styling for main container.
   */
  style?: StyleProp<ViewStyle> | any;

  /**
   * Styles for the container surrounding the image.
   */
  imageContainerStyle?: StyleProp<ViewStyle> | any;

  /**
   * If true, show avatar based view.
   */
  hasAvatar?: boolean;

  /**
   * Styles for the container surrounding the loader.
   */
  loadingContainerStyle?: StyleProp<ViewStyle> | any;

  /**
   * If true, show document based view.
   */
  withDocument?: boolean;

  /**
   * An action to return document availability.
   */
  fileLoading?: (callback: any) => void;

  /**
   * The URL of current uploaded document.
   */
  uploadedFileUrl?: string;

  /**
   * The type of current uploaded document.
   */
  uploadedFileType?: string;

  /**
   * If true, save the image in the cache.
   */
  showUploadedImageAsCache?: boolean;

  /**
   * If true the user won't be able to press.
   * @default false
   */
  disabled?: boolean;

  /**
   * Max size of the BASE64 string sent to the server (the hosting edge
   * rejects request bodies above ~64 KB). Defaults: 36 KB for avatars,
   * 48 KB otherwise.
   */
  maxBase64Bytes?: number;

  /**
   * Longest image side in pixels after downscaling.
   * Defaults: 400 for avatars, 600 otherwise.
   */
  maxDimension?: number;

  /**
   * Images are always re-encoded to JPEG on the device. Kept for readability
   * at call sites that rely on a JPEG upload (company logo).
   */
  forceJpeg?: boolean;

  /**
   * Paint transparent images (PNG/GIF/WebP) on a white background before the
   * JPEG encode, so logos don't turn black.
   */
  whiteBackground?: boolean;

  /**
   * An active theme object.
   * @see ITheme
   */
  theme: ITheme;
}

export interface IStates {
  /**
   * Local image being painted on a white background (internal).
   */
  flatten?: {uri: string; width: number; height: number} | null;

  /**
   * The path of currently uploaded image
   */
  image: string;

  /**
   * The loading indicator for the document.
   */
  loading?: boolean;

  /**
   * The type of action for the uploaded files.
   */
  action: string | 'DOCUMENT' | 'GALLERY' | 'CAMERA';

  /**
   * An array of objects with data for each dropdown option.
   */
  options: Array<any>;
}
