import { Head, Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { useShared, when, type Paged } from '../../lib'
import CaptureTabs from '../../parts/CaptureTabs'
import { Badge, Card, Empty, Field, go, Input, Modal, Note, Page, Pager, SearchBox, Select, Table, type Tone } from '../../ui'

interface Entry {
  id: number; via: string; result: string; error: string | null; name: string | null; phone: string | null; campaign: string | null; campaign_id: string | null; ad: string | null; ad_id: string | null
  form: string | null; form_id: string | null; landing_page: string | null; created_at: string; lead: { id: number; number: number; name: string } | null; details: Record<string, string>
}
const TONES: Record<string, Tone> = { added: 'good', joined: 'info', reopened: 'good', waiting: 'plain', invalid: 'warn', failed: 'bad', spam: 'plain', test: 'plain' }
const CAN_RETRY = ['invalid', 'failed', 'waiting', 'spam']

function Entry({ e, via, results, onClose }: { e: Entry; via: Record<string, string>; results: Record<string, string>; onClose: () => void }) {
  const f = useForm({ name: e.name ?? '', phone: '' })
  const fix = ['invalid', 'spam'].includes(e.result)
  const send = () => f.post(`/captured/${e.id}/retry`, { preserveScroll: true, onSuccess: onClose })
  const rows: [string, string | null][] = [['Campaign', e.campaign ?? e.campaign_id], ['Ad', e.ad ?? e.ad_id], ['Form', e.form ?? e.form_id], ['Page', e.landing_page], ...Object.entries(e.details)]
  return (
    <Modal title={e.name || e.phone || 'Enquiry'} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Close</button>{CAN_RETRY.includes(e.result) && <button className="btn-primary" disabled={f.processing || (e.result === 'invalid' && !f.data.phone.trim())} onClick={send}>{fix ? 'Add as a lead' : 'Try again'}</button>}</>}>
      <div className="space-y-4">
        <p className="flex flex-wrap items-center gap-2"><Badge tone={TONES[e.result]}>{results[e.result]}</Badge><span className="text-muted">{via[e.via]}, {when(e.created_at)}</span></p>
        {e.error && <Note tone={e.result === 'failed' ? 'bad' : 'warn'}>{e.error}</Note>}
        {fix && <div className="grid gap-3 sm:grid-cols-2"><Field label="Name" error={f.errors.name}><Input value={f.data.name} onChange={x => f.setData('name', x.target.value)} /></Field>
          <Field label="Phone" error={f.errors.phone} hint={e.phone ? `Arrived as: ${e.phone}` : undefined}><Input type="tel" data-focus value={f.data.phone} onChange={x => f.setData('phone', x.target.value)} /></Field></div>}
        <dl className="grid gap-x-4 gap-y-1.5 sm:grid-cols-[auto_1fr]">{rows.map(([k, v]) => v && <div key={k} className="contents"><dt className="text-sm text-muted">{k}</dt><dd className="min-w-0 break-words whitespace-pre-line max-sm:mb-1.5">{v}</dd></div>)}</dl>
        {e.lead && <Link className="link" href={`/leads/${e.lead.id}`}>Open lead #{e.lead.number}, {e.lead.name}</Link>}
      </div>
    </Modal>
  )
}

export default function Captured({ filters, entries, via, results, open, connected }: { filters: Record<string, any>; entries: Paged<Entry>; via: Record<string, string>; results: Record<string, string>; open: number; connected: string[] }) {
  const { user } = useShared()
  const [shown, setShown] = useState<Entry | null>(null)
  const set = (p: Record<string, any>) => go({ ...filters, ...p, page: undefined })
  const filtered = filters.q || filters.via || filters.show
  return (
    <Page title="Captured leads" note="Every enquiry that came in by itself, and what became of it.">
      <Head title="Captured leads" />
      <CaptureTabs at="/captured" />
      {open > 0 && filters.show !== 'open' && <Note tone="warn" className="mb-4 flex flex-wrap items-center justify-between gap-2"><span>{open === 1 ? 'One enquiry is not a lead yet.' : `${open} enquiries are not leads yet.`}</span><button className="btn" onClick={() => set({ show: 'open' })}>Show them</button></Note>}
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Name, phone or campaign" />
        <Select aria-label="Where from" className="mt-0! w-auto!" value={filters.via ?? ''} onChange={e => set({ via: e.target.value })}><option value="">From anywhere</option>{Object.entries(via).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>
        <Select aria-label="Result" className="mt-0! w-auto!" value={filters.show ?? ''} onChange={e => set({ show: e.target.value })}><option value="">Any result</option><option value="open">Not a lead yet</option>{Object.entries(results).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>
      </div>
      <Card flush>
        {entries.data.length ? <Table head={<><th className="th">Arrived</th><th className="th">Customer</th><th className="th">From</th><th className="th">Campaign and form</th><th className="th">Result</th><th className="th"><span className="sr-only">Actions</span></th></>}>
          {entries.data.map(e => <tr key={e.id}>
            <td className="td whitespace-nowrap">{when(e.created_at)}</td>
            <td className="td"><span className="font-medium">{e.name || 'No name'}</span><span className="num block text-sm text-muted">{e.phone || 'No phone number'}</span></td>
            <td className="td whitespace-nowrap">{via[e.via]}</td>
            <td className="td min-w-48 text-sm"><span className="block">{e.campaign ?? e.campaign_id}</span><span className="block text-muted">{e.form ?? e.form_id}</span></td>
            <td className="td min-w-40"><Badge tone={TONES[e.result]}>{results[e.result]}</Badge>{e.lead && <Link className="link ml-2 whitespace-nowrap" href={`/leads/${e.lead.id}`}>#{e.lead.number}</Link>}{e.error && <span className="mt-1 block text-sm text-muted">{e.error}</span>}</td>
            <td className="td text-right whitespace-nowrap">{['failed', 'waiting'].includes(e.result) && <button className="btn mr-2" onClick={() => router.post(`/captured/${e.id}/retry`, {}, { preserveScroll: true })}>Try again</button>}<button className="btn" onClick={() => setShown(e)}>{['invalid', 'spam'].includes(e.result) ? 'Correct' : 'Details'}</button></td>
          </tr>)}</Table>
          : <Empty title={filtered ? 'Nothing matches' : 'Nothing has arrived yet'}>{!filtered && (connected.length ? `Connected: ${connected.map(c => via[c]).join(', ')}. The next enquiry appears here.` : user.admin ? <Link className="link" href="/connections">Connect your website, ads or listings</Link> : 'An admin can connect your website, ads and listings.')}</Empty>}
        <Pager of={entries} filters={filters} />
      </Card>
      {shown && <Entry e={shown} via={via} results={results} onClose={() => setShown(null)} />}
    </Page>
  )
}
