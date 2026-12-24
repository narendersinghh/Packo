import { Head, router, useForm } from '@inertiajs/react'
import { Copy } from 'lucide-react'
import { useState } from 'react'
import { cx, when } from '../../lib'
import { Badge, Card, Check, Field, Input, Modal, Note, Page, Select } from '../../ui'

interface Provider {
  key: string; label: string; group: string; about: string; steps: string[]; fields: Record<string, { label: string; secret?: boolean; required?: boolean; hint?: string; options?: Record<string, string> }>
  values: Record<string, string>; filled: string[]; hook: boolean; hook_url: string | null; saved: boolean; active: boolean; failed: number; last_ok_at?: string; last_event_at?: string; last_error?: string
}

function Setup({ p, onClose }: { p: Provider; onClose: () => void }) {
  const f = useForm({ active: true, config: Object.fromEntries(Object.keys(p.fields).map(k => [k, p.values[k] ?? ''])) as Record<string, string> })
  const errors = f.errors as Record<string, string>
  const [copied, setCopied] = useState(false)
  return (
    <Modal title={p.label} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Close</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post(`/connections/${p.key}`, { preserveScroll: true, onSuccess: page => { if (!(page.props as any).flash?.error && !p.hook) onClose() } })}>{f.data.active ? 'Save and test' : 'Save'}</button></>}>
      <div className="space-y-4">
        <p className="text-muted">{p.about}</p>
        {p.last_error && <Note tone="bad">{p.last_error}</Note>}
        {p.steps.length > 0 && <ol className="list-decimal space-y-1 pl-5">{p.steps.map(s => <li key={s}>{s}</li>)}</ol>}
        {p.hook && (p.hook_url ? <div><p className="label">Address to give to {p.label}</p><div className="mt-1 flex gap-2"><Input readOnly className="mt-0!" value={p.hook_url} onFocus={e => e.target.select()} aria-label={`Address for ${p.label}`} /><button type="button" className="btn" onClick={() => navigator.clipboard.writeText(p.hook_url!).then(() => setCopied(true))}><Copy size={16} aria-hidden /> {copied ? 'Copied' : 'Copy'}</button></div><p className="mt-1 text-sm text-muted">Keep this address private.</p></div>
          : <Note>Save once to get the address that {p.label} needs.</Note>)}
        {Object.entries(p.fields).map(([k, d]) => <Field key={k} label={d.label} error={errors[`config.${k}`]} hint={d.secret && p.filled.includes(k) ? 'Saved. Leave empty to keep it.' : d.hint}>
          {d.options ? <Select value={f.data.config[k]} onChange={e => f.setData('config', { ...f.data.config, [k]: e.target.value })}><option value="">Choose</option>{Object.entries(d.options).map(([v, l]) => <option key={v} value={v}>{l}</option>)}</Select>
            : <Input type={d.secret ? 'password' : 'text'} autoComplete="off" spellCheck={false} value={f.data.config[k]} onChange={e => f.setData('config', { ...f.data.config, [k]: e.target.value })} />}</Field>)}
        <Check label="Switched on" checked={f.data.active} onChange={e => f.setData('active', e.target.checked)} />
      </div>
    </Modal>
  )
}

export default function Connections({ providers }: { providers: Provider[] }) {
  const [open, setOpen] = useState<string | null>(null)
  const groups = [...new Set(providers.map(p => p.group))]
  const current = providers.find(p => p.key === open)
  return (
    <Page title="Connections" note="Link Packo to the services your company already uses. Keys are stored encrypted.">
      <Head title="Connections" />
      <div className="grid gap-x-4 gap-y-6 md:grid-cols-2 xl:grid-cols-3">{groups.map(g => { const many = providers.filter(p => p.group === g).length; return <section key={g} className={cx(many > 1 && 'md:col-span-2', many > 2 && 'xl:col-span-3')}><h2 className="mb-2 text-lg font-bold">{g}</h2><div className={cx('grid gap-4', many > 1 && 'md:grid-cols-2', many > 2 && 'xl:grid-cols-3')}>
        {providers.filter(p => p.group === g).map(p => <Card key={p.key} title={p.label} actions={<Badge tone={p.active ? (p.last_error || p.failed ? 'warn' : 'good') : 'plain'}>{p.active ? (p.last_error || p.failed ? 'Needs attention' : 'Connected') : 'Off'}</Badge>}>
          <p className="text-muted">{p.about}</p>
          {p.active && p.last_error && <p className="mt-2 text-sm text-bad">{p.last_error}</p>}
          {p.active && p.last_event_at && <p className="mt-2 text-sm text-muted">Last received {when(p.last_event_at)}</p>}
          <div className="mt-3 flex flex-wrap gap-2"><button className={p.saved ? 'btn' : 'btn-primary'} onClick={() => setOpen(p.key)}>{p.saved ? 'Change' : 'Connect'}</button>{p.failed > 0 && <button className="btn" onClick={() => router.post(`/connections/${p.key}/retry`, {}, { preserveScroll: true })}>Try {p.failed} failed again</button>}</div>
        </Card>)}</div></section> })}
        {!providers.length && <Note>No connections are available yet.</Note>}</div>
      {current && <Setup key={`${current.key}${current.saved}`} p={current} onClose={() => setOpen(null)} />}
    </Page>
  )
}
