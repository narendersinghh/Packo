import { Head } from '@inertiajs/react'
import { plain, useShared, when, type Paged } from '../lib'
import { Card, Empty, go, Page, Pager, SearchBox, Select } from '../ui'

export default function Audit({ entries, filters }: { entries: Paged<any>; filters: Record<string, any> }) {
  const { lookups } = useShared()
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  const show = (v: any) => { const t = v == null || v === '' ? 'empty' : String(v); return t.length > 60 ? `${t.slice(0, 60)}...` : t }
  return (
    <Page title="Audit log" note="Who signed in and who changed what. It cannot be edited here.">
      <Head title="Audit log" />
      <div className="mb-3 flex flex-wrap gap-2"><SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Action or name" /><Select aria-label="Person" className="mt-0! w-auto!" value={filters.user ?? ''} onChange={e => set({ user: e.target.value })}><option value="">Anyone</option>{lookups.users.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></div>
      <Card flush>{entries.data.length ? <ul className="divide-y divide-line">{entries.data.map(a => <li key={a.id} className="px-4 py-2.5"><p><span className="font-medium">{a.user?.name ?? 'Packo'}</span> {a.action} {a.subject_type && a.subject_type !== 'User' ? plain(a.subject_type).toLowerCase() : ''} {a.summary && <span className="font-medium">{a.summary}</span>}</p>
        {a.changes && <p className="text-sm break-words">{Object.entries<any>(a.changes).slice(0, 6).map(([k, [from, to]]) => `${plain(k)}: ${show(from)} to ${show(to)}`).join('; ')}</p>}<p className="text-sm text-muted">{when(a.created_at)}{a.ip && `, ${a.ip}`}</p></li>)}</ul> : <Empty title="Nothing matches" />}<Pager of={entries} filters={filters} /></Card>
    </Page>
  )
}
