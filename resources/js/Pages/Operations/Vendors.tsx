import { Head, Link } from '@inertiajs/react'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { money, telLink, type Paged } from '../../lib'
import { left, VendorForm } from '../../parts/operations'
import { Card, Empty, go, Page, Pager, SearchBox, Select, Table } from '../../ui'

export default function Vendors({ vendors, filters, kinds, due }: { vendors: Paged<any>; filters: Record<string, any>; kinds: Record<string, string>; due: number }) {
  const [add, setAdd] = useState(false)
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  return (
    <Page title="Vendors" note={`${money(due)} still to pay to all vendors`} actions={<button className="btn-primary" onClick={() => setAdd(true)}><Plus size={17} aria-hidden /> Add vendor</button>}>
      <Head title="Vendors" />
      <div className="mb-3 flex flex-wrap items-center gap-2"><SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Name, contact or phone" />
        <Select aria-label="Kind" className="mt-0! w-auto!" value={filters.kind ?? ''} onChange={e => set({ kind: e.target.value })}><option value="">All kinds</option>{Object.entries(kinds).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>
        <Select aria-label="Which" className="mt-0! w-auto!" value={filters.show ?? ''} onChange={e => set({ show: e.target.value })}><option value="">In use</option><option value="due">Still to pay</option><option value="off">Switched off</option></Select></div>
      <Card flush>{vendors.data.length ? <Table head={<><th className="th">Vendor</th><th className="th">Contact</th><th className="th text-right">Owed in all</th><th className="th text-right">Paid</th><th className="th text-right">Still to pay</th></>}>
        {vendors.data.map(v => <tr key={v.id} className="hover:bg-soft/60"><td className="td"><Link className="link" href={`/vendors/${v.id}`}>{v.name}</Link><span className="block text-sm text-muted">{kinds[v.kind]}</span></td><td className="td">{v.contact_name}{v.phone && <a className="link num block whitespace-nowrap" href={telLink(v.phone)}>{v.phone}</a>}</td><td className="td num text-right">{money(v.owed)}</td><td className="td num text-right">{money(v.paid)}</td><td className="td num text-right font-semibold">{left(v.left)}</td></tr>)}
      </Table> : <Empty title="No vendors here">Add the transporters and contractors you work with, to keep track of what you owe them.</Empty>}<Pager of={vendors} filters={filters} /></Card>
      {add && <VendorForm kinds={kinds} onClose={() => setAdd(false)} />}
    </Page>
  )
}
