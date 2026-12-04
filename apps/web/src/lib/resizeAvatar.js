// Client-side avatar preparation: decode, center-crop to a square, downscale
// to 256px, re-encode as a compact data URL (~8-25KB). The backend validates
// but never resizes (no server-side image library) - this helper is the size
// gate, and the server rejects anything that skipped it.
const SIZE = 256

export async function resizeAvatar(file) {
  if (file.size > 10 * 1024 * 1024) {
    throw new Error('Image is too large (max 10MB).')
  }

  const img = await decode(file)
  const w = img.naturalWidth || img.width
  const h = img.naturalHeight || img.height

  const canvas = document.createElement('canvas')
  canvas.width = SIZE
  canvas.height = SIZE
  const side = Math.min(w, h)
  canvas
    .getContext('2d')
    .drawImage(img, (w - side) / 2, (h - side) / 2, side, side, 0, 0, SIZE, SIZE)
  if (img.close) img.close()

  // Safari can't encode webp and silently returns a PNG data URL instead -
  // check the prefix rather than trusting the requested type.
  let url = canvas.toDataURL('image/webp', 0.85)
  if (!url.startsWith('data:image/webp')) url = canvas.toDataURL('image/jpeg', 0.82)
  return url
}

async function decode(file) {
  try {
    return await createImageBitmap(file)
  } catch {
    // Older-browser fallback; formats the browser can't decode (e.g. HEIC)
    // land in onerror and surface as a friendly message.
    return await new Promise((resolve, reject) => {
      const url = URL.createObjectURL(file)
      const img = new Image()
      img.onload = () => {
        URL.revokeObjectURL(url)
        resolve(img)
      }
      img.onerror = () => {
        URL.revokeObjectURL(url)
        reject(new Error("That image format isn't supported by your browser - try a JPEG or PNG."))
      }
      img.src = url
    })
  }
}
