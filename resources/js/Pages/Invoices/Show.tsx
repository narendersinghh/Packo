import { Head, Link, router, useForm } from '@inertiajs/react'
import { FileText, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { date, MODES, money, plain, useShared, waLink, type Line, type TaxRule } from '../../lib'
import { PaymentForm } from '../../parts/forms'
import { BranchField, useHomeState } from '../../parts/Branch'
import LineEditor, { blankLine, defaultRule } from '../../parts/LineEditor'
import { PAY_TONE } from '../../parts/tones'
import { Area, Badge, Card, Confirm, Empty, Field, Input, Note, Page, Select } from '../../ui'

function Show({ invoice: i, lead, taxRules, unallocated }: { invoice: any; lead: any; taxRules: TaxRule[]; unallocated: number }) {
  const { lookups, user, company } = useShared()
  const locked = i.status !== 'draft'
  const credit = i.type === 'credit_note'
  const f = useForm<Record<string, any>>({
    issue_date: i.issue_date, due_date: i.due_date ?? '', customer_name: i.customer_name, customer_phone: i.customer_phone ?? '', customer_email: i.customer_email ?? '', customer_address: i.customer_address ?? '', customer_gstin: i.customer_gstin ?? '', place_of_supply: i.place_of_supply, discount_paise: i.discount_paise, branch_id: i.branch_id ?? null, terms: i.terms ?? '', reason: i.reason ?? '',
    lines: (i.lines.length ? i.lines.map((l: any) => ({ description: l.description, qty: l.qty, unit: l.unit, rate_paise: l.rate_paise, tax_rule_id: l.tax_rule_id, tax_mode: l.tax_mode, tax_rate: l.tax_rate })) : [blankLine(defaultRule(taxRules))]) as Line[],
  })
  const [open, setOpen] = useState<'issue' | 'delete' | 'pay' | null>(null)
  const [error, setError] = useState('')
  const home = useHomeState(f.data.branch_id)
  const bind = (k: string) => ({ disabled: locked, value: f.data[k] ?? '', onChange: (e: any) => f.setData(k, e.target.value) })
  const name = credit ? 'Credit note' : 'Invoice'
  // Save first, so the issued document always matches what is on the screen.
  const issue = () => { setOpen(null); setError(''); f.put(`/invoices/${i.id}`, { preserveScroll: true, onSuccess: () => router.post(`/invoices/${i.id}/issue`, {}, { preserveScroll: true, onError: e => setError(Object.values(e)[0]) }) }) }
  return (
    <Page back={{ href: `/leads/${lead.id}?tab=billing`, label: lead.name }} title={i.number ? `${name} ${i.number}` : `${name} draft`} note={<span className="flex flex-wrap items-center gap-2"><Badge tone={PAY_TONE[i.pay_status]}>{i.pay_status === 'partial' ? 'Part paid' : plain(i.pay_status)}</Badge>{credit && i.original && <span>Against <Link className="link" href={`/invoices/${i.original.id}`}>{i.original.number}</Link></span>}{!credit && locked && i.balance_paise > 0 && <span>Balance {money(i.balance_paise)}</span>}</span>} actions={<>
      <a className="btn" href={`/invoices/${i.id}/pdf`} target="_blank" rel="noopener"><FileText size={16} aria-hidden /> PDF</a>
      {locked && !credit && i.balance_paise > 0 && <a className="btn" href={waLink(i.customer_phone ?? lead.phone, `Hello ${i.customer_name}, the balance on invoice ${i.number} from ${company.name} is ${money(i.balance_paise)}${i.due_date ? `, due on ${date(i.due_date)}` : ''}.`)} target="_blank" rel="noopener">Remind on WhatsApp</a>}
      {locked && !credit && user.manage && <button className="btn" onClick={() => router.post(`/invoices/${i.id}/credit`)}>Credit note</button>}
      {locked && !credit && i.balance_paise > 0 && unallocated > 0 && <button className="btn" onClick={() => router.post(`/invoices/${i.id}/advance`, {}, { preserveScroll: true, onError: e => setError(Object.values(e)[0]) })}>Use advance of {money(Math.min(unallocated, i.balance_paise))}</button>}
      {locked && !credit && i.balance_paise > 0 && <button className="btn-primary" onClick={() => setOpen('pay')}>Record payment</button>}
      {!locked && <><button className="btn-icon" aria-label="Delete draft" onClick={() => setOpen('delete')}><Trash2 size={18} /></button><button className="btn" disabled={f.processing} onClick={() => f.put(`/invoices/${i.id}`, { preserveScroll: true })}>Save draft</button><button className="btn-primary" disabled={f.processing} onClick={() => setOpen('issue')}>Issue</button></>}</>}>
      <Head title={i.number ?? `${name} draft`} />
      {(error || f.hasErrors) && <Note tone="bad" className="mb-4">{error || (Object.values(f.errors)[0] as string)}</Note>}
      <div className="space-y-4">
        <Card title="Customer"><div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Field label="Name" error={f.errors.customer_name}><Input {...bind('customer_name')} disabled={locked || credit} /></Field><Field label="Phone"><Input {...bind('customer_phone')} /></Field><Field label="GSTIN, if a business" error={f.errors.customer_gstin}><Input maxLength={15} {...bind('customer_gstin')} disabled={locked || credit} onChange={e => { const g = e.target.value.toUpperCase(); f.setData((d: any) => ({ ...d, customer_gstin: g, ...(g.length === 15 && lookups.states[g.slice(0, 2)] ? { place_of_supply: g.slice(0, 2) } : {}) })) }} /></Field>
          <Field label="Place of supply" error={f.errors.place_of_supply}><Select {...bind('place_of_supply')} disabled={locked || credit}>{Object.entries(lookups.states).sort((a, b) => a[1].localeCompare(b[1])).map(([c, n]) => <option key={c} value={c}>{n}</option>)}</Select></Field>
          <Field label="Billing address" className="sm:col-span-2" error={f.errors.customer_address}><Input {...bind('customer_address')} /></Field>
          <Field label="Date" hint={locked ? undefined : 'Set to the day you issue it'}><Input type="date" {...bind('issue_date')} disabled /></Field>{credit ? <Field label="Reason" error={f.errors.reason}><Input {...bind('reason')} /></Field> : <Field label="Due date" error={f.errors.due_date}><Input type="date" {...bind('due_date')} /></Field>}
          <BranchField disabled={locked || credit} value={f.data.branch_id} error={f.errors.branch_id} hint={locked ? undefined : 'Its address, GSTIN and state are used.'} onChange={v => f.setData('branch_id', v)} />
        </div></Card>
        <Card title={credit ? 'Amounts to credit' : 'Lines'}><LineEditor lines={f.data.lines} rules={taxRules} discount={f.data.discount_paise} state={f.data.place_of_supply} home={i.seller?.state_code ?? home} errors={f.errors} locked={locked} saved={i} onLines={l => f.setData('lines', l)} onDiscount={d => f.setData('discount_paise', d)} /></Card>
        {!credit && !locked && <Card title="Terms"><Area aria-label="Terms" rows={4} {...bind('terms')} className="mt-0!" /></Card>}
        {!credit && locked && <Card title="Payments and credits" flush>{i.allocations.length || i.credit_notes.length ? <ul className="divide-y divide-line">{i.allocations.map((a: any) => <li key={a.id} className="flex justify-between px-4 py-2.5"><span><a className="link" href={`/payments/${a.payment.id}/pdf`} target="_blank" rel="noopener">{a.payment.number}</a> <span className="text-muted">{date(a.payment.received_on)}, {MODES[a.payment.mode]}</span></span><span className="num">{money(a.amount_paise)}</span></li>)}{i.credit_notes.map((n: any) => <li key={`c${n.id}`} className="flex justify-between px-4 py-2.5"><Link className="link" href={`/invoices/${n.id}`}>{n.number ?? 'Credit note draft'}</Link><span className="num">{n.status === 'issued' ? money(n.total_paise) : 'Not issued'}</span></li>)}</ul> : <Empty title="No payment yet" />}</Card>}
      </div>
      {open === 'issue' && <Confirm bad={false} title={`Issue this ${name.toLowerCase()}?`} text={`It gets the next number and today's date. After that it cannot be changed or deleted.${!credit && unallocated > 0 ? ` The advance of ${money(unallocated)} is used on it.` : ''}`} action="Issue" onClose={() => setOpen(null)} onYes={issue} />}
      {open === 'delete' && <Confirm title="Delete this draft?" text="No invoice number is lost." action="Delete draft" onClose={() => setOpen(null)} onYes={() => router.delete(`/invoices/${i.id}`)} />}
      {open === 'pay' && <PaymentForm leadId={lead.id} invoice={i} onClose={() => setOpen(null)} />}
    </Page>
  )
}

/** Issuing, or opening the credit note, starts from fresh saved data, never from what was typed before. */
export default function Invoice(p: Parameters<typeof Show>[0]) {
  return <Show key={`${p.invoice.id}-${p.invoice.status}`} {...p} />
}
