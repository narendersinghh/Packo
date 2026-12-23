import { Link, useForm } from '@inertiajs/react'
import { FileText, Plus } from 'lucide-react'
import { useState } from 'react'
import { date } from '../../lib'
import { FormModal } from '../../parts/operations'
import { Badge, Card, Field, Input, Select } from '../../ui'

export const tab: [string, string] = ['goods', 'Goods and papers']
export const order = 40

export function ConditionDetails({ url, method = 'post', report, onClose }: { url: string; method?: 'post' | 'put'; report?: any; onClose: () => void }) {
  const f = useForm<Record<string, any>>({ kind: report?.kind ?? 'car', model: report?.model ?? '', reg_number: report?.reg_number ?? '', colour: report?.colour ?? '' })
  return (
    <FormModal title={report ? 'Car or bike details' : 'New condition report'} label={report ? 'Save' : 'Start'} onClose={onClose} busy={f.processing} onSave={() => f[method](url, { onSuccess: onClose })}>
      <Field label="Kind" error={f.errors.kind}><Select value={f.data.kind} onChange={e => f.setData('kind', e.target.value)}><option value="car">Car</option><option value="bike">Bike or scooter</option></Select></Field>
      <Field label="Make and model" error={f.errors.model}><Input data-focus maxLength={80} value={f.data.model} onChange={e => f.setData('model', e.target.value)} /></Field>
      <Field label="Registration number" error={f.errors.reg_number}><Input value={f.data.reg_number} onChange={e => f.setData('reg_number', e.target.value.toUpperCase())} /></Field>
      <Field label="Colour" error={f.errors.colour}><Input maxLength={30} value={f.data.colour} onChange={e => f.setData('colour', e.target.value)} /></Field>
    </FormModal>
  )
}

export default function VehicleCondition({ record: job, data }: { record: any; data: { reports: any[]; expected: boolean } }) {
  const [add, setAdd] = useState(false)
  return (
    <Card title="Car or bike condition" flush actions={<button className="btn" onClick={() => setAdd(true)}><Plus size={16} aria-hidden /> New report</button>}>
      {data.reports.length ? <ul className="divide-y divide-line">{data.reports.map(r => (
        <li key={r.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5"><span><Link className="link" href={`/condition/${r.id}`}>{r.model} {r.reg_number}</Link><span className="block text-sm text-muted">{r.pickup_at ? `Pickup ${date(r.pickup_at)}` : 'Pickup not filled in'}, {r.delivery_at ? `delivery ${date(r.delivery_at)}` : 'delivery not filled in'}</span></span>
          <span className="flex items-center gap-2">{r.worse > 0 && <Badge tone="bad">New damage</Badge>}<a className="btn" href={`/condition/${r.id}/pdf`} target="_blank" rel="noopener"><FileText size={16} aria-hidden /> PDF</a></span></li>))}</ul>
        : <p className="px-4 pb-4 text-muted">{data.expected ? 'This is a vehicle move. Write down its condition with the customer before loading.' : 'If a car or bike goes along, write down its condition at pickup and at delivery.'}</p>}
      {add && <ConditionDetails url={`/jobs/${job.id}/condition`} onClose={() => setAdd(false)} />}
    </Card>
  )
}
