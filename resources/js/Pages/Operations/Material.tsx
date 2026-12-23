import { Head, Link } from '@inertiajs/react'
import { useState } from 'react'
import { cx, date, money, type Named, type Paged } from '../../lib'
import { BuyForm, CountForm, ItemForm, type Material as Item } from '../../parts/materials'
import { CancelForm } from '../../parts/operations'
import { Badge, Card, Empty, Page, Pager } from '../../ui'

const KIND: Record<string, string> = { purchase: 'Bought', issue: 'Taken for a job', return: 'Back from a job', count: 'Count' }

export default function Material({ item, entries, vendors }: { item: Item; entries: Paged<any>; vendors: Named[] }) {
  const [open, setOpen] = useState<'edit' | 'buy' | 'count' | null>(null)
  const [cancel, setCancel] = useState<any>(null)
  return (
    <Page back={{ href: '/materials', label: 'Packing material' }} title={item.name} note={<span className="flex flex-wrap gap-2">{item.stock_qty} {item.unit} in the store, worth {money(item.stock_value_paise)} {item.low && <Badge tone="warn">Low</Badge>}</span>} actions={<><button className="btn" onClick={() => setOpen('edit')}>Edit</button><button className="btn" onClick={() => setOpen('count')}>Count</button><button className="btn-primary" onClick={() => setOpen('buy')}>Record purchase</button></>}>
      <Head title={item.name} />
      <Card title="History" flush>{entries.data.length ? <ul className="divide-y divide-line">{entries.data.map(e => <li key={e.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5"><span><span className="font-medium">{KIND[e.kind]}</span>{e.move && <>, <Link className="link" href={`/jobs/${e.move.id}`}>{e.move.number}</Link></>}{e.vendor && `, ${e.vendor.name}`}<span className="block text-sm text-muted">{[date(e.entry_date), e.user?.name, e.bill_number && `bill ${e.bill_number}`, e.notes, e.voided_at && `cancelled: ${e.void_reason}`].filter(Boolean).join(', ')}</span></span>
        <span className="ml-auto flex items-center gap-3"><span className={cx('num text-right', e.voided_at && 'text-muted line-through')}><span className="font-semibold">{e.qty > 0 && '+'}{e.qty} {item.unit}</span><span className="block text-sm text-muted">{money(Math.abs(e.value_paise))}</span></span>{e.kind === 'purchase' && !e.voided_at && <button className="link text-sm" onClick={() => setCancel(e)}>Cancel</button>}</span></li>)}</ul> : <Empty title="Nothing yet">Record a purchase to put stock in.</Empty>}<Pager of={entries} filters={{}} /></Card>
      {open === 'edit' && <ItemForm item={item} onClose={() => setOpen(null)} />}
      {open === 'buy' && <BuyForm item={item} vendors={vendors} onClose={() => setOpen(null)} />}
      {open === 'count' && <CountForm item={item} onClose={() => setOpen(null)} />}
      {cancel && <CancelForm title="Cancel this purchase?" url={`/materials/entries/${cancel.id}/cancel`} text={`${cancel.qty} ${item.unit} go out of the store again. If the vendor is still to be paid for it, that is cancelled too.`} onClose={() => setCancel(null)} />}
    </Page>
  )
}
