import { Link, router, usePage } from '@inertiajs/react'
import { ChevronLeft, ChevronRight, Star, X } from 'lucide-react'
import { useEffect, useId, useRef, useState, type ComponentProps, type ReactNode } from 'react'
import { clean, cx, type Paged } from './lib'

/** Fades the side of a sideways scrolling part where more is hidden, and brings the chosen item into view. The look is `.strip` in app.css. */
export function useStrip<T extends HTMLElement>() {
  const ref = useRef<T>(null)
  const seen = useRef<string | null>(null)
  useEffect(() => {
    const el = ref.current
    if (!el) return
    const mark = () => { el.dataset.more = [el.scrollLeft > 4 && 'left', el.scrollLeft + el.clientWidth < el.scrollWidth - 4 && 'right'].filter(Boolean).join(' ') }
    const on = el.querySelector<HTMLElement>('[aria-pressed=true],[aria-current]:not([aria-current=false])')
    if (on && on.textContent !== seen.current && !el.matches('.table-strip')) { seen.current = on.textContent; const a = on.getBoundingClientRect(), b = el.getBoundingClientRect(); if (a.left < b.left || a.right > b.right) el.scrollLeft += a.left - b.left - 40 }
    mark()
    const size = new ResizeObserver(mark)
    size.observe(el); if (el.firstElementChild) size.observe(el.firstElementChild)
    el.addEventListener('scroll', mark, { passive: true })
    return () => { size.disconnect(); el.removeEventListener('scroll', mark) }
  })
  return ref
}
/** A row of buttons or links that scrolls sideways when it does not fit. */
export function Strip({ as = 'nav', className, ...p }: ComponentProps<'nav'> & { as?: 'nav' | 'div' | 'ol' }) {
  const Tag = as as 'nav'
  return <Tag ref={useStrip<HTMLElement>()} className={cx('strip', className)} {...p} />
}

export function Page({ title, note, actions, back, narrow, children }: { narrow?: boolean; title: ReactNode; note?: ReactNode; actions?: ReactNode; back?: { href: string; label: string }; children: ReactNode }) {
  return (
    <div className={cx('mx-auto w-full px-4 py-5 sm:px-6', narrow ? 'max-w-3xl' : 'max-w-7xl')}>
      {back && <Link href={back.href} className="link back mb-1 inline-flex items-center gap-1 text-sm"><ChevronLeft size={16} aria-hidden /> {back.label}</Link>}
      <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0"><h1 className="text-2xl font-bold break-words">{title}</h1>{note && <div className="mt-0.5 text-muted">{note}</div>}</div>
        {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
      </div>
      {children}
    </div>
  )
}

export function Card({ title, actions, children, className, flush }: { title?: ReactNode; actions?: ReactNode; children: ReactNode; className?: string; flush?: boolean }) {
  return (
    <section className={cx('card min-w-0', className)}>
      {title && <div className="flex min-h-13 flex-wrap items-center justify-between gap-2 px-4 pt-2.5"><h2 className="font-semibold">{title}</h2>{actions}</div>}
      <div className={flush ? 'pt-1' : 'p-4 pt-3'}>{children}</div>
    </section>
  )
}

export function Field({ label, error, hint, className, children }: { label: ReactNode; error?: string; hint?: ReactNode; className?: string; children: ReactNode }) {
  return (
    <label className={cx('label', className)}>
      {label}{children}
      {error ? <span role="alert" className="mt-1 block text-sm font-normal text-bad">{error}</span> : hint && <span className="mt-1 block text-sm font-normal text-muted">{hint}</span>}
    </label>
  )
}
export const Input = (p: ComponentProps<'input'>) => <input {...p} className={cx('input', p.className)} />
export const Area = (p: ComponentProps<'textarea'>) => <textarea rows={3} {...p} className={cx('input', p.className)} />
export const Select = (p: ComponentProps<'select'>) => <select {...p} className={cx('input', p.className)} />
export function Check({ label, className, ...p }: ComponentProps<'input'> & { label: ReactNode }) {
  return <label className={cx('flex min-h-10 items-center gap-2', className)}><input type="checkbox" {...p} className="size-4.5 shrink-0 accent-brand" /> <span>{label}</span></label>
}
/** Rupee box that stores whole paise. */
export function Money({ value, onChange, ...p }: Omit<ComponentProps<'input'>, 'value' | 'onChange'> & { value: number; onChange: (paise: number) => void }) {
  const [text, setText] = useState(value ? String(value / 100) : '')
  const typed = Math.round((parseFloat(text) || 0) * 100)
  useEffect(() => { if (typed !== value) setText(value ? String(value / 100) : '') }, [value])
  return <Input inputMode="decimal" {...p} className={cx('num text-right', p.className)} value={text}
    onChange={e => { const t = e.target.value.replace(/[^\d.]/g, ''); setText(t); onChange(Math.round((parseFloat(t) || 0) * 100)) }} />
}

const TONES = { good: 'bg-good-soft text-good', bad: 'bg-bad-soft text-bad', warn: 'bg-warn-soft text-warn', info: 'bg-info-soft text-info', plain: 'bg-soft text-ink' }
export type Tone = keyof typeof TONES
export const Badge = ({ tone = 'plain', children }: { tone?: Tone; children: ReactNode }) => <span className={cx('inline-flex h-fit items-center self-center rounded-md px-2 py-0.5 text-sm font-medium whitespace-nowrap', TONES[tone])}>{children}</span>
export const Note = ({ tone = 'info', children, className }: { tone?: Tone; children: ReactNode; className?: string }) => <div className={cx('rounded-lg px-3.5 py-2.5', TONES[tone], className)}>{children}</div>
export const Dot = ({ color }: { color: string }) => <span aria-hidden className="inline-block size-2.5 shrink-0 rounded-full" style={{ background: color }} />

export function Empty({ title, children }: { title: string; children?: ReactNode }) {
  return <div className="px-4 py-12 text-center"><p className="font-semibold">{title}</p>{children && <div className="mx-auto mt-1 max-w-md text-muted">{children}</div>}</div>
}

export function Stars({ value, onChange }: { value: number; onChange?: (n: number) => void }) {
  return (
    <span className="inline-flex" role={onChange ? 'group' : 'img'} aria-label={`Rating ${value} of 5`}>
      {[1, 2, 3, 4, 5].map(n => {
        const icon = <Star size={18} aria-hidden className={n <= value ? 'fill-amber-400 text-amber-500' : 'text-line'} />
        return onChange ? <button key={n} type="button" aria-label={`${n} stars`} aria-pressed={n === value} className="p-2.5 sm:p-1" onClick={() => onChange(n === value ? 0 : n)}>{icon}</button> : <span key={n}>{icon}</span>
      })}
    </span>
  )
}

export function Modal({ title, onClose, children, wide, footer }: { title: string; onClose: () => void; children: ReactNode; wide?: boolean; footer?: ReactNode }) {
  const ref = useRef<HTMLDialogElement>(null)
  const id = useId()
  // Why the server refused, for example because the page was open for too long. The message at the bottom of the page is behind this box.
  const errors = usePage().props.errors as Record<string, string> | undefined
  const before = useRef(errors)
  const refused = errors !== before.current && errors?.action
  useEffect(() => { const d = ref.current!; d.showModal(); if (matchMedia('(pointer: fine)').matches) d.querySelector<HTMLElement>('[data-focus]')?.focus(); return () => d.close() }, [])
  return (
    <dialog ref={ref} aria-labelledby={id} onCancel={e => { e.preventDefault(); onClose() }}
      className={cx('m-auto max-h-[92dvh] w-[calc(100%-1.5rem)] flex-col overflow-hidden rounded-2xl border border-line bg-surface p-0 text-ink backdrop:bg-black/50 open:flex', wide ? 'max-w-3xl' : 'max-w-lg')}>
      <div className="flex shrink-0 items-center justify-between gap-3 border-b border-line py-2.5 pr-2.5 pl-5"><h2 id={id} className="text-lg font-bold">{title}</h2>
        <button type="button" className="btn-icon" aria-label="Close" onClick={onClose}><X size={20} /></button></div>
      <div className="min-h-0 overflow-y-auto p-5">{refused && <Note tone="bad" className="mb-4"><span role="alert">{refused}</span></Note>}{children}</div>
      {footer && <div className="flex shrink-0 flex-wrap justify-end gap-2 border-t border-line px-5 py-3">{footer}</div>}
    </dialog>
  )
}

export function Confirm({ title, text, action, onClose, onYes, bad = true, busy }: { title: string; text: ReactNode; action: string; onClose: () => void; onYes: () => void; bad?: boolean; busy?: boolean }) {
  return <Modal title={title} onClose={onClose} footer={<><button className="btn" onClick={onClose}>{bad ? 'Keep it' : 'Not yet'}</button><button className={bad ? 'btn-bad' : 'btn-primary'} disabled={busy} onClick={onYes}>{action}</button></>}>{text}</Modal>
}

export function Tabs({ items, value, onChange, label }: { items: [string, ReactNode][]; value: string; onChange: (v: string) => void; label: string }) {
  return (
    <div ref={useStrip<HTMLDivElement>()} role="group" aria-label={label} className="strip max-w-full gap-1 rounded-lg bg-soft p-1 sm:flex-wrap">
      {items.map(([k, l]) => <button key={k} type="button" aria-pressed={k === value} onClick={() => onChange(k)}
        className={cx('min-h-10 rounded-md px-3 py-1 text-sm font-semibold whitespace-nowrap sm:min-h-8', k === value ? 'bg-surface text-ink shadow-sm' : 'text-muted hover:text-ink')}>{l}</button>)}
    </div>
  )
}

/** Changes the address without a full reload; every filter goes through here. */
export const go = (filters: Record<string, any>, url = window.location.pathname) => router.get(url, clean(filters), { preserveState: true, preserveScroll: true, replace: true })

export function Pager<T>({ of, filters }: { of: Paged<T>; filters: Record<string, any> }) {
  if (!of.total) return null
  if (of.pages < 2) return <p className="px-4 py-3 text-sm text-muted">{of.total} in total</p>
  return (
    <nav aria-label="Pages" className="flex items-center justify-between gap-3 px-4 py-2.5 text-sm text-muted">
      <span>Page {of.page} of {of.pages}, {of.total.toLocaleString('en-IN')} in total</span>
      <span className="flex gap-1">
        <button className="btn-icon" aria-label="Previous page" disabled={of.page <= 1} onClick={() => go({ ...filters, page: of.page - 1 })}><ChevronLeft size={18} /></button>
        <button className="btn-icon" aria-label="Next page" disabled={of.page >= of.pages} onClick={() => go({ ...filters, page: of.page + 1 })}><ChevronRight size={18} /></button>
      </span>
    </nav>
  )
}

export function SearchBox({ value, onSearch, placeholder }: { value: string; onSearch: (v: string) => void; placeholder: string }) {
  const [text, setText] = useState(value)
  const first = useRef(true)
  const sent = useRef(value)
  const search = useRef(onSearch)
  search.current = onSearch
  useEffect(() => {
    if (first.current) { first.current = false; return }
    const t = setTimeout(() => { if (text !== sent.current) { sent.current = text; search.current(text) } }, 350)
    return () => clearTimeout(t)
  }, [text])
  // Changed from outside, for example with Clear or a saved filter. Not while the answer to our own search arrives.
  useEffect(() => { if (value !== sent.current) { sent.current = value; setText(value) } }, [value])
  return <Input type="search" aria-label={placeholder} placeholder={placeholder} value={text} onChange={e => setText(e.target.value)} className="mt-0! w-full sm:w-64" />
}

/** On small screens the first column stays in place while the others scroll sideways. */
export const Table = ({ head, children }: { head: ReactNode; children: ReactNode }) => (
  <div ref={useStrip<HTMLDivElement>()} className="table-strip relative overflow-x-auto"><table className="w-full"><thead><tr className="border-b border-line">{head}</tr></thead><tbody className="divide-y divide-line">{children}</tbody></table></div>
)

export function Bars({ rows, format = String }: { rows: { label: ReactNode; value: number; note?: ReactNode; color?: string }[]; format?: (n: number) => string }) {
  const max = Math.max(1, ...rows.map(r => r.value))
  return (
    <ul className="space-y-3">
      {rows.map((r, i) => (
        <li key={i}><div className="mb-1 flex justify-between gap-3 text-sm"><span className="min-w-0 truncate">{r.label}</span><span className="num shrink-0 font-semibold">{format(r.value)}{r.note && <span className="font-normal text-muted"> {r.note}</span>}</span></div>
          <div className="h-2 rounded-full bg-soft"><div className="h-2 rounded-full bg-brand" style={{ width: `${(r.value / max) * 100}%`, background: r.color }} /></div></li>
      ))}
    </ul>
  )
}
