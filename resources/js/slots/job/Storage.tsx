import { Link, router, useForm } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { date, money, plain, today } from '../../lib'
import { PAY_LABEL, PAY_TONE } from '../../parts/tones'
import { Area, Badge, Card, Empty, Field, Input, Modal, Money } from '../../ui'

export const tab: [string, string] = ['delivery', 'Delivery']
export const order = 75

function GoodsForm({ job, goods, locations, onClose }: { job: any; goods?: any; locations: string[]; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ location: goods?.location ?? locations[0] ?? '', packages: goods?.packages ?? (job.packing_items.reduce((a: number, p: any) => a + p.qty, 0) || ''), started_on: goods?.started_on ?? today(), first_bill_on: goods?.first_bill_on ?? today(), ends_on: goods?.ends_on ?? '', monthly_paise: goods?.monthly_paise ?? 0, notes: goods?.notes ?? '' })
  const o = { preserveScroll: true, onSuccess: onClose }
  const text = (k: string) => ({ value: f.data[k], onChange: (e: any) => f.setData(k, e.target.value) })
  return (
    <Modal title={goods ? 'Change storage' : 'Put goods in storage'} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => (goods ? f.put(`/stored-goods/${goods.id}`, o) : f.post(`/jobs/${job.id}/stored-goods`, o))}>Save storage</button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Location" className="sm:col-span-2" hint="Warehouse, room and rack" error={f.errors.location}><Input list="locations" maxLength={120} {...text('location')} /></Field><datalist id="locations">{locations.map(l => <option key={l} value={l} />)}</datalist>
        {!goods && <><Field label="Packages" error={f.errors.packages}><Input inputMode="numeric" {...text('packages')} /></Field><Field label="In storage from" error={f.errors.started_on}><Input type="date" value={f.data.started_on} onChange={e => f.setData((d: any) => ({ ...d, started_on: e.target.value, first_bill_on: d.first_bill_on === d.started_on ? e.target.value : d.first_bill_on }))} /></Field></>}
        <Field label="Charge each month (₹, before tax)" error={f.errors.monthly_paise} hint={goods && 'A change counts from the next bill.'}><Money value={f.data.monthly_paise} onChange={v => f.setData('monthly_paise', v)} /></Field>
        {!goods && <Field label="First bill on" error={f.errors.first_bill_on} hint="Then every month on this day"><Input type="date" min={f.data.started_on} {...text('first_bill_on')} /></Field>}
        <Field label="Planned end, if known" error={f.errors.ends_on}><Input type="date" min={f.data.started_on} {...text('ends_on')} /></Field>
        <Field label="Notes" className="sm:col-span-2" error={f.errors.notes}><Area rows={2} {...text('notes')} /></Field>
      </div>
    </Modal>
  )
}

function Release({ goods, onClose }: { goods: any; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ packages: goods.packages_left, released_on: today(), released_to: '', note: '', monthly_paise: goods.monthly_paise })
  const part = Number(f.data.packages) < goods.packages_left
  const text = (k: string) => ({ value: f.data[k], onChange: (e: any) => f.setData(k, e.target.value) })
  return (
    <Modal title="Release goods" onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post(`/stored-goods/${goods.id}/release`, { preserveScroll: true, onSuccess: onClose })}>{part ? 'Release part' : 'Release all'}</button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Packages" error={f.errors.packages} hint={`${goods.packages_left} in storage now`}><Input data-focus inputMode="numeric" {...text('packages')} /></Field><Field label="Date" error={f.errors.released_on}><Input type="date" min={goods.started_on} max={today()} {...text('released_on')} /></Field>
        <Field label="Taken by" className="sm:col-span-2" error={f.errors.released_to}><Input maxLength={120} {...text('released_to')} /></Field>
        {part ? <Field label="New charge each month (₹)" error={f.errors.monthly_paise} hint="Counts from the next bill"><Money value={f.data.monthly_paise} onChange={v => f.setData('monthly_paise', v)} /></Field> : <p className="text-muted sm:col-span-2">Monthly bills stop. A month that has started is billed in full; change the draft invoice if you agreed something else.</p>}
        <Field label="Note" className="sm:col-span-2" error={f.errors.note}><Input maxLength={300} {...text('note')} /></Field>
      </div>
    </Modal>
  )
}

export default function Storage({ record, data }: { record: any; data: { goods: any[]; locations: string[] } }) {
  const [open, setOpen] = useState<['new' | 'edit' | 'release', any?] | null>(null)
  const close = () => setOpen(null)
  return (
    <Card title="Storage" flush actions={record.status !== 'cancelled' && <button className="btn" onClick={() => setOpen(['new'])}><Plus size={16} aria-hidden /> Put in storage</button>}>
      {data.goods.length ? <ul className="divide-y divide-line">{data.goods.map(g => <li key={g.id} className="p-4">
        <div className="flex flex-wrap items-start justify-between gap-2"><div><p className="flex flex-wrap gap-2 font-semibold">{g.location} <Badge tone={g.status === 'active' ? 'info' : 'plain'}>{g.status === 'active' ? `${g.packages_left} of ${g.packages} packages` : 'Released'}</Badge></p>
          <p className="text-sm text-muted">From {date(g.started_on)}{g.ended_on ? ` to ${date(g.ended_on)}` : g.ends_on ? `, planned until ${date(g.ends_on)}` : ''}. {money(g.monthly_paise)} a month.{g.next_bill_on && g.monthly_paise > 0 && ` A draft invoice is made on ${date(g.next_bill_on)}.`}</p>{g.notes && <p className="mt-1">{g.notes}</p>}</div>
          {g.status === 'active' && <div className="flex gap-2"><button className="btn" onClick={() => setOpen(['edit', g])}>Change</button><button className="btn" onClick={() => setOpen(['release', g])}>Release</button></div>}</div>
        {g.releases.length > 0 && <ul className="mt-2 text-sm">{g.releases.map((r: any) => <li key={r.id}>{date(r.released_on)}: {r.packages} packages taken by {r.released_to}{r.note && `. ${r.note}`}</li>)}</ul>}
        {g.bills.length > 0 && <ul className="mt-2 divide-y divide-line rounded-lg border border-line">{g.bills.map((b: any) => <li key={b.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2"><span>{date(b.period_from)} to {date(b.period_to)}</span><span className="flex items-center gap-2"><span className="num">{money(b.amount_paise)}</span>{b.invoice_id ? <><Badge tone={PAY_TONE[b.pay_status]}>{PAY_LABEL[b.pay_status]}</Badge><Link className="link" href={`/invoices/${b.invoice_id}`}>{b.number ?? 'Open draft'}</Link></> : <><span className="text-muted">Draft deleted</span><button className="btn" onClick={() => router.post(`/storage-bills/${b.id}/again`)}>Make again</button></>}</span></li>)}</ul>}
      </li>)}</ul> : <Empty title="No goods in storage" />}
      {open?.[0] === 'new' && <GoodsForm job={record} locations={data.locations} onClose={close} />}
      {open?.[0] === 'edit' && <GoodsForm job={record} goods={open[1]} locations={data.locations} onClose={close} />}
      {open?.[0] === 'release' && <Release goods={open[1]} onClose={close} />}
    </Card>
  )
}
