import { Plus, Trash2 } from 'lucide-react'
import { useRef } from 'react'
import { money } from '../lib'
import { Area, Field, Input, Money, Note, Select, type Tone } from '../ui'

export const CLAIM: Record<string, [string, Tone]> = { new: ['New', 'bad'], checking: ['Being checked', 'warn'], approved: ['Approved, to pay', 'info'], settled: ['Paid', 'good'], rejected: ['Rejected', 'plain'] }
export const SOURCE: Record<string, string> = { crew: 'Crew', customer: 'Customer', staff: 'Staff' }
export const PROBLEM: Record<string, string> = { damaged: 'Damaged', missing: 'Missing', other: 'Other problem' }
export interface ClaimItem { name: string; problem: string; note: string | null; paise: number }
export const emptyItem = (): ClaimItem => ({ name: '', problem: 'damaged', note: '', paise: 0 })

/** The items of a claim, for a new claim and for changing one. f is an Inertia form with items and details. */
export function ClaimFields({ f }: { f: any }) {
  const items: ClaimItem[] = f.data.items
  const change = (n: number, p: Partial<ClaimItem>) => f.setData('items', items.map((i, k) => (k === n ? { ...i, ...p } : i)))
  return (
    <div className="space-y-4">
      {f.hasErrors && <Note tone="bad">{Object.values(f.errors)[0] as string}</Note>}
      {items.map((i, n) => (
        <fieldset key={n} className="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-[1fr_10rem_8rem_auto]"><legend className="sr-only">Item {n + 1}</legend>
          <Field label="Item"><Input value={i.name} maxLength={160} onChange={e => change(n, { name: e.target.value })} /></Field>
          <Field label="Problem"><Select value={i.problem} onChange={e => change(n, { problem: e.target.value })}>{Object.entries(PROBLEM).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
          <Field label="Asked (₹)"><Money value={i.paise} onChange={paise => change(n, { paise })} /></Field>
          <button type="button" className="btn-icon self-end" aria-label={`Remove item ${n + 1}`} disabled={items.length === 1} onClick={() => f.setData('items', items.filter((_, k) => k !== n))}><Trash2 size={17} /></button>
          <Field label="Note" className="sm:col-span-4"><Input value={i.note ?? ''} maxLength={300} onChange={e => change(n, { note: e.target.value })} /></Field>
        </fieldset>
      ))}
      <div className="flex flex-wrap items-center justify-between gap-2"><button type="button" className="btn" onClick={() => f.setData('items', [...items, emptyItem()])}><Plus size={16} aria-hidden /> Add item</button><span>Asked in total: <strong className="num">{money(items.reduce((a, i) => a + i.paise, 0))}</strong></span></div>
      <Field label="Details"><Area value={f.data.details} onChange={e => f.setData('details', e.target.value)} /></Field>
    </div>
  )
}

/** Opens the photo picker and sends the photos at once. */
export function PhotoButton({ onPick, busy, label = 'Add photos', children }: { onPick: (files: File[]) => void; busy?: boolean; label?: string; children?: React.ReactNode }) {
  const ref = useRef<HTMLInputElement>(null)
  return <><input ref={ref} type="file" hidden multiple accept="image/jpeg,image/png,image/webp" onChange={e => { const files = [...(e.target.files ?? [])]; e.target.value = ''; if (files.length) onPick(files) }} />
    <button type="button" className="btn" disabled={busy} onClick={() => ref.current!.click()}>{children}{busy ? 'Sending…' : label}</button></>
}
