import { Head, Link, router } from '@inertiajs/react'
import { useState } from 'react'
import { cx, date, MODES, money, telLink, type Paged } from '../../lib'
import { CancelForm, ChargeForm, left, VendorForm, VendorPayForm } from '../../parts/operations'
import { Badge, Card, Confirm, Empty, Page, Pager, Table } from '../../ui'

const KIND: Record<string, string> = { charge: 'Cost', payment: 'Payment', trip: 'Paid on a trip' }

export default function Vendor({ vendor: v, kinds, totals, jobs, entries, vehicles }: { vendor: any; kinds: Record<string, string>; totals: { owed: number; paid: number; left: number }; jobs: any[]; entries: Paged<any>; vehicles: any[] }) {
  const [open, setOpen] = useState<'edit' | 'charge' | 'pay' | 'delete' | null>(null)
  const [cancel, setCancel] = useState<any>(null)
  const [bank, setBank] = useState(false)
  const named = jobs.filter(j => j.id)
  const detail = (label: string, value: any) => value && <div><dt className="text-sm text-muted">{label}</dt><dd className="break-words">{value}</dd></div>
  const filled = [['Account name', v.bank.holder], ['Account number', v.bank.account], ['IFSC', v.bank.ifsc], ['Bank', v.bank.bank], ['UPI ID', v.bank.upi]].filter(x => x[1])
  return (
    <Page back={{ href: '/vendors', label: 'Vendors' }} title={v.name} note={<span className="flex flex-wrap gap-2">{kinds[v.kind]}{!v.active && <Badge>Switched off</Badge>}</span>} actions={<><button className="btn" onClick={() => setOpen('delete')}>Delete</button><button className="btn" onClick={() => setOpen('edit')}>Edit</button><button className="btn" onClick={() => setOpen('charge')}>Add cost</button><button className="btn-primary" onClick={() => setOpen('pay')}>Record payment</button></>}>
      <Head title={v.name} />
      <div className="mb-4 grid grid-cols-2 gap-3 max-sm:[&>:last-child]:col-span-2 sm:grid-cols-3">{([['Owed in all', money(totals.owed)], ['Paid', money(totals.paid)], ['Still to pay', left(totals.left)]] as const).map(([l, x]) => <div key={l} className="card p-4"><p className="text-sm text-muted">{l}</p><p className="num mt-1 text-xl font-bold">{x}</p></div>)}</div>
      <div className="grid items-start gap-4 lg:grid-cols-[1fr_20rem]">
        <div className="min-w-0 space-y-4">
          <Card title="By job" flush>{jobs.length ? <Table head={<><th className="th">Job</th><th className="th text-right">Owed</th><th className="th text-right">Paid</th><th className="th text-right">Still to pay</th></>}>{jobs.map(j => <tr key={j.id ?? 0}><td className="td whitespace-nowrap">{j.id ? <Link className="link" href={`/jobs/${j.id}`}>{j.number}</Link> : 'No single job'}</td><td className="td num text-right">{money(j.owed)}</td><td className="td num text-right">{money(j.paid)}</td><td className="td num text-right font-semibold">{left(j.left)}</td></tr>)}</Table> : <Empty title="No work yet" />}</Card>
          <Card title="All entries" flush>{entries.data.length ? <ul className="divide-y divide-line">{entries.data.map(e => <li key={`${e.kind}${e.id}`} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-4 py-2.5"><span className="min-w-0"><span className="font-medium">{KIND[e.kind]}</span>{e.text && `, ${e.text}`}<span className="block text-sm text-muted">{[date(e.day), e.number && `job ${e.number}`, e.mode && MODES[e.mode], e.reference, e.voided_at && `cancelled: ${e.void_reason}`].filter(Boolean).join(', ')}</span></span>
            <span className="ml-auto flex items-center gap-3"><span className={cx('num font-semibold', e.voided_at ? 'text-muted line-through' : e.kind !== 'charge' && 'text-good')}>{e.kind !== 'charge' && '-'}{money(e.amount_paise)}</span>{!e.voided_at && !e.linked && <button className="link text-sm" onClick={() => setCancel(e)}>Cancel</button>}</span></li>)}</ul> : <Empty title="Nothing yet" />}<Pager of={entries} filters={{}} /></Card>
        </div>
        <aside className="space-y-4">
          <Card title="Contact"><dl className="space-y-2">{detail('Person', v.contact_name)}{detail('Phone', v.phone && <a className="link num" href={telLink(v.phone)}>{v.phone}</a>)}{detail('Email', v.email)}{detail('Address', v.address)}{detail('GSTIN', v.gstin)}{detail('Notes', v.notes)}</dl></Card>
          <Card title="Bank details" actions={filled.length > 0 && <button className="link text-sm" aria-expanded={bank} onClick={() => setBank(!bank)}>{bank ? 'Hide' : 'Show'}</button>}>{!filled.length ? <p className="text-muted">Not filled in</p> : bank ? <dl className="space-y-2">{filled.map(([l, x]) => <div key={l}><dt className="text-sm text-muted">{l}</dt><dd className="num break-all">{x}</dd></div>)}</dl> : <p className="text-muted">Saved, encrypted</p>}</Card>
          {vehicles.length > 0 && <Card title="Vehicles"><ul>{vehicles.map(x => <li key={x.id}>{x.number} <span className="text-muted">{x.type}</span></li>)}</ul></Card>}
        </aside>
      </div>
      {open === 'edit' && <VendorForm vendor={v} kinds={kinds} onClose={() => setOpen(null)} />}
      {open === 'charge' && <ChargeForm vendor={v} jobs={named} onClose={() => setOpen(null)} />}
      {open === 'pay' && <VendorPayForm vendor={v} left={totals.left} jobs={named.filter(j => j.left > 0)} onClose={() => setOpen(null)} />}
      {open === 'delete' && <Confirm title={`Delete ${v.name}?`} text="This only works for a vendor without vehicles, bills or payments. Otherwise switch it off under Edit." action="Delete vendor" onClose={() => setOpen(null)} onYes={() => router.delete(`/vendors/${v.id}`, { onFinish: () => setOpen(null) })} />}
      {cancel && <CancelForm title={`Cancel ${money(cancel.amount_paise)}?`} url={`/vendor-${cancel.kind === 'charge' ? 'charges' : 'payments'}/${cancel.id}/cancel`} text="The entry stays in the list as cancelled and does not count any more." onClose={() => setCancel(null)} />}
    </Page>
  )
}
