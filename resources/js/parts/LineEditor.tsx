import { Trash2 } from 'lucide-react'
import { Link } from '@inertiajs/react'
import { money, preview, useShared, type Line, type TaxRule } from '../lib'
import { Field, Input, Money, Note, Select } from '../ui'

export const blankLine = (rule: number | null): Line => ({ description: '', qty: 1, unit: null, rate_paise: 0, tax_rule_id: rule })

/** Staff must pick the tax rule themselves, unless the company has only one: a silent default could under-charge GST. */
export const defaultRule = (rules: TaxRule[]) => (rules.length === 1 ? rules[0].id : null)

/** Priced lines with a tax rule each, plus totals. Shared by quotations and invoices. */
export default function LineEditor({ lines, rules, discount, state, home, errors, locked, saved, onLines, onDiscount }: {
  lines: Line[]; rules: TaxRule[]; discount: number; state: string; home?: string | null; errors: Record<string, any>; locked?: boolean; saved?: any; onLines: (l: Line[]) => void; onDiscount: (n: number) => void
}) {
  const { company, user } = useShared()
  const change = (n: number, p: Partial<Line>) => onLines(lines.map((l, i) => (i === n ? { ...l, ...p } : l)))
  const from = home ?? company.state
  const same = from === state
  const live = preview(lines, rules, discount, same)
  const t = locked && saved ? { subtotal: saved.subtotal_paise, discount: saved.discount_paise, tax: saved.cgst_paise + saved.sgst_paise + saved.igst_paise, round: saved.round_off_paise, total: saved.total_paise } : live
  const unconfirmed = lines.some(l => rules.find(r => r.id === l.tax_rule_id && !r.confirmed))
  const chosen = lines.find(l => l.tax_rule_id)?.tax_rule_id
  const lineError = Object.entries(errors).find(([k]) => k.startsWith('lines'))?.[1]
  const row = (label: string, value: string, strong?: boolean) => <div className={strong ? 'flex justify-between border-t border-line pt-2 text-lg font-bold' : 'flex justify-between'}><dt>{label}</dt><dd className="num">{value}</dd></div>
  return (
    <div>
      {lineError && <Note tone="bad" className="mb-3">{lineError}</Note>}
      {!from && <Note tone="warn" className="mb-3">Add your company state in Settings, so CGST, SGST and IGST are worked out correctly.</Note>}
      <ul className="space-y-3">
        {lines.map((l, n) => (
          <li key={n} className="grid grid-cols-12 items-end gap-2 border-b border-line pb-3">
            <Field label="Description" className="col-span-12 lg:col-span-4"><Input disabled={locked} value={l.description} onChange={e => change(n, { description: e.target.value })} /></Field>
            <Field label="Qty" className="col-span-3 lg:col-span-1"><Input disabled={locked} inputMode="decimal" className="num text-right" value={l.qty} onChange={e => change(n, { qty: e.target.value })} /></Field>
            <Field label="Rate (₹)" className="col-span-4 lg:col-span-2"><Money disabled={locked} value={l.rate_paise} onChange={v => change(n, { rate_paise: v })} /></Field>
            <Field label="Tax" className="col-span-5 lg:col-span-3">{locked ? <Input disabled value={l.tax_mode === 'forward' ? `${l.tax_rate}%` : l.tax_mode === 'reverse' ? 'Reverse charge' : 'Exempt'} /> : <Select value={l.tax_rule_id ?? ''} onChange={e => change(n, { tax_rule_id: +e.target.value || null })}><option value="">Choose</option>{rules.map(r => <option key={r.id} value={r.id}>{r.name}</option>)}</Select>}</Field>
            <p className="num col-span-10 self-center text-right font-semibold lg:col-span-1 lg:pt-6">{money(Math.round((parseFloat(String(l.qty)) || 0) * l.rate_paise))}</p>
            {!locked && <button type="button" className="btn-icon col-span-2 justify-self-end lg:col-span-1" aria-label={`Remove line ${n + 1}`} onClick={() => onLines(lines.filter((_, i) => i !== n))}><Trash2 size={18} /></button>}
          </li>))}
      </ul>
      {!locked && <div className="mt-3 flex flex-wrap gap-2"><button type="button" className="btn" onClick={() => onLines([...lines, blankLine(lines.at(-1)?.tax_rule_id ?? defaultRule(rules))])}>Add line</button>
        {chosen && lines.some(l => !l.tax_rule_id) && <button type="button" className="btn h-auto! whitespace-normal!" onClick={() => onLines(lines.map(l => (l.tax_rule_id ? l : { ...l, tax_rule_id: chosen })))}>Use the tax "{rules.find(r => r.id === chosen)?.name}" on the other lines too</button>}</div>}
      {unconfirmed && !locked && <Note tone="warn" className="mt-3">A tax rule used here is not confirmed. You can prepare this document, but an invoice cannot be issued until an admin confirms the rule with your accountant. {user.admin && <Link className="font-semibold underline" href="/settings?tab=tax">Open tax rules</Link>}</Note>}
      <dl className="mt-4 ml-auto max-w-xs space-y-1.5">
        {row('Subtotal', money(t.subtotal))}
        <div className="flex items-center justify-between gap-4"><dt>Discount (₹)</dt><dd>{locked ? <span className="num">{money(t.discount)}</span> : <Money aria-label="Discount in rupees" className="mt-0! w-32!" value={discount} onChange={onDiscount} />}</dd></div>
        {row(same ? 'CGST + SGST' : 'IGST', money(t.tax))}
        {t.round !== 0 && row('Round off', money(t.round))}
        {row('Total', money(t.total), true)}
      </dl>
    </div>
  )
}
