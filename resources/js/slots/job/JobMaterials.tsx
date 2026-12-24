import { Link, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { money, today, useShared } from '../../lib'
import { firstError, FormModal, onceKey } from '../../parts/operations'
import { Badge, Card, Empty, Field, Input, Note } from '../../ui'

export const tab: [string, string] = ['goods', 'Goods and papers']
export const order = 30

interface Item { id: number; name: string; unit: string; stock_qty: number; used: number; low: boolean; cost?: number }

function MoveForm({ job, kind, items, onClose }: { job: any; kind: 'issue' | 'return'; items: Item[]; onClose: () => void }) {
  const { user } = useShared()
  const [qty, setQty] = useState<Record<number, string>>({})
  const f = useForm<Record<string, any>>({ kind, entry_date: today(), request_key: onceKey(), lines: [] })
  const save = () => { f.transform(d => ({ ...d, lines: Object.entries(qty).filter(([, q]) => +q > 0).map(([id, q]) => ({ item_id: +id, qty: +q })) })); f.post(`/jobs/${job.id}/materials`, { preserveScroll: true, onSuccess: onClose }) }
  return (
    <FormModal title={kind === 'issue' ? 'Take material for this job' : 'Bring material back'} label={kind === 'issue' ? 'Take' : 'Bring back'} onClose={onClose} busy={f.processing || !items.length} error={firstError(f.errors)} onSave={save}>
      {!items.length && <Note className="sm:col-span-2">The store is empty. {user.manage ? <>Write down what you bought under <Link className="font-semibold underline" href="/materials">Packing material</Link> first.</> : 'A manager has to write down what was bought first.'}</Note>}
      <Field label="Date" className="sm:col-span-2"><Input type="date" max={today()} value={f.data.entry_date} onChange={e => f.setData('entry_date', e.target.value)} /></Field>
      <ul className="divide-y divide-line sm:col-span-2">{items.map(i => <li key={i.id} className="flex items-center justify-between gap-3 py-1.5"><span>{i.name}<span className="block text-sm text-muted">{kind === 'issue' ? `${i.stock_qty} ${i.unit} in the store` : `${i.used} ${i.unit} with this job`}</span></span><Input aria-label={`Quantity of ${i.name}`} inputMode="decimal" className="num mt-0! w-24! text-right" value={qty[i.id] ?? ''} onChange={e => setQty({ ...qty, [i.id]: e.target.value.replace(/[^\d.]/g, '') })} /></li>)}</ul>
    </FormModal>
  )
}

export default function JobMaterials({ record: job, data }: { record: any; data: { items: Item[] } }) {
  const [open, setOpen] = useState<'issue' | 'return' | null>(null)
  const used = data.items.filter(i => i.used > 0)
  const cost = used.reduce((a, i) => a + (i.cost ?? 0), 0)
  return (
    <Card title={<>Packing material {cost > 0 && <span className="num text-sm font-normal text-muted">{money(cost)}</span>}</>} flush actions={<div className="flex flex-wrap gap-2">{used.length > 0 && <button className="btn" onClick={() => setOpen('return')}>Bring back</button>}<button className="btn" onClick={() => setOpen('issue')}>Take from store</button></div>}>
      {used.length ? <ul className="divide-y divide-line">{used.map(i => <li key={i.id} className="flex justify-between gap-3 px-4 py-2"><span>{i.name} {i.low && <Badge tone="warn">Low in store</Badge>}</span><span className="num">{i.used} {i.unit}{i.cost != null && <span className="text-muted">, {money(i.cost)}</span>}</span></li>)}</ul> : <Empty title="Nothing taken from the store" />}
      {open && <MoveForm job={job} kind={open} items={open === 'issue' ? data.items.filter(i => i.stock_qty > 0) : used} onClose={() => setOpen(null)} />}
    </Card>
  )
}
