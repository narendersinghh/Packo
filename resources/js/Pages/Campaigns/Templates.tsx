import { Head, Link, router, useForm } from '@inertiajs/react'
import { RefreshCw } from 'lucide-react'
import { useState } from 'react'
import { plain, useShared, when } from '../../lib'
import { Sections } from '../../parts/campaigns'
import { fillText, type Template } from '../../parts/Chat'
import { Badge, Card, Empty, Field, Input, Modal, Note, Page, Select, type Tone } from '../../ui'

const TONE: Record<string, Tone> = { APPROVED: 'good', PENDING: 'warn', IN_APPEAL: 'warn', PAUSED: 'bad', REJECTED: 'bad', DISABLED: 'bad' }
const GROUP: Record<string, string> = { MARKETING: 'Offer', UTILITY: 'Service update', AUTHENTICATION: 'Login code' }
const FILE: Record<string, [string, string]> = { image: ['Picture at the top', 'image/jpeg,image/png,image/webp'], video: ['Video at the top', 'video/mp4,video/3gpp'], document: ['PDF at the top', 'application/pdf'] }

function Setup({ t, fields, onClose }: { t: Template; fields: Record<string, string>; onClose: () => void }) {
  const f = useForm<{ alias: string; map: Record<string, { field: string; fallback: string }>; header: File | null }>({ alias: t.alias ?? t.name.slice(0, 60), map: Object.fromEntries(t.slots.map(s => [s.key, { field: t.map[s.key]?.field ?? '', fallback: t.map[s.key]?.fallback ?? '' }])), header: null })
  const set = (key: string, p: Partial<{ field: string; fallback: string }>) => f.setData('map', { ...f.data.map, [key]: { ...f.data.map[key], ...p } })
  return (
    <Modal wide title={`Template ${t.name}`} onClose={onClose} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={f.processing} onClick={() => f.post(`/campaigns/templates/${t.id}`, { preserveScroll: true, forceFormData: true, onSuccess: onClose })}>Save template</button></>}>
      <div className="space-y-4">
        <Field label="Name in Packo" hint="Your team and the automations use this name." error={f.errors.alias}><Input value={f.data.alias} maxLength={60} onChange={e => f.setData('alias', e.target.value)} /></Field>
        {t.header && <Field label={FILE[t.header][0]} hint={t.header_name ? `Now: ${t.header_name}. Choose a file only to replace it.` : 'WhatsApp sends this file with every message.'} error={f.errors.header}><Input type="file" accept={FILE[t.header][1]} onChange={e => f.setData('header', e.target.files?.[0] ?? null)} /></Field>}
        {t.slots.map(s => <div key={s.key} className="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-2">
          <Field label={`${s.label} comes from`} hint={s.example ? `Meta's example: ${s.example}` : undefined}><Select value={f.data.map[s.key].field} onChange={e => set(s.key, { field: e.target.value })}><option value="">Typed each time</option>{Object.entries(fields).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
          <Field label="When that is empty, write" hint="Leave empty to not send the message then."><Input value={f.data.map[s.key].fallback} maxLength={200} onChange={e => set(s.key, { fallback: e.target.value })} /></Field></div>)}
        <div><p className="label">Text</p><p className="mt-1 rounded-xl bg-accent-soft px-3 py-2 break-words whitespace-pre-line">{fillText(t, Object.fromEntries(t.slots.map(s => [s.key, `[${s.label}]`])))}</p><p className="mt-1 text-sm text-muted">The text itself can only be changed in WhatsApp Manager.</p></div>
      </div>
    </Modal>
  )
}

export default function Templates({ templates, fields, connected, synced_at }: { templates: Template[]; fields: Record<string, string>; connected: boolean; synced_at: string | null }) {
  const { user } = useShared()
  const [edit, setEdit] = useState<Template | null>(null)
  const [busy, setBusy] = useState(false)
  const sync = () => router.post('/campaigns/templates/sync', {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) })
  return (
    <Page title="WhatsApp templates" note={synced_at ? `Last checked with Meta ${when(synced_at)}` : 'Messages that Meta has approved'} actions={<button className="btn-primary" disabled={busy || !connected} onClick={sync}><RefreshCw size={16} aria-hidden /> {busy ? 'Asking Meta' : 'Get templates from Meta'}</button>}>
      <Head title="WhatsApp templates" />
      <Sections at="templates" />
      {!connected && <Note tone="warn" className="mb-4">WhatsApp is not connected yet. {user.admin ? <Link className="font-semibold underline" href="/connections">Connect it now</Link> : 'Ask an admin to connect it.'}</Note>}
      {templates.length ? <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">{templates.map(t => { const open = t.slots.filter(s => !t.map[s.key]?.field && !t.map[s.key]?.fallback); return (
        <Card key={t.id} title={<span className="break-all">{t.alias ?? t.name}</span>} actions={<Badge tone={TONE[t.status] ?? 'plain'}>{plain(t.status.toLowerCase())}</Badge>}>
          <p className="text-sm text-muted">{GROUP[t.category] ?? plain(t.category.toLowerCase())}, {t.language}{t.alias !== t.name && `, ${t.name}`}</p>
          <p className="mt-2 max-h-48 overflow-y-auto rounded-xl bg-accent-soft px-3 py-2 break-words whitespace-pre-line">{fillText(t)}</p>
          {t.buttons.length > 0 && <p className="mt-2 flex flex-wrap gap-1.5">{t.buttons.map(b => <Badge key={b}>{b}</Badge>)}</p>}
          {(t.reason || t.problem) && <p className="mt-2 text-sm text-bad">{t.problem} {t.reason && `Reason: ${t.reason}.`}</p>}
          {!t.problem && open.length > 0 && <p className="mt-2 text-sm text-warn">{open.length === 1 ? '1 variable has' : `${open.length} variables have`} no lead field yet, so {open.length === 1 ? 'it is' : 'they are'} typed each time.</p>}
          {t.status !== 'REMOVED' && <button className="btn mt-3" onClick={() => setEdit(t)}>Set up</button>}
        </Card>) })}</div>
        : <Card><Empty title="No templates here yet">Write your templates in WhatsApp Manager at Meta. After Meta approves them, press "Get templates from Meta".</Empty></Card>}
      {edit && <Setup key={edit.id} t={edit} fields={fields} onClose={() => setEdit(null)} />}
    </Page>
  )
}
