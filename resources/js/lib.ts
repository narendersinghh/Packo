import { usePage } from '@inertiajs/react'

export interface Stage { id: number; name: string; color: string; kind: 'open' | 'booked' | 'won' | 'lost'; is_initial: boolean }
export interface Named { id: number; name: string }
export interface Person extends Named { role: string; active: boolean }
export interface Branch extends Named { state_code: string; active: boolean }
export interface Field { id: number; label: string; type: string; options: string[] | null; required: boolean; active?: boolean }
export interface Shared {
  user: { id: number; name: string; email: string; role: string; available: boolean; manage: boolean; admin: boolean }
  company: { name: string; state: string | null; theme: Theme }
  lookups: { stages: Stage[]; sources: Named[]; lostReasons: Named[]; fields: Field[]; users: Person[]; branches: Branch[]; taskTypes: string[]; states: Record<string, string> }
  dueTasks: number
  flash: { success?: string; error?: string; link?: string }
  errors: Record<string, string>
  [key: string]: unknown
}
export interface Paged<T> { data: T[]; page: number; pages: number; total: number }
export interface Lead {
  id: number; number: number; name: string; phone: string; alt_phone: string | null; email: string | null; company_name: string | null
  stage_id: number; source_id: number | null; owner_id: number | null; lost_reason_id: number | null; rating: number; value_paise: number; tags: string[] | null; do_not_call: boolean
  move_type: string; home_size: string | null; move_date: string | null; move_date_to: string | null; requirements: string | null; custom: Record<string, any> | null
  pickup_address: string | null; pickup_city: string | null; pickup_state: string | null; pickup_pincode: string | null; pickup_floor: number | null; pickup_lift: boolean | null; pickup_truck_access: boolean | null
  drop_address: string | null; drop_city: string | null; drop_state: string | null; drop_pincode: string | null; drop_floor: number | null; drop_lift: boolean | null; drop_truck_access: boolean | null
  next_follow_up_at: string | null; booked_at: string | null; created_at: string; lost_reason?: Named
}
export interface TaxRule { id: number; name: string; sac: string | null; rate: number; mode: 'forward' | 'reverse' | 'exempt'; confirmed: boolean }
export interface Line { description: string; qty: number | string; unit: string | null; rate_paise: number; tax_rule_id: number | null; amount_paise?: number; tax_mode?: string; tax_rate?: number; sac?: string | null }

export const useShared = () => usePage<Shared>().props

const ZONE = 'Asia/Kolkata'
const make = (o: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat('en-IN', { timeZone: ZONE, ...o })
const DAY = make({ day: 'numeric', month: 'short', year: 'numeric' })
const TIME = make({ hour: 'numeric', minute: '2-digit', hour12: true })
const SHORT = make({ day: 'numeric', month: 'short' })
const ISO = new Intl.DateTimeFormat('sv-SE', { timeZone: ZONE, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })

/** Dates without a time arrive as YYYY-MM-DD and must not shift with the time zone. */
const parse = (v: string) => new Date(v.length === 10 ? `${v}T12:00:00+05:30` : v)
export const date = (v?: string | null) => (v ? DAY.format(parse(v)) : '')
export const shortDate = (v?: string | null) => (v ? SHORT.format(parse(v)) : '')
export const time = (v?: string | null) => (v ? TIME.format(parse(v)) : '')
/** Value for date-time inputs, in Indian time. */
export const inputTime = (v?: string | Date | null) => (v ? ISO.format(typeof v === 'string' ? parse(v) : v).replace(' ', 'T') : '')
export const today = () => inputTime(new Date()).slice(0, 10)
export const plus = (days: number, clock = '11:00') => `${inputTime(new Date(Date.now() + days * 864e5)).slice(0, 10)}T${clock}`
export const when = (v?: string | null) => {
  if (!v) return ''
  const day = inputTime(v).slice(0, 10)
  if (day === today()) return `Today, ${time(v)}`
  if (day === plus(1).slice(0, 10)) return `Tomorrow, ${time(v)}`
  if (day === plus(-1).slice(0, 10)) return `Yesterday, ${time(v)}`
  return `${shortDate(v)}, ${time(v)}`
}
/** A date without a time is past only when that whole day is over. */
export const isPast = (v?: string | null) => !!v && (v.length === 10 ? v < today() : parse(v).getTime() < Date.now())

const RUPEES = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 2 })
export const money = (paise?: number | null) => {
  const n = (paise ?? 0) / 100
  return new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 }).format(n)
}
export const compact = (paise: number) => {
  const n = paise / 100
  if (n >= 1e7) return `₹${+(n / 1e7).toFixed(2)} Cr`
  if (n >= 1e5) return `₹${+(n / 1e5).toFixed(2)} L`
  return money(Math.round(n) * 100)
}
export const toPaise = (v: string | number) => Math.round((parseFloat(String(v)) || 0) * 100)
export const toRupees = (paise?: number | null) => (paise ? String(paise / 100) : '')
export const plain = (s?: string | null) => { const t = (s ?? '').replace(/_/g, ' '); return t.charAt(0).toUpperCase() + t.slice(1) }
export const minutes = (sec: number) => (sec >= 3600 ? `${Math.floor(sec / 3600)}h ${Math.round((sec % 3600) / 60)}m` : sec >= 60 ? `${Math.floor(sec / 60)}m ${sec % 60}s` : `${sec}s`)
export const cx = (...c: (string | false | null | undefined)[]) => c.filter(Boolean).join(' ')
export const telLink = (phone: string) => `tel:${phone.replace(/[^\d+]/g, '')}`
export const waLink = (phone: string, text = '') => {
  const d = phone.replace(/\D/g, '').replace(/^0+/, '')
  return `https://wa.me/${d.length === 10 ? `91${d}` : d}${text ? `?text=${encodeURIComponent(text)}` : ''}`
}
/** Remove empty filters before putting them in the address. */
export const clean = (o: Record<string, any>) => Object.fromEntries(Object.entries(o).filter(([, v]) => v !== '' && v != null))

export const HOME_SIZES = ['1 RK', '1 BHK', '2 BHK', '3 BHK', '4 BHK', 'Villa', 'Few items', 'Office']
export const PERIODS: [string, string][] = [['today', 'Today'], ['7d', 'Last 7 days'], ['30d', 'Last 30 days'], ['month', 'This month'], ['last_month', 'Last month'], ['year', 'Last 12 months']]
export const MODES: Record<string, string> = { cash: 'Cash', upi: 'UPI', bank: 'Bank transfer', card: 'Card', cheque: 'Cheque' }

/** Same rules as the server, for showing totals while typing. The server's figures are the ones saved. */
export function preview(lines: Line[], rules: TaxRule[], discount: number, sameState: boolean) {
  const amounts = lines.map(l => Math.round((parseFloat(String(l.qty)) || 0) * l.rate_paise))
  const subtotal = amounts.reduce((a, b) => a + b, 0)
  const off = Math.min(Math.max(0, discount), subtotal)
  let tax = 0
  let left = off
  lines.forEach((l, i) => {
    const rule = rules.find(r => r.id === l.tax_rule_id)
    const rate = (rule?.mode ?? l.tax_mode) === 'forward' ? (rule?.rate ?? l.tax_rate ?? 0) : 0
    // Whole paise for each line and the rest on the last one, or the tax here can differ from the saved one by a few paise.
    const share = Math.min(amounts[i], i === lines.length - 1 ? left : subtotal ? Math.floor((off * amounts[i]) / subtotal) : 0)
    left -= share
    const taxable = amounts[i] - share
    tax += sameState ? 2 * Math.round((taxable * rate) / 200) : Math.round((taxable * rate) / 100)
  })
  const total = Math.round((subtotal - off + tax) / 100) * 100
  return { subtotal, discount: off, tax, round: total - (subtotal - off + tax), total }
}

export interface Look { corners: string; look: string }
export interface Theme extends Look { logo: string | null }

/** Laravel's protection token, for requests that do not go through Inertia. */
export const xsrf = () => decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '')

/** How much of a stage colour can stay so that white letters on it are easy to read. Yellow needs far more black than blue. */
export const shade = (hex: string) => {
  const light = [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16) / 255)
  for (let keep = 82; keep > 20; keep -= 4) {
    const [r, g, b] = light.map(c => { const x = c * keep / 100; return x <= 0.04 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4 })
    if (1.05 / (0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05) >= 4.6) return keep
  }
  return 20
}
