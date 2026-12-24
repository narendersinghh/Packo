import { Head, Link, router, useForm } from '@inertiajs/react'
import { FileText, Link2, MessageSquareText, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { date, plain, telLink, useShared, waLink, when, type Line, type TaxRule, xsrf } from '../../lib'
import { BranchField, useHomeState } from '../../parts/Branch'
import LineEditor, { blankLine, defaultRule } from '../../parts/LineEditor'
import { QUOTE_TONE } from '../../parts/tones'
import { Area, Badge, Card, Confirm, Field, Input, Modal, Money, Note, Page, Select } from '../../ui'

interface RateCard { id: number; name: string; vehicles: { name: string; cft: number }[] }

function Calculator({ start, cards, onUse, onClose }: { start: Record<string, any>; cards: RateCard[]; onUse: (l: any[], cft: number) => void; onClose: () => void }) {
  const { user } = useShared()
  const [v, setV] = useState<Record<string, any>>({ km: '', cars: '', bikes: '', workers: '', days: '1', trips: '1', card_id: cards[0]?.id ?? '', vehicle: '', ...start })
  const [msg, setMsg] = useState('')
  const [found, setFound] = useState<{ lines: any[]; missing: string[] } | null>(null)
  const card = cards.find(c => c.id === +v.card_id)
  const truck = v.vehicle === '' ? undefined : card?.vehicles[+v.vehicle]
  const set = (p: Record<string, any>) => { setFound(null); setMsg(''); setV({ ...v, ...p }) }
  const box = (k: string, label: string, hint?: string) => <Field label={label} hint={hint}><Input inputMode="decimal" value={v[k]} onChange={e => set({ [k]: e.target.value.replace(/[^\d.]/g, '') })} /></Field>
  const run = async () => {
    const { card_id, vehicle, ...n } = v
    const r = await fetch('/quotations/calculate', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() }, body: JSON.stringify({ ...Object.fromEntries(Object.entries(n).map(([k, x]) => [k, +x || 0])), days: +v.days || 1, trips: +v.trips || 1, card_id: card_id || null, vehicle: vehicle === '' ? null : +vehicle }) }).catch(() => null)
    const got = r?.ok ? await r.json() : null
    if (!r || r.status === 419 || r.status === 401) setMsg('Packo did not answer. Check your internet connection, or load the page again.')
    else if (!got) setMsg('Check the numbers and try again.')
    else if (!got.lines.length) setMsg('There are no rates for this yet. An admin can enter them in Settings, Rates.')
    else if (got.missing.length) setFound(got)
    else onUse(got.lines, +v.cft || 0)
  }
  return (
    <Modal title="Work out the price" onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" onClick={() => (found ? onUse(found.lines, +v.cft || 0) : run())}>{found ? 'Use these lines' : 'Fill in lines'}</button></>}>
      {msg && <Note tone="warn" className="mb-3">{msg} {user.admin && msg.includes('Settings') && <Link className="font-semibold underline" href="/rate-cards">Open rate cards</Link>}</Note>}
      {found && <Note tone="warn" className="mb-3">Your rates have no price for: {found.missing.join(', ')}. If you charge for this, add a line yourself.</Note>}
      {truck && truck.cft > 0 && +v.cft > truck.cft * (+v.trips || 1) && <Note tone="warn" className="mb-3">{truck.name} holds {truck.cft} CFT, which is less than this move needs. Choose a bigger vehicle or more trips.</Note>}
      <div className="grid grid-cols-2 gap-3">
        {cards.length > 1 && <Field label="Rate card" className="col-span-2"><Select value={v.card_id} onChange={e => set({ card_id: e.target.value, vehicle: '' })}>{cards.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></Field>}
        {box('cft', 'Volume (CFT)')}{box('km', 'Distance (km)')}
        {card && card.vehicles.length > 0 && <><Field label="Vehicle"><Select value={v.vehicle} onChange={e => set({ vehicle: e.target.value })}><option value="">No vehicle charge</option>{card.vehicles.map((x, i) => <option key={i} value={i}>{x.name}{x.cft > 0 && ` (${x.cft} CFT)`}</option>)}</Select></Field>{box('trips', 'Trips')}</>}
        {box('stair_floors', 'Floors by stairs', 'Both ends added, where there is no lift')}{box('declared_value', 'Declared value (₹)')}{box('workers', 'Workers')}{box('days', 'Days of work')}{box('cars', 'Cars')}{box('bikes', 'Bikes')}</div>
    </Modal>
  )
}

interface ByWhatsApp { to: string | null; chat: number | null; problem: string | null; free: boolean; template: string | null }

/** Sends the private link from the company's own number. Within 24 hours after the customer wrote it is a normal message; later WhatsApp allows only a template. */
function SendWhatsApp({ id, by, name, text, again, onClose }: { id: number; by: ByWhatsApp; name: string; text: string; again: boolean; onClose: () => void }) {
  const f = useForm({ body: text.replace(/:?\s*$/, ':') })
  const ready = !by.problem && (by.free || !!by.template)
  const send = () => { f.transform(d => (by.free ? d : { body: null as any })); f.post(`/quotations/${id}/whatsapp`, { preserveScroll: true, preserveState: true, onSuccess: onClose }) }
  const error = Object.values(f.errors)[0]
  return (
    <Modal title="Send on WhatsApp" onClose={onClose} footer={ready ? <><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing || (by.free && !f.data.body.trim())} onClick={send}>{f.processing ? 'Sending' : 'Send'}</button></> : <button className="btn" onClick={onClose}>Close</button>}>
      <div className="space-y-4">
        {error && <Note tone="bad"><span role="alert">{error}</span></Note>}
        {by.problem ? <Note tone="warn">{by.problem}</Note> : <p>To {name}{by.to && <>, <span className="num">{by.to}</span></>}</p>}
        {ready && by.free && <Field label="Message" hint="The private link is added at the end."><Area rows={5} maxLength={3000} value={f.data.body} onChange={e => f.setData('body', e.target.value)} /></Field>}
        {ready && !by.free && <div><p className="label">The customer sees</p><p className="mt-1 rounded-xl bg-accent-soft px-3 py-2 break-words whitespace-pre-line">{by.template}</p></div>}
        {ready && again && <p className="text-sm text-muted">This makes a new link. The one sent before stops working.</p>}
        {!ready && !by.problem && <><p>This customer has not written in the last 24 hours, so WhatsApp allows only an approved template. Packo needs one with the name <b>quotation_link</b>. Make it once in WhatsApp Manager at Meta, with this text:</p>
          <p className="rounded-xl bg-soft px-3 py-2 break-words">{'Hello {{1}}, your moving quotation {{2}} for {{3}} is ready. Read and accept it here: {{4}} Thank you.'}</p>
          <p>After Meta approves it, a manager gets it into Packo under Campaigns, Templates. Until then, use Customer link and send that yourself.</p></>}
      </div>
    </Modal>
  )
}

function Edit({ quotation: q, lead, taxRules, survey, stairFloors, cards, jobId, message, whatsapp }: { quotation: any; cards: RateCard[]; lead: any; taxRules: TaxRule[]; survey: any; stairFloors: number; jobId?: number; message?: string; whatsapp?: ByWhatsApp | null }) {
  const { lookups, flash } = useShared()
  const locked = !!q.id && q.status !== 'draft'
  const firstRule = defaultRule(taxRules)
  const f = useForm<Record<string, any>>({
    issue_date: q.issue_date, valid_until: q.valid_until, customer_name: q.customer_name ?? '', customer_phone: q.customer_phone ?? '', customer_email: q.customer_email ?? '', customer_address: q.customer_address ?? '', customer_gstin: q.customer_gstin ?? '',
    place_of_supply: q.place_of_supply, moving_from: q.moving_from ?? '', moving_to: q.moving_to ?? '', move_date: q.move_date ?? '', total_cft: q.total_cft ?? 0, survey_id: q.survey_id ?? null, branch_id: q.branch_id ?? null, discount_paise: q.discount_paise ?? 0, advance_paise: q.advance_paise ?? 0,
    terms: q.terms ?? '', notes: q.notes ?? '', lines: (q.lines.length ? q.lines.map((l: any) => ({ description: l.description, qty: l.qty, unit: l.unit, rate_paise: l.rate_paise, tax_rule_id: l.tax_rule_id, tax_mode: l.tax_mode, tax_rate: l.tax_rate })) : [blankLine(firstRule)]) as Line[],
  })
  const [open, setOpen] = useState<'calc' | 'delete' | 'accept' | 'whatsapp' | null>(null)
  const home = useHomeState(f.data.branch_id)
  const status = q.expired ? 'expired' : q.status
  const bind = (k: string) => ({ disabled: locked, value: f.data[k] ?? '', onChange: (e: any) => f.setData(k, e.target.value) })
  const save = () => (q.id ? f.put(`/quotations/${q.id}`, { preserveScroll: true }) : f.post(`/leads/${lead.id}/quotations`))
  const act = (a: string) => router.post(`/quotations/${q.id}/${a}`, {}, { preserveScroll: true })
  const live = ['draft', 'sent'].includes(q.status) && !q.expired
  return (
    <Page back={{ href: `/leads/${lead.id}?tab=quotes`, label: lead.name }} title={q.id ? `Quotation ${q.label}` : 'New quotation'} note={q.id && <span className="flex flex-wrap items-center gap-2"><Badge tone={QUOTE_TONE[status]}>{plain(status)}</Badge>{q.viewed_at && <span>Opened by the customer {when(q.viewed_at)}</span>}{q.decided_at && <span>{plain(q.status)} by {q.decided_by}, {when(q.decided_at)}</span>}</span>}
      actions={<>
        {q.id && <a className="btn" href={`/quotations/${q.id}/pdf`} target="_blank" rel="noopener"><FileText size={16} aria-hidden /> PDF</a>}
        {q.id && live && whatsapp && <button className="btn" disabled={f.isDirty && !locked} title={f.isDirty && !locked ? 'Save your changes first' : undefined} onClick={() => setOpen('whatsapp')}><MessageSquareText size={16} aria-hidden /> Send on WhatsApp</button>}
        {q.id && live && <button className="btn" disabled={f.isDirty && !locked} title={f.isDirty && !locked ? 'Save your changes first' : undefined} onClick={() => act('link')}><Link2 size={16} aria-hidden /> {q.has_link ? 'New customer link' : 'Customer link'}</button>}
        {q.id && live && <button className="btn" onClick={() => setOpen('accept')}>Customer accepted</button>}
        {q.status === 'sent' && <button className="btn" onClick={() => act('reject')}>Rejected</button>}
        {locked && q.status !== 'accepted' && <button className="btn-primary" onClick={() => act('revise')}>Make new version</button>}
        {jobId && <Link className="btn-primary" href={`/jobs/${jobId}`}>Open job</Link>}
        {q.status === 'draft' && <button className="btn-icon" aria-label="Delete draft" onClick={() => setOpen('delete')}><Trash2 size={18} /></button>}
        {!locked && <button className="btn-primary" disabled={f.processing} onClick={save}>Save</button>}</>}>
      <Head title={q.id ? `Quotation ${q.label}` : 'New quotation'} />
      {f.hasErrors && !Object.keys(f.errors)[0].startsWith('lines') && <Note tone="bad" className="mb-4">{Object.values(f.errors)[0] as string}</Note>}
      {q.has_link && live && message && <Note className="mb-4">{whatsapp && !whatsapp.problem && (whatsapp.free || whatsapp.template) ? <>The customer has a private link to this quotation. {whatsapp.chat && <><Link className="font-semibold underline" href={`/inbox/${whatsapp.chat}`}>See the WhatsApp chat</Link>.</>}</> : flash.link ? <><a className="font-semibold underline" href={waLink(q.customer_phone ?? lead.phone, message + flash.link)} target="_blank" rel="noopener">Open WhatsApp with the message and this link</a>.</> : <>After you copy the link, <a className="font-semibold underline" href={waLink(q.customer_phone ?? lead.phone, message)} target="_blank" rel="noopener">open WhatsApp with a ready message</a> and paste it.</>} Or <a className="font-semibold underline" href={telLink(q.customer_phone ?? lead.phone)}>call the customer</a>.</Note>}
      <div className="space-y-4">
        <Card title="Customer and move"><div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Field label="Name" error={f.errors.customer_name}><Input {...bind('customer_name')} /></Field><Field label="Phone" error={f.errors.customer_phone}><Input {...bind('customer_phone')} /></Field><Field label="Email" error={f.errors.customer_email}><Input type="email" {...bind('customer_email')} /></Field><Field label="GSTIN, if a business" error={f.errors.customer_gstin}><Input maxLength={15} {...bind('customer_gstin')} onChange={e => { const g = e.target.value.toUpperCase(); f.setData((d: any) => ({ ...d, customer_gstin: g, ...(g.length === 15 && lookups.states[g.slice(0, 2)] ? { place_of_supply: g.slice(0, 2) } : {}) })) }} /></Field>
          <Field label="Billing address" className="sm:col-span-2" error={f.errors.customer_address}><Input {...bind('customer_address')} /></Field>
          <Field label="Place of supply" className="sm:col-span-2" hint="Business: its GST state. Others: the state where goods are picked up." error={f.errors.place_of_supply}><Select {...bind('place_of_supply')}>{Object.entries(lookups.states).sort((a, b) => a[1].localeCompare(b[1])).map(([c, n]) => <option key={c} value={c}>{n}</option>)}</Select></Field>
          <Field label="Moving from" className="sm:col-span-2" error={f.errors.moving_from}><Input {...bind('moving_from')} /></Field><Field label="Moving to" className="sm:col-span-2" error={f.errors.moving_to}><Input {...bind('moving_to')} /></Field>
          <Field label="Moving date" error={f.errors.move_date}><Input type="date" {...bind('move_date')} /></Field><Field label="Volume (CFT)" error={f.errors.total_cft}><Input inputMode="decimal" {...bind('total_cft')} /></Field><Field label="Quotation date" error={f.errors.issue_date}><Input type="date" {...bind('issue_date')} /></Field><Field label="Valid until" error={f.errors.valid_until}><Input type="date" {...bind('valid_until')} /></Field>
          <BranchField disabled={locked} value={f.data.branch_id} error={f.errors.branch_id} hint={locked ? undefined : 'Its state decides the GST.'} onChange={v => f.setData('branch_id', v)} />
        </div></Card>
        <Card title="Price" actions={!locked && <button className="btn" onClick={() => setOpen('calc')}>Work out from rates</button>}>
          <LineEditor lines={f.data.lines} rules={taxRules} discount={f.data.discount_paise} state={f.data.place_of_supply} home={home} errors={f.errors} locked={locked} saved={q} onLines={l => f.setData('lines', l)} onDiscount={d => f.setData('discount_paise', d)} />
        </Card>
        <Card title="Advance, notes and terms"><div className="grid gap-3 sm:grid-cols-2"><Field label="Advance to confirm the booking (₹)" error={f.errors.advance_paise}><Money disabled={locked} value={f.data.advance_paise} onChange={v => f.setData('advance_paise', v)} /></Field><Field label="Notes for the customer" error={f.errors.notes}><Input {...bind('notes')} /></Field><Field label="Terms" className="sm:col-span-2" error={f.errors.terms}><Area rows={5} {...bind('terms')} /></Field></div></Card>
      </div>
      {open === 'calc' && <Calculator cards={cards} start={{ cft: survey?.total_cft ?? f.data.total_cft ?? '', stair_floors: stairFloors, declared_value: (survey?.declared ?? 0) / 100 }} onClose={() => setOpen(null)} onUse={(ls, cft) => { const keep = f.data.lines.filter((l: Line) => l.description.trim()); const rule = f.data.lines[0]?.tax_rule_id ?? firstRule; f.setData((d: any) => ({ ...d, lines: [...keep, ...ls.map(l => ({ ...l, tax_rule_id: rule }))], total_cft: +d.total_cft || cft })); setOpen(null) }} />}
      {open === 'whatsapp' && whatsapp && <SendWhatsApp id={q.id} by={whatsapp} name={lead.name} text={message ?? ''} again={q.has_link} onClose={() => setOpen(null)} />}
      {open === 'delete' && <Confirm title="Delete this draft?" text="The number is not used again." action="Delete draft" onClose={() => setOpen(null)} onYes={() => router.delete(`/quotations/${q.id}`)} />}
      {open === 'accept' && <Confirm bad={false} title="Has the customer accepted?" text={`This books the move${q.move_date ? ` for ${date(q.move_date)}` : ''} and starts a job. Use it when the customer agreed by phone or in person.`} action="Yes, accepted" onClose={() => setOpen(null)} onYes={() => { setOpen(null); act('accept') }} />}
    </Page>
  )
}

/** A new version or status starts from fresh saved data, never from what was typed before. */
export default function Quotation(p: Parameters<typeof Edit>[0]) {
  return <Edit key={`${p.quotation.id}-${p.quotation.status}`} {...p} />
}
