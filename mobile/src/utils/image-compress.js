import {Image} from 'react-native';
import * as ImageManipulator from 'expo-image-manipulator';

/**
 * The hosting edge rejects any request body larger than ~64 KB with a 403
 * (see docs/mobile/01-... / README). The app sends every file as base64 inside
 * the request, so the BASE64 string must stay below these budgets.
 */
export const UPLOAD_LIMITS = {
  /** base64 budget for company logo / avatars (request stays ~40 KB). */
  IMAGE_BASE64_BYTES: 36 * 1024,
  /** base64 budget for receipts / attachments (request stays ~56 KB). */
  FILE_BASE64_BYTES: 48 * 1024,
  LOGO_MAX_DIMENSION: 600,
  AVATAR_MAX_DIMENSION: 400,
  DEFAULT_MAX_DIMENSION: 600
};

const IMAGE_EXT = /\.(jpe?g|png|gif|webp|heic|heif|bmp)$/i;
const ALPHA_EXT = /\.(png|gif|webp)$/i;
const QUALITY_LADDER = [0.8, 0.6, 0.4];
const MAX_PASSES = 5;

const mimeOf = file => `${file?.mimeType ?? file?.type ?? ''}`.toLowerCase();

/**
 * Is the picked file an image (image picker result or document picker result)?
 */
export const isImageFile = file => {
  const mime = mimeOf(file);
  if (mime.startsWith('image')) return true;
  return IMAGE_EXT.test(file?.name ?? file?.uri ?? '');
};

/**
 * Can the picked image contain transparency (PNG/GIF/WebP)?
 */
export const mayHaveAlpha = file => {
  const mime = mimeOf(file);
  if (/png|gif|webp/.test(mime)) return true;
  return ALPHA_EXT.test(file?.name ?? file?.uri ?? '');
};

/**
 * Read the pixel size of a local image.
 */
export const getImageSize = file =>
  new Promise(resolve => {
    if (file?.width && file?.height) {
      resolve({width: file.width, height: file.height});
      return;
    }
    Image.getSize(
      file.uri,
      (width, height) => resolve({width, height}),
      () => resolve(null)
    );
  });

/**
 * Pixel size an image would have after scaling its longest side to maxDimension.
 */
export const scaledSize = ({width, height}, maxDimension) => {
  const ratio = Math.min(1, maxDimension / Math.max(width, height));
  return {
    width: Math.max(1, Math.round(width * ratio)),
    height: Math.max(1, Math.round(height * ratio))
  };
};

/**
 * Downscale + JPEG re-encode an image until its base64 fits `maxBase64Bytes`.
 *
 * @returns {Promise<{ok: true, file: object} | {ok: false, reason: string}>}
 *   file keeps the picker fields and gets: uri (jpg), base64, width, height,
 *   type 'image', mimeType 'image/jpeg', name (.jpg).
 */
export const compressImage = async (file, options = {}) => {
  const {
    maxDimension = UPLOAD_LIMITS.DEFAULT_MAX_DIMENSION,
    maxBase64Bytes = UPLOAD_LIMITS.IMAGE_BASE64_BYTES
  } = options;

  try {
    const size = await getImageSize(file);
    const start = size ? scaledSize(size, maxDimension) : null;

    let factor = 1;

    for (let pass = 0; pass < MAX_PASSES; pass++) {
      let resize = [];

      if (start) {
        resize = [
          {
            resize: {
              width: Math.max(1, Math.round(start.width * factor)),
              height: Math.max(1, Math.round(start.height * factor))
            }
          }
        ];
      }

      for (const compress of QUALITY_LADDER) {
        const result = await ImageManipulator.manipulateAsync(
          file.uri,
          resize,
          {
            compress,
            format: ImageManipulator.SaveFormat.JPEG,
            base64: true
          }
        );

        if (result?.base64 && result.base64.length <= maxBase64Bytes) {
          const baseName = (file?.name ?? 'image').replace(/\.[^./]+$/, '');
          return {
            ok: true,
            file: {
              ...file,
              uri: result.uri,
              base64: result.base64,
              width: result.width,
              height: result.height,
              type: 'image',
              mimeType: 'image/jpeg',
              name: `${baseName}.jpg`
            }
          };
        }
      }

      factor *= 0.7;
    }
  } catch (e) {
    return {ok: false, reason: 'failed'};
  }

  return {ok: false, reason: 'image_too_large'};
};

/**
 * Check a non-image file (PDF, document ...) against the base64 budget.
 * `base64` is the already-read base64 string.
 */
export const checkFileBudget = (
  base64,
  maxBase64Bytes = UPLOAD_LIMITS.FILE_BASE64_BYTES
) => (base64 && base64.length <= maxBase64Bytes ? {ok: true} : {ok: false, reason: 'too_large'});
