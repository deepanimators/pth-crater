// Hosting edge rejects request bodies above 64 KB, so images are shrunk in
// the browser before upload (whole request body must stay under ~56 KB).
export const MAX_UPLOAD_BYTES = 48 * 1024
export const MAX_BASE64_FILE_BYTES = 36 * 1024
const MAX_DIMENSION = 600
export const MAX_AVATAR_DIMENSION = 400

function loadImage(file) {
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(file)
    const img = new Image()
    img.onload = () => {
      URL.revokeObjectURL(url)
      resolve(img)
    }
    img.onerror = (e) => {
      URL.revokeObjectURL(url)
      reject(e)
    }
    img.src = url
  })
}

function toBlob(canvas, type, quality) {
  return new Promise((resolve) => canvas.toBlob(resolve, type, quality))
}

function renameFor(file, type) {
  const ext = { 'image/png': 'png', 'image/webp': 'webp', 'image/jpeg': 'jpg' }[type]
  return file.name.replace(/\.[^.]+$/, '') + '.' + ext
}

// Resolves a File no larger than maxBytes, or null if it can't be shrunk enough.
// Pass maxDimension to cap the longest side (defaults to 600px; use 400 for avatars).
// Pass { jpeg: true } to always re-encode as JPEG on a white background (PDF logos).
export async function compressImage(
  file,
  maxBytes = MAX_UPLOAD_BYTES,
  maxDimension = MAX_DIMENSION,
  { jpeg = false } = {}
) {
  if (!file.type.startsWith('image/') || file.type === 'image/svg+xml' || file.type === 'image/gif') {
    return file.size <= maxBytes ? file : null
  }

  if (file.size <= maxBytes && !(jpeg && file.type !== 'image/jpeg')) return file

  let img
  try {
    img = await loadImage(file)
  } catch (e) {
    return file.size <= maxBytes ? file : null
  }

  let scale = Math.min(1, maxDimension / Math.max(img.width, img.height))

  for (let attempt = 0; attempt < 10; attempt++) {
    const canvas = document.createElement('canvas')
    canvas.width = Math.max(1, Math.round(img.width * scale))
    canvas.height = Math.max(1, Math.round(img.height * scale))
    const ctx = canvas.getContext('2d')
    if (jpeg) {
      ctx.fillStyle = '#ffffff'
      ctx.fillRect(0, 0, canvas.width, canvas.height)
    }
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height)

    // keep transparency first (png, then webp with alpha), then drop to jpeg
    const candidates = jpeg
      ? [
          ['image/jpeg', 0.9],
          ['image/jpeg', 0.8],
          ['image/jpeg', 0.6],
          ['image/jpeg', 0.45],
          ['image/jpeg', 0.3],
        ]
      : file.type === 'image/png'
        ? [
            ['image/png'],
            ['image/webp', 0.85],
            ['image/webp', 0.6],
            ['image/webp', 0.4],
            ['image/webp', 0.3],
            ['image/jpeg', 0.5],
            ['image/jpeg', 0.3],
          ]
        : [
            ['image/jpeg', 0.8],
            ['image/jpeg', 0.6],
            ['image/jpeg', 0.45],
            ['image/jpeg', 0.3],
          ]

    for (const [type, quality] of candidates) {
      const blob = await toBlob(canvas, type, quality)
      if (blob && blob.type === type && blob.size <= maxBytes) {
        return new File([blob], renameFor(file, type), { type })
      }
    }

    scale *= 0.7
  }

  return null
}
