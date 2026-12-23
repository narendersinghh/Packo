import { xsrf } from './lib'

const sent = new Set<string>()

/** Sends an error in this browser to the error log, once for each page load. It never gets in the user's way. */
export function sendError(error: unknown, parts?: string | null) {
  const e = error instanceof Error ? error : new Error(typeof error === 'string' ? error : `Not an error object: ${Object.prototype.toString.call(error)}`)
  // Not ours: browser add-ons, cancelled requests, and a harmless notice from the browser itself.
  if (e.name === 'AbortError' || /ResizeObserver loop|^Script error/.test(e.message) || /(chrome|moz|safari-web)-extension:/.test(e.stack ?? '')) return
  if (/Failed to fetch|NetworkError|Load failed|Network Error/i.test(e.message) && !/module/i.test(e.message)) return
  const key = `${e.name}${e.message}`
  if (sent.has(key) || sent.size >= 10) return
  sent.add(key)
  fetch('/errors', {
    method: 'POST', keepalive: true, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
    body: JSON.stringify({ type: e.name.slice(0, 100), message: (e.message || e.name).slice(0, 2000), stack: e.stack?.slice(0, 20000), parts: parts?.replace(/\s*\(?https?:\/\/[^\s)]*\)?/g, '').trim().slice(0, 8000), page: location.pathname.slice(0, 300) }),
  }).catch(() => {})
}

export function watchErrors() {
  addEventListener('error', e => { if (e.error) sendError(e.error) })
  addEventListener('unhandledrejection', e => sendError(e.reason))
}
