import { Link } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { money, type Named } from '../../lib'
import { CancelForm, ChargeForm, left, VendorPayForm } from '../../parts/operations'
import { Card, Empty } from '../../ui'

export const tab: [string, string] = ['costs', 'Costs']
export const order = 25

export default function JobVendors({ record: job, data }: { record: any; data: { vendors: (Named & { phone: string | null; owed: number; paid: number; left: number })[]; charges: any[]; list: Named[] } }) {
  const [add, setAdd] = useState(false)
  const [pay, setPay] = useState<(typeof data.vendors)[number] | null>(null)
  const [cancel, setCancel] = useState<any>(null)
  return (
    <Card title="Vendors on this job" flush actions={<button className="btn" onClick={() => setAdd(true)}><Plus size={16} aria-hidden /> Add vendor</button>}>
      {data.vendors.length ? <ul className="divide-y divide-line">{data.vendors.map(v => (
        <li key={v.id} className="px-4 py-2.5"><div className="flex flex-wrap items-center justify-between gap-2"><span><Link className="link" href={`/vendors/${v.id}`}>{v.name}</Link><span className="block text-sm text-muted">Agreed {money(v.owed)}, paid {money(v.paid)}</span></span>
          <span className="flex items-center gap-3"><span className="num font-semibold">{v.left ? left(v.left) : 'Paid'}</span>{v.left > 0 && <button className="btn" onClick={() => setPay(v)}>Pay</button>}</span></div>
          <ul className="mt-1 text-sm">{data.charges.filter(c => c.vendor_id === v.id).map(c => <li key={c.id} className="flex flex-wrap justify-between gap-2"><span>{c.description}{c.bill_number && `, bill ${c.bill_number}`}</span><span className="flex gap-3"><span className="num">{money(c.amount_paise)}</span>{!c.job_vehicle_id && <button className="link" onClick={() => setCancel(c)}>Cancel</button>}</span></li>)}</ul></li>))}</ul>
        : <Empty title="No vendors">The hire of a truck comes here from Vehicle and crew. Add packing or labour contractors yourself.</Empty>}
      {add && <ChargeForm vendors={data.list} moveId={job.id} onClose={() => setAdd(false)} />}
      {pay && <VendorPayForm vendor={pay} moveId={job.id} left={pay.left} onClose={() => setPay(null)} />}
      {cancel && <CancelForm title={`Cancel ${money(cancel.amount_paise)}?`} url={`/vendor-charges/${cancel.id}/cancel`} text={`${cancel.description} from ${cancel.name} is no longer owed.`} onClose={() => setCancel(null)} />}
    </Card>
  )
}
