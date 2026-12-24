import { Head, Link, router, useForm } from '@inertiajs/react'
import { FileText, Plus, Trash2 } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { cx, date, money, plain, today, useShared } from '../../lib'
import { PaymentForm } from '../../parts/forms'
import { PAY_TONE } from '../../parts/tones'
import { useUnsaved } from '../../parts/unsaved'
import { jobSlots, Panels } from '../../slots'
import { Area, Badge, Card, Confirm, Empty, Field, Input, Modal, Money, Note, Page, Select, Tabs } from '../../ui'

const TABS: [string, string][] = [['plan', 'Plan and crew'], ['goods', 'Goods and papers'], ['delivery', 'Delivery'], ['costs', 'Costs']]
const FLOW = ['booked', 'packing', 'loaded', 'in_transit', 'delivered', 'closed']

function LrForm({ job, lr, defaults, onClose }: { job: any; lr?: any; defaults: any; onClose: () => void }) {
  const text = ['consignor_name', 'consignor_phone', 'consignor_address', 'consignor_gstin', 'consignee_name', 'consignee_phone', 'consignee_address', 'consignee_gstin', 'origin', 'destination', 'vehicle_number', 'driver_name', 'driver_phone', 'goods_description', 'tax_payer_gstin', 'invoice_number', 'eway_bill', 'demurrage', 'remarks']
  const base = lr ?? { ...defaults, vehicle_number: job.vehicle_number, driver_name: job.driver_name, driver_phone: job.driver_phone, goods_description: 'Used household goods', tax_payer_gstin: defaults.company_gstin, packages: job.packing_items.reduce((a: number, p: any) => a + p.qty, 0) || '' }
  const f = useForm<Record<string, any>>({ ...Object.fromEntries(text.map(k => [k, base[k] ?? ''])), issue_date: lr?.issue_date ?? today(), packages: base.packages ?? '', gross_weight_kg: lr?.gross_weight_kg ?? '', freight_terms: lr?.freight_terms ?? 'paid', freight_paise: lr?.freight_paise ?? 0, declared_value_paise: lr?.declared_value_paise ?? 0, risk: lr?.risk ?? 'owner', tax_payable_by: lr?.tax_payable_by ?? 'transporter' })
  const box = (k: string, label: string, p: any = {}) => <Field label={label} className={p.wide ? 'sm:col-span-2' : undefined} hint={p.hint} error={f.errors[k]}><Input type={p.type} inputMode={p.mode} value={f.data[k]} onChange={e => f.setData(k, p.upper ? e.target.value.toUpperCase() : e.target.value)} /></Field>
  const pick = (k: string, label: string, o: [string, string][]) => <Field label={label} error={f.errors[k]}><Select value={f.data[k]} onChange={e => f.setData(k, e.target.value)}>{o.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</Select></Field>
  const o = { preserveScroll: true, onSuccess: onClose }
  return (
    <Modal wide title={lr ? `LR ${lr.number}` : 'New LR (bilty)'} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => (lr ? f.put(`/lrs/${lr.id}`, o) : f.post(`/jobs/${job.id}/lrs`, o))}>Save LR</button></>}>
      <div className="space-y-5">
        {f.hasErrors && <Note tone="bad">{Object.values(f.errors)[0] as string}</Note>}
        <fieldset className="grid gap-3 sm:grid-cols-2"><legend className="mb-2 font-semibold">Sender (consignor)</legend>{box('consignor_name', 'Name')}{box('consignor_phone', 'Phone')}{box('consignor_address', 'Address', { wide: true })}{box('consignor_gstin', 'GSTIN, if any', { upper: true })}</fieldset>
        <fieldset className="grid gap-3 sm:grid-cols-2"><legend className="mb-2 font-semibold">Receiver (consignee)</legend>{box('consignee_name', 'Name')}{box('consignee_phone', 'Phone')}{box('consignee_address', 'Address', { wide: true })}{box('consignee_gstin', 'GSTIN, if any', { upper: true })}</fieldset>
        <fieldset className="grid gap-3 sm:grid-cols-3"><legend className="mb-2 font-semibold">Journey and goods</legend>{box('issue_date', 'Date', { type: 'date' })}{box('origin', 'From')}{box('destination', 'To')}{box('vehicle_number', 'Vehicle number', { upper: true })}{box('driver_name', 'Driver')}{box('driver_phone', 'Driver phone')}{box('packages', 'Packages', { mode: 'numeric' })}{box('gross_weight_kg', 'Gross weight (kg)', { mode: 'decimal' })}{box('goods_description', 'Goods')}</fieldset>
        <fieldset className="grid gap-3 sm:grid-cols-3"><legend className="mb-2 font-semibold">Freight, risk and tax</legend>{pick('freight_terms', 'Freight', [['paid', 'Paid'], ['to_pay', 'To pay at delivery'], ['billed', 'To be billed']])}<Field label="Freight amount (₹)" error={f.errors.freight_paise}><Money value={f.data.freight_paise} onChange={v => f.setData('freight_paise', v)} /></Field><Field label="Declared value (₹)" error={f.errors.declared_value_paise}><Money value={f.data.declared_value_paise} onChange={v => f.setData('declared_value_paise', v)} /></Field>
          {pick('risk', 'Goods carried at', [['owner', "Owner's risk"], ['carrier', "Carrier's risk"]])}{pick('tax_payable_by', 'GST payable by', [['transporter', 'Transporter (you)'], ['consignor', 'Sender'], ['consignee', 'Receiver'], ['exempt', 'Exempt service']])}{box('tax_payer_gstin', 'GSTIN of who pays tax', { upper: true })}{box('invoice_number', 'Invoice number')}{box('eway_bill', 'E-way bill number')}{box('demurrage', 'Demurrage')}{box('remarks', 'Remarks')}</fieldset>
      </div>
    </Modal>
  )
}

function Packing({ job, surveyItems }: { job: any; surveyItems: { room: string; name: string; qty: number }[] }) {
  const [items, setItems] = useState<any[]>(job.packing_items)
  const [dirty, setDirty] = useState(false)
  const [error, setError] = useState('')
  useUnsaved(dirty, 'Leave without saving the packing list?')
  const put = (x: any[]) => { setItems(x); setDirty(true) }
  const change = (n: number, p: any) => put(items.map((i, k) => (k === n ? { ...i, ...p } : i)))
  const save = () => router.put(`/jobs/${job.id}/packing`, { items }, { preserveScroll: true, onSuccess: p => { setItems((p.props as any).job.packing_items); setDirty(false); setError('') }, onError: e => setError(Object.values(e)[0]) })
  return (
    <Card title="Packing list" actions={<div className="flex flex-wrap gap-2">{!items.length && surveyItems.length > 0 && <button className="btn" onClick={() => put(surveyItems.map(s => ({ contents: `${s.name} (${s.room})`, qty: s.qty, material: '', condition: '', loaded: false, delivered: false })))}>Copy from survey</button>}{job.packing_items.length > 0 && <a className="btn" href={`/jobs/${job.id}/packing/pdf`} target="_blank" rel="noopener"><FileText size={16} aria-hidden /> PDF</a>}<button className="btn" onClick={() => put([...items, { contents: '', qty: 1, material: '', condition: '', loaded: false, delivered: false }])}><Plus size={16} aria-hidden /> Add package</button></div>}>
      {error && <Note tone="bad" className="mb-3">{error}</Note>}
      {items.length ? <div className="overflow-x-auto"><table className="w-full min-w-170"><thead><tr className="border-b border-line"><th className="th px-1! w-8">No.</th><th className="th min-w-56 px-1!">Contents</th><th className="th px-1! w-18">Qty</th><th className="th px-1! w-36">Packing</th><th className="th px-1! w-40">Condition</th><th className="th px-1!">Loaded</th><th className="th px-1!">Delivered</th><th /></tr></thead>
        <tbody>{items.map((i, n) => <tr key={n}><td className="num px-1 text-muted">{n + 1}</td>{(['contents', 'qty', 'material', 'condition'] as const).map(k => <td key={k} className="p-1"><Input aria-label={`${plain(k)}, package ${n + 1}`} className="mt-0! px-2!" inputMode={k === 'qty' ? 'numeric' : undefined} value={i[k] ?? ''} onChange={e => change(n, { [k]: e.target.value })} /></td>)}{(['loaded', 'delivered'] as const).map(k => <td key={k} className="p-1 text-center"><input type="checkbox" className="size-5 accent-brand" aria-label={`${plain(k)}, package ${n + 1}`} checked={!!i[k]} onChange={e => change(n, { [k]: e.target.checked })} /></td>)}<td><button className="btn-icon" aria-label={`Remove package ${n + 1}`} onClick={() => put(items.filter((_, k) => k !== n))}><Trash2 size={17} /></button></td></tr>)}</tbody></table></div> : <Empty title="No packages listed yet" />}
      {dirty && <div className="mt-3 flex items-center justify-end gap-3"><span className="text-sm text-muted">Not saved yet</span><button className="btn-primary" onClick={save}>Save packing list</button></div>}
    </Card>
  )
}

export default function Show({ job, lead, surveyItems, invoices, received, unallocated, lrDefaults, extras }: any) {
  const { user } = useShared()
  const f = useForm({ packing_date: job.packing_date ?? '', loading_date: job.loading_date ?? '', delivery_date: job.delivery_date ?? '', vehicle_number: job.vehicle_number ?? '', driver_name: job.driver_name ?? '', driver_phone: job.driver_phone ?? '', crew: job.crew ?? '', instructions: job.instructions ?? '' })
  const [lr, setLr] = useState<any>(null)
  const [open, setOpen] = useState<'pay' | 'cancel' | null>(null)
  const [ask, setAsk] = useState<string | null>(null)
  const [tab, setTab] = useState(() => { const t = new URLSearchParams(location.search).get('tab'); return TABS.some(x => x[0] === t) ? t! : 'plan' })
  const pick = (t: string) => { setTab(t); history.replaceState(history.state, '', `/jobs/${job.id}?tab=${t}`) }
  // Hidden, not removed, so that a half-filled form in another tab is not lost.
  const part = (k: string, children?: ReactNode) => <div key={k} hidden={k !== tab} className="space-y-4">{children}<Panels slots={jobSlots.filter(x => x.tab?.[0] === k)} extras={extras} record={job} /></div>
  const at = FLOW.indexOf(job.status)
  const next = at < 0 ? undefined : FLOW[at + 1]
  const setStatus = (status: string) => router.post(`/jobs/${job.id}/status`, { status }, { preserveScroll: true })
  // Steps that tell the customer something, or undo what happened, are not done by one wrong tap.
  const over = (s: string) => FLOW.indexOf(s) >= 4
  const step = (s: string) => ((over(s) && !over(job.status)) || FLOW.indexOf(s) < at ? setAsk(s) : setStatus(s))
  // What is assigned under Vehicle and crew is shown here, not typed.
  const plan = extras.Assignment ?? { vehicles: [], crew: [] }
  const fixed = (k: string) => (k === 'vehicle_number' ? plan.vehicles.length > 0 : k.startsWith('driver_') ? plan.vehicles.some((v: any) => v.driver_name) : k === 'crew' && plan.crew.length > 0)
  const box = (k: keyof typeof f.data, label: string, type = 'text') => <Field label={label} error={f.errors[k]}><Input type={type} disabled={fixed(k)} value={fixed(k) ? job[k] ?? '' : f.data[k]} onChange={e => f.setData(k, k === 'vehicle_number' ? e.target.value.toUpperCase() : e.target.value)} /></Field>
  return (
    <Page back={{ href: '/jobs', label: 'Jobs' }} title={`Job ${job.number}`} note={<><Link className="link" href={`/leads/${lead.id}`}>{lead.name}</Link>, {lead.phone}</>} actions={<>
      {user.manage && !['closed', 'cancelled'].includes(job.status) && <button className="btn" onClick={() => setOpen('cancel')}>Cancel job</button>}{next && <button className="btn-primary" onClick={() => step(next)}>Mark as {plain(next).toLowerCase()}</button>}</>}>
      <Head title={`Job ${job.number}`} />
      {job.status === 'cancelled' ? <Note tone="bad" className="mb-4">This job is cancelled. {user.manage && <button className="font-semibold underline" onClick={() => setAsk('booked')}>Open it again</button>}</Note> : <ol className="mb-4 flex gap-1 overflow-x-auto" aria-label="Progress">{FLOW.map((s, i) => <li key={s} className="flex-1"><button aria-current={i === at ? 'step' : undefined} onClick={() => i !== at && step(s)} className={cx('min-h-10 w-full rounded-lg px-3 text-sm font-semibold whitespace-nowrap', i <= at ? 'bg-brand text-brand-ink' : 'border border-line bg-surface hover:bg-soft')}>{plain(s)}</button></li>)}</ol>}
      <div className="grid items-start gap-4 xl:grid-cols-[1fr_20rem]">
        <div className="min-w-0 space-y-4">
          <Tabs label="Sections" value={tab} onChange={pick} items={TABS.filter(([k]) => k !== 'costs' || jobSlots.some(x => x.tab?.[0] === k && extras[x.name] != null))} />
          {part('plan',
          <Card title="Plan"><div className="mb-4 grid gap-3 sm:grid-cols-2"><p><span className="block text-sm text-muted">From</span>{lead.from || 'Not known'}</p><p><span className="block text-sm text-muted">To</span>{lead.to || 'Not known'}</p></div>
            <form className="grid gap-3 sm:grid-cols-3" onSubmit={e => { e.preventDefault(); f.put(`/jobs/${job.id}`, { preserveScroll: true, onSuccess: () => f.setDefaults() }) }}>{box('packing_date', 'Packing date', 'date')}{box('loading_date', 'Loading date', 'date')}{box('delivery_date', 'Delivery date', 'date')}{box('vehicle_number', 'Vehicle number')}{box('driver_name', 'Driver')}{box('driver_phone', 'Driver phone', 'tel')}
              <Field label="Crew" className="sm:col-span-3" error={f.errors.crew}><Input disabled={fixed('crew')} value={fixed('crew') ? job.crew ?? '' : f.data.crew} onChange={e => f.setData('crew', e.target.value)} /></Field><Field label="Instructions" className="sm:col-span-3"><Area rows={2} value={f.data.instructions} onChange={e => f.setData('instructions', e.target.value)} /></Field><div className="flex justify-end sm:col-span-3"><button className="btn-primary" disabled={!f.isDirty || f.processing}>Save plan</button></div></form></Card>)}
          {part('goods', <>
          <Card title="LR (bilty)" actions={<button className="btn" onClick={() => setLr({})}><Plus size={16} aria-hidden /> New LR</button>} flush>{job.lrs.length ? <ul className="divide-y divide-line">{job.lrs.map((l: any) => <li key={l.id} className="flex items-center justify-between gap-3 px-4 py-2.5"><button className="text-left" onClick={() => setLr(l)}><span className="link">{l.number}</span><span className="block text-sm text-muted">{date(l.issue_date)}, {l.vehicle_number}, {l.packages} packages, {l.gross_weight_kg} kg</span></button><a className="btn" href={`/lrs/${l.id}/pdf`} target="_blank" rel="noopener"><FileText size={16} aria-hidden /> PDF</a></li>)}</ul> : <Empty title="No LR yet">Make it when the vehicle, packages and weight are known.</Empty>}</Card>
          <Packing key={job.packing_items.length} job={job} surveyItems={surveyItems} />
          </>)}
          {part('delivery')}
          {part('costs')}
        </div>
        <aside className="space-y-4 max-xl:grid max-xl:items-start max-xl:gap-4 max-xl:space-y-0 md:max-xl:grid-cols-2">
          <Card title="Money"><dl className="space-y-1.5"><div className="flex justify-between"><dt>Quoted</dt><dd className="num">{job.quotation ? <Link className="link" href={`/quotations/${job.quotation.id}`}>{money(job.quotation.total_paise)}</Link> : 'No quotation'}</dd></div>{job.quotation?.advance_paise > 0 && <div className="flex justify-between"><dt>Advance asked</dt><dd className="num">{money(job.quotation.advance_paise)}</dd></div>}<div className="flex justify-between font-semibold"><dt>Received</dt><dd className="num">{money(received)}</dd></div></dl>
            <div className="mt-4 grid gap-2"><button className="btn" onClick={() => setOpen('pay')}>Record advance</button><button className="btn" onClick={() => router.post(`/leads/${lead.id}/invoices`)}>Make invoice</button></div></Card>
          {invoices.length > 0 && <Card title="Invoices" flush><ul className="divide-y divide-line">{invoices.map((i: any) => <li key={i.id}><Link className="flex justify-between gap-2 px-4 py-2.5 hover:bg-soft" href={`/invoices/${i.id}`}><span className="link">{i.number ?? 'Draft'}</span><span className="text-right"><span className="num">{money(i.total_paise)}</span><span className="block"><Badge tone={PAY_TONE[i.pay_status]}>{plain(i.pay_status)}</Badge></span></span></Link></li>)}</ul></Card>}
          <Panels slots={jobSlots.filter(x => !x.tab)} extras={extras} record={job} />
        </aside>
      </div>
      {lr && <LrForm job={job} lr={lr.id ? lr : undefined} defaults={lrDefaults} onClose={() => setLr(null)} />}
      {open === 'pay' && <PaymentForm leadId={lead.id} unallocated={unallocated} onClose={() => setOpen(null)} />}
      {ask && <Confirm bad={false} title={over(ask) ? `Mark as ${plain(ask).toLowerCase()}?` : job.status === 'cancelled' ? 'Open this job again?' : `Set this job back to ${plain(ask).toLowerCase()}?`}
        text={over(ask) ? `The lead counts as finished, the vehicle and crew become free, and automatic messages about the delivery go to the customer.${extras.Delivery?.proof ? '' : ' There is no signed delivery proof yet.'}` : job.status === 'cancelled' ? 'It starts at Booked. Check the vehicle and crew, because they may be on another job by now.' : 'Only to correct a mistake. The customer sees this on the tracking page.'}
        action={over(ask) ? `Mark as ${plain(ask).toLowerCase()}` : job.status === 'cancelled' ? 'Open again' : 'Set back'} onClose={() => setAsk(null)} onYes={() => { setAsk(null); setStatus(ask) }} />}
      {open === 'cancel' && <Confirm title="Cancel this job?" text="The vehicle and crew become free. Hire amounts, vendors and material of this job stay as they are, so correct them if they are not needed. The lead stays as it is: move it to Lost if the customer is not coming back." action="Cancel job" onClose={() => setOpen(null)} onYes={() => { setOpen(null); setStatus('cancelled') }} />}
    </Page>
  )
}
