const PERSIAN = '۰۱۲۳۴۵۶۷۸۹'
const faDigits = (s) => String(s).replace(/\d/g, (d) => PERSIAN[d])
// Own formatter: identical output on every device (Intl 'fa-IR' differs between ICU builds).
const group = (n) => faDigits(String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, '٬'))
const nf = { format: (n) => group(n) }
const nf1 = { format: (n) => faDigits((Math.round(n * 10) / 10).toString()).replace('.', '٫') }

/** 2000000 → "۲٬۰۰۰٬۰۰۰" (sign dropped: direction is shown in words/colour) */
export const fmt = (n) => nf.format(Math.abs(Math.round(n || 0)))
export const num = (n) => faDigits(Math.round(n || 0))

/** 1500000 → "۱٫۵ میلیون" for tight spaces */
export function compact(n) {
  const a = Math.abs(n || 0)
  if (a >= 1e9) return `${nf1.format(a / 1e9)} میلیارد`
  if (a >= 1e6) return `${nf1.format(a / 1e6)} میلیون`
  if (a >= 1e4) return `${nf1.format(a / 1e3)} هزار`
  return nf.format(a)
}

const FA = '۰۱۲۳۴۵۶۷۸۹'
const AR = '٠١٢٣٤٥٦٧٨٩'
export function toLatin(s) {
  return String(s ?? '')
    .replace(/[۰-۹]/g, (d) => FA.indexOf(d))
    .replace(/[٠-٩]/g, (d) => AR.indexOf(d))
    .replace(/[٬,،]/g, '')
    .replace(/[٫/]/g, '.')
}

/** "۲٫۵" / "2,5" / "2.5" → 2.5 (NaN when not a number) */
export function parseNumber(s) {
  const t = toLatin(s).trim()
  return /^\d*\.?\d+$/.test(t) || /^\d+\.?$/.test(t) ? Number(t) : NaN
}

export const tone = (b) => (b > 0 ? 'credit' : b < 0 ? 'debt' : 'zero')

/** Ledger-owner words for a balance (b > 0 ⇒ the person owes me). */
export const ownerWord = (b) => (b > 0 ? 'طلب' : b < 0 ? 'بدهی' : 'تسویه')
/** Friend's perspective on the same number. */
export const friendWord = (b) => (b > 0 ? 'بدهی' : b < 0 ? 'طلب' : 'تسویه')
export const friendTone = (b) => tone(-b)

export function ownerSentence(name, b) {
  if (b > 0) return `${name} ${fmt(b)} تومان به تو بدهکار است`
  if (b < 0) return `تو ${fmt(b)} تومان به ${name} بدهکاری`
  return `حساب ${name} تسویه است`
}

export function friendSentence(owner, b) {
  if (b > 0) return `تو ${fmt(b)} تومان به ${owner} بدهکاری`
  if (b < 0) return `${owner} ${fmt(b)} تومان به تو بدهکار است`
  return `حساب شما با ${owner} تسویه است`
}

export const initial = (name) => (String(name || '؟').trim()[0] || '؟').toUpperCase()
