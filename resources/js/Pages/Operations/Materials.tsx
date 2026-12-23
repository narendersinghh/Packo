import { Head, Link, router } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { money, type Named, type Paged } from '../../lib'
import { BuyForm, CountForm, ItemForm, type Material } from '../../parts/materials'
import { Badge, Card, Empty, go, Note, Page, Pager, SearchBox, Select, Table } from '../../ui'

export default function Materials({ items, filters, low, value, empty, vendors }: { items: Paged<Material>; filters: Record<string, any>; low: number; value: number; empty: boolean; vendors: Named[] }) {
  const [add, setAdd] = useState(false)
  const [buy, setBuy] = useState<Material | null>(null)
  const [count, setCount] = useState<Material | null>(null)
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  return (
    <Page title="Packing material" note={`Stock worth ${money(value)}. Take it for a job on the job's own page.`} actions={<button className="btn-primary" onClick={() => setAdd(true)}><Plus size={17} aria-hidden /> Add item</button>}>
      <Head title="Packing material" />
      {low > 0 && filters.show !== 'low' && <Note tone="warn" className="mb-3">{low} {low === 1 ? 'item is' : 'items are'} running low. <button className="font-semibold underline" onClick={() => set({ show: 'low' })}>Show</button></Note>}
      <div className="mb-3 flex flex-wrap items-center gap-2"><SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Item" /><Select aria-label="Which" className="mt-0! w-auto!" value={filters.show ?? ''} onChange={e => set({ show: e.target.value })}><option value="">In use</option><option value="low">Running low</option><option value="off">Switched off</option></Select></div>
      <Card flush>{items.data.length ? <Table head={<><th className="th">Item</th><th className="th text-right">In store</th><th className="th text-right">Average cost</th><th className="th text-right">Value</th><th className="th"><span className="sr-only">Actions</span></th></>}>
        {items.data.map(i => <tr key={i.id}><td className="td"><Link className="link" href={`/materials/${i.id}`}>{i.name}</Link> {i.low && <Badge tone="warn">Low</Badge>}</td><td className="td num text-right whitespace-nowrap">{i.stock_qty.toLocaleString('en-IN')} {i.unit}</td><td className="td num text-right">{i.stock_qty > 0 ? money(Math.round(i.stock_value_paise / i.stock_qty)) : ''}</td><td className="td num text-right">{money(i.stock_value_paise)}</td>
          <td className="td"><span className="flex justify-end gap-x-4 text-sm"><button className="link" onClick={() => setBuy(i)}>Bought</button><button className="link" onClick={() => setCount(i)}>Count</button></span></td></tr>)}
      </Table> : <Empty title={empty ? 'No packing material yet' : 'Nothing here'}>{empty && <><p>Keep track of cartons, bubble wrap and tape, and see what each job used.</p><button className="btn mt-3" onClick={() => router.post('/materials/usual', {}, { preserveScroll: true })}>Add the usual items</button></>}</Empty>}<Pager of={items} filters={filters} /></Card>
      {add && <ItemForm onClose={() => setAdd(false)} />}
      {buy && <BuyForm item={buy} vendors={vendors} onClose={() => setBuy(null)} />}
      {count && <CountForm item={count} onClose={() => setCount(null)} />}
    </Page>
  )
}
