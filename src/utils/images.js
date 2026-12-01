/**
 * Responsive image helpers.
 *
 * The site's photos come from two places:
 *  - Unsplash URLs (`...?auto=format&fit=crop&w=1200&q=80`): the Unsplash CDN can
 *    resize the same photo on the fly, so we offer several widths of the *same*
 *    image and let the browser pick the smallest one that is still sharp.
 *  - Local hero photos in /images, which have pre-generated `-800` variants.
 *
 * Any other URL (admin uploads, data URIs, etc.) is returned untouched.
 */

const UNSPLASH = /^https:\/\/images\.unsplash\.com\//
const LOCAL_HERO = /^\/images\/(hero-[a-z-]+)\.webp$/

function originalWidth(url) {
  const m = /[?&]w=(\d+)/.exec(url)
  return m ? Number(m[1]) : null
}

/** Same Unsplash photo at a different width (keeps crop/format/quality params). */
export function unsplashAt(url, width) {
  if (typeof url !== 'string' || !UNSPLASH.test(url)) return url
  if (/[?&]w=\d+/.test(url)) return url.replace(/([?&]w=)\d+/, `$1${width}`)
  return url + (url.includes('?') ? '&' : '?') + `w=${width}`
}

/**
 * Build a `srcset` for an image URL.
 * `widths` are candidate widths; for Unsplash, widths larger than the URL's own
 * `w=` are dropped (we never request more than the original markup did).
 * Returns `undefined` when no responsive variants exist, so `:srcset` is omitted.
 */
export function responsiveSrcset(url, widths = [480, 800, 1200]) {
  if (typeof url !== 'string') return undefined

  if (UNSPLASH.test(url)) {
    const max = originalWidth(url)
    const list = [...new Set(widths.filter(w => !max || w <= max).concat(max ? [max] : []))]
      .sort((a, b) => a - b)
    if (list.length < 2) return undefined
    return list.map(w => `${unsplashAt(url, w)} ${w}w`).join(', ')
  }

  const local = LOCAL_HERO.exec(url)
  if (local) {
    return `/images/${local[1]}-800.webp 800w, ${url} 1440w`
  }

  return undefined
}

export const FALLBACK_PROPERTY_IMAGE = '/images/hero-real-estate-800.webp'
export const FALLBACK_FLAT_IMAGE = '/images/hero-pha-flats-800.webp'
export const FALLBACK_PLOT_IMAGE = '/images/hero-moqa-plot-800.webp'
export const FALLBACK_CONSTRUCTION_IMAGE = '/images/hero-construction-800.webp'
export const FALLBACK_SOLAR_IMAGE = '/images/hero-solar-800.webp'
export const FALLBACK_HARSUKH_IMAGE = '/images/hero-harsukh-800.webp'

/**
 * Foolproof image fallback handler.
 * If an image from Unsplash or remote CDN fails or times out,
 * gracefully swap to a local WebP asset so the UI never displays broken boxes.
 */
export function handleImageFallback(event, fallback = FALLBACK_PROPERTY_IMAGE) {
  const el = event?.target
  if (!el || el.dataset.fallbackApplied) return
  el.dataset.fallbackApplied = 'true'
  el.removeAttribute('srcset')
  el.src = fallback
}

/**
 * Resize and compress an uploaded image File into a lightweight WebP data URL
 * (falling back to JPEG if the browser does not support WebP encoding).
 */
export function compressImageFile(file, { maxWidth = 900, quality = 0.78 } = {}) {
  return new Promise((resolve) => {
    const reader = new FileReader()
    reader.onload = (e) => {
      const img = new Image()
      img.onload = () => {
        const canvas = document.createElement('canvas')
        let width = img.width
        let height = img.height
        if (width > maxWidth) {
          height = Math.round((height * maxWidth) / width)
          width = maxWidth
        }
        canvas.width = width
        canvas.height = height
        const ctx = canvas.getContext('2d')
        ctx.drawImage(img, 0, 0, width, height)
        const webp = canvas.toDataURL('image/webp', quality)
        if (webp.startsWith('data:image/webp')) {
          resolve(webp)
        } else {
          resolve(canvas.toDataURL('image/jpeg', quality))
        }
      }
      img.onerror = () => resolve(e.target.result)
      img.src = e.target.result
    }
    reader.readAsDataURL(file)
  })
}

