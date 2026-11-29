// Telegram WebApp helpers that degrade gracefully when opened in a normal browser.
export let tg = window.Telegram?.WebApp || null

/** Re-read window.Telegram after the async helper script finished (live binding for importers). */
export function refreshTelegram() {
  tg = window.Telegram?.WebApp || null
}

/** Signed launch data: from the helper when available, otherwise from the URL hash captured in index.html. */
export function initData() {
  return tg?.initData || window.__tgInitData || ''
}

export function initTelegram() {
  if (!tg) return
  tg.ready()
  tg.expand()
  try {
    tg.disableVerticalSwipes?.()
  } catch {
    /* older clients */
  }
}

export function currentScheme() {
  if (tg?.colorScheme) return tg.colorScheme
  return window.matchMedia?.('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'
}

/** Match Telegram's chrome to our palette (needs hex values). */
export function paintChrome(bg) {
  try {
    tg?.setHeaderColor?.(bg)
    tg?.setBackgroundColor?.(bg)
    tg?.setBottomBarColor?.(bg)
  } catch {
    /* ignore */
  }
}

export const haptic = {
  ok: () => tg?.HapticFeedback?.notificationOccurred?.('success'),
  err: () => tg?.HapticFeedback?.notificationOccurred?.('error'),
  tap: () => tg?.HapticFeedback?.impactOccurred?.('light'),
}

export function confirmDialog(message) {
  return new Promise((resolve) => {
    if (tg?.showConfirm) tg.showConfirm(message, (ok) => resolve(!!ok))
    else resolve(window.confirm(message))
  })
}

export function copyText(text) {
  if (navigator.clipboard?.writeText) return navigator.clipboard.writeText(text)
  const ta = document.createElement('textarea')
  ta.value = text
  document.body.appendChild(ta)
  ta.select()
  document.execCommand('copy')
  ta.remove()
  return Promise.resolve()
}

export function shareLink(url, text) {
  const link = `https://t.me/share/url?url=${encodeURIComponent(url)}&text=${encodeURIComponent(text)}`
  if (tg?.openTelegramLink) tg.openTelegramLink(link)
  else window.open(link, '_blank')
}
