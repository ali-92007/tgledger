// Thin client for public/api.php. Auth = Telegram initData, signed by Telegram and verified by the server.
const BASE = import.meta.env.VITE_API_BASE || '../api.php'

export class ApiError extends Error {
  constructor(message, status) {
    super(message)
    this.status = status
  }
}

function authHeaders() {
  const initData = window.Telegram?.WebApp?.initData
  if (initData) return { 'X-Init-Data': initData }
  // Browser-only development: set VITE_DEV_AUTH="<API_DEV_TOKEN>:<telegramUserId>" (server needs API_DEV_TOKEN too).
  const dev = import.meta.env.VITE_DEV_AUTH
  return dev ? { 'X-Dev-Auth': dev } : {}
}

async function call(method, path, { body, query } = {}) {
  const url = new URL(BASE + path, window.location.href)
  for (const [k, v] of Object.entries(query || {})) {
    if (v !== undefined && v !== null && v !== '') url.searchParams.set(k, String(v))
  }
  const headers = { Accept: 'application/json', ...authHeaders() }
  if (body !== undefined) headers['Content-Type'] = 'application/json'

  let res
  try {
    res = await fetch(url, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) })
  } catch {
    throw new ApiError('اتصال به سرور برقرار نشد. اینترنت را بررسی کن.', 0)
  }
  let data = null
  try {
    data = await res.json()
  } catch {
    /* non-JSON error page */
  }
  if (!res.ok) throw new ApiError(data?.error || 'خطای ناشناخته از سرور.', res.status)
  return data
}

export const api = {
  get: (path, query) => call('GET', path, { query }),
  post: (path, body = {}) => call('POST', path, { body }),
}
