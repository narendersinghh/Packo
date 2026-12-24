import { Head, Link, router } from '@inertiajs/react'
import { Check, Copy, RotateCcw } from 'lucide-react'
import { useState } from 'react'
import { cx, money, plain, useShared, when, type Paged } from '../lib'
import { Badge, Card, Empty, go, Input, Page, Pager, SearchBox, Select, Tabs, type Tone } from '../ui'

type Filters = Record<string, any>
interface Problem {
  id: number; kind: string; type: string; message: string; location: string | null; details: string | null; trace: string | null; page: string | null; browser: string | null; version: string | null
  times: number; came_back: boolean; first_at: string; last_at: string; solved_at: string | null; user?: { name: string } | null; solver?: { name: string } | null
}

const NOUNS: Record<string, string> = { Move: 'job', Lr: 'LR', LibraryItem: 'item list entry', Attachment: 'file', CustomField: 'custom field', TaxRule: 'tax rule', LostReason: 'lost reason', Event: 'calendar entry', Company: 'company settings' }
/** Names that are not in the list: "EmailTemplate" is shown as "email template", "WaChat" as "WhatsApp chat". */
const noun = (type: string) => NOUNS[type] ?? type.replace(/([a-z])([A-Z])/g, '$1 $2').toLowerCase().replace(/^wa /, 'WhatsApp ').replace(/^ai /, 'AI ')
const LINKS: Record<string, string> = { Lead: '/leads', Quotation: '/quotations', Move: '/jobs', Invoice: '/invoices', Survey: '/surveys' }
Object.assign(NOUNS, { ConditionReport: 'condition report', MaterialItem: 'packing material', TripExpense: 'bill of a trip expense', WaChat: 'WhatsApp chat', WaCampaign: 'campaign', WaTemplate: 'WhatsApp template', WaReply: 'ready answer', AiAgent: 'settings of the', Bot: 'bot flow', RateCard: 'rate card', RiskCover: 'risk cover', WebForm: 'website form', EmailTemplate: 'email template', ReminderRule: 'payment reminder', CallDevice: 'phone', PackingItem: 'packing item', SavedView: 'saved view', StoredGoods: 'stored goods', CallList: 'call list', MoveLink: 'customer link', VehicleDocument: 'vehicle paper', DeliveryProof: 'proof of delivery' })
Object.assign(LINKS, { Vendor: '/vendors', MaterialItem: '/materials' })
const HIDDEN = ['settings', 'custom', 'phone_key', 'logo_path', 'lead_id']
/** Lists such as the steps of a flow say nothing in one line. */
const isList = (v: any) => (v != null && typeof v === 'object') || /^[[{]/.test(String(v))
/** A switch is saved as 1 before and true after. */
const yesNo = (v: any, other: any) => (typeof v === 'boolean' || typeof other === 'boolean') && v != null ? (v === true || String(v) === '1' ? 'yes' : 'no') : v
const show = (v: any) => { const t = v == null || v === '' ? 'empty' : String(v); return t.length > 60 ? `${t.slice(0, 60)}...` : t }

function Activity({ entries, filters }: { entries: Paged<any>; filters: Filters }) {
  const { lookups } = useShared()
  const set = (p: Filters) => go({ ...filters, ...p, page: undefined })
  const lists: Record<string, { id: number; name: string }[]> = { owner_id: lookups.users, assignee_id: lookups.users, surveyor_id: lookups.users, user_id: lookups.users, stage_id: lookups.stages, source_id: lookups.sources, lost_reason_id: lookups.lostReasons }
  const value = (key: string, v: any) => show(lists[key]?.find(x => x.id === Number(v))?.name ?? (key.endsWith('_paise') && v != null ? money(Number(v)) : v))
  return <>
    <div className="mb-3 flex flex-wrap items-center gap-2">
      <SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Action or name" />
      <Select aria-label="Person" className="mt-0! w-auto!" value={filters.user ?? ''} onChange={e => set({ user: e.target.value })}><option value="">Anyone</option>{lookups.users.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select>
      <Select aria-label="Kind of activity" className="mt-0! w-auto!" value={filters.type ?? ''} onChange={e => set({ type: e.target.value })}><option value="">All activity</option><option value="changes">Changes</option><option value="opened">Records opened</option><option value="sign_in">Sign-ins and passwords</option></Select>
      <label className="flex items-center gap-2 text-sm">From <Input type="date" className="mt-0! w-auto!" value={filters.from ?? ''} max={filters.to} onChange={e => set({ from: e.target.value })} /></label>
      <label className="flex items-center gap-2 text-sm">To <Input type="date" className="mt-0! w-auto!" value={filters.to ?? ''} min={filters.from} onChange={e => set({ to: e.target.value })} /></label>
    </div>
    <Card flush>{entries.data.length ? <ul className="divide-y divide-line">{entries.data.map(a => {
      const changes = Object.entries<any>(a.changes ?? {}).filter(([k]) => !HIDDEN.includes(k)).slice(0, 6)
      const href = a.action !== 'deleted' && LINKS[a.subject_type]
      return <li key={a.id} className="px-4 py-2.5"><p><span className="font-medium">{a.user?.name ?? 'Packo'}</span> {a.action} {a.subject_type && a.subject_type !== 'User' ? noun(a.subject_type) : ''} {a.summary && !(/^sign/.test(a.action) && a.subject_id === a.user_id) && (href ? <Link className="link" href={`${href}/${a.subject_id}`}>{a.summary}</Link> : <span className="font-medium">{a.summary}</span>)}</p>
        {changes.length > 0 && <p className="text-sm break-words">{changes.map(([k, [from, to]]) => { const name = plain(k.replace(/_(id|paise)$/, '')); return isList(from) || isList(to) ? `${name} changed` : `${name}: ${value(k, yesNo(from, to))} to ${value(k, yesNo(to, from))}` }).join('; ')}</p>}
        <p className="text-sm text-muted">{when(a.created_at)}{a.ip && `, ${a.ip}`}</p></li>
    })}</ul> : <Empty title="Nothing matches" />}<Pager of={entries} filters={filters} /></Card>
  </>
}

const TONES: Record<string, Tone> = { code: 'bad', conflict: 'warn', database: 'info', browser: 'good', background: 'plain' }
const report = (e: Problem, kind: string) => [
  `${kind}: ${e.type}`, e.message, '', `Where: ${e.location ?? 'unknown'}`, `Page: ${e.page ?? 'unknown'}`, `Happened: ${e.times} times, first ${when(e.first_at)}, last ${when(e.last_at)}`,
  `Version: ${e.version ?? 'unknown'}`, `Browser: ${e.browser ?? 'none'}`, ...(e.details ? ['', e.details] : []), ...(e.trace ? ['', 'Steps that led to it:', e.trace] : []),
].join('\n')

function ErrorRow({ e, kind }: { e: Problem; kind: string }) {
  const [copied, setCopied] = useState(false)
  const solve = () => router.post(`/logs/errors/${e.id}`, { solved: !e.solved_at }, { preserveScroll: true })
  return (
    <li><details className="group">
      <summary className="list-none px-4 py-3 hover:bg-soft">
        <span className="flex flex-wrap items-center gap-2"><Badge tone={TONES[e.kind]}>{kind}</Badge>{e.came_back && <Badge tone="bad">Came back</Badge>}<span className="num text-sm text-muted">{e.times === 1 ? 'Once' : `${e.times.toLocaleString('en-IN')} times`}, last {when(e.last_at)}{e.user && ` by ${e.user.name}`}</span></span>
        <span className="mt-1 line-clamp-2 font-medium break-words group-open:line-clamp-none">{e.message}</span>
        <span className="block text-sm break-all text-muted">{[e.location, e.page].filter(Boolean).join(', ')}</span>
      </summary>
      <div className="space-y-3 px-4 pb-4 text-sm">
        <div className="flex flex-wrap gap-2">
          <button className="btn" onClick={() => navigator.clipboard.writeText(report(e, kind)).then(() => setCopied(true))}><Copy size={16} aria-hidden /> {copied ? 'Copied' : 'Copy for the developer'}</button>
          <button className={e.solved_at ? 'btn' : 'btn-primary'} onClick={solve}>{e.solved_at ? <><RotateCcw size={16} aria-hidden /> Open again</> : <><Check size={16} aria-hidden /> Mark as solved</>}</button>
        </div>
        <dl className="grid gap-x-4 gap-y-1 sm:grid-cols-[auto_1fr]">{([['Type', e.type], ['First seen', when(e.first_at)], ['Version', e.version], ['Browser', e.browser], ['Solved', e.solved_at && `${when(e.solved_at)}${e.solver ? ` by ${e.solver.name}` : ''}`]] as const).map(([k, v]) => v && <div key={k} className="contents"><dt className="text-muted">{k}</dt><dd className="break-words">{v}</dd></div>)}</dl>
        {[e.details, e.trace].map((t, i) => t && <pre key={i} tabIndex={0} aria-label={i ? 'Steps that led to it' : 'Details'} className="max-h-80 overflow-y-auto wrap-anywhere whitespace-pre-wrap rounded-lg bg-soft p-3 font-mono text-[0.8125rem] leading-relaxed">{t}</pre>)}
      </div>
    </details></li>
  )
}

function Errors({ entries, filters, kinds, counts }: { entries: Paged<Problem>; filters: Filters; kinds: Record<string, string>; counts: Record<string, number> }) {
  const set = (p: Filters) => go({ ...filters, ...p, page: undefined })
  const all = Object.values(counts).reduce((a, b) => a + b, 0)
  return <>
    <div className="mb-3 flex flex-wrap items-center gap-2">
      <Tabs label="Kind of error" value={filters.kind ?? ''} onChange={kind => set({ kind })} items={[['', `All ${all}`], ...Object.entries(kinds).map(([k, l]) => [k, `${l} ${counts[k] ?? 0}`] as [string, string])]} />
      <Tabs label="Open or solved" value={filters.show ?? ''} onChange={v => set({ show: v })} items={[['', 'Open'], ['solved', 'Solved']]} />
      <SearchBox value={filters.q ?? ''} onSearch={q => set({ q })} placeholder="Message, file or page" />
    </div>
    <Card flush>{entries.data.length ? <ul className="divide-y divide-line">{entries.data.map(e => <ErrorRow key={e.id} e={e} kind={kinds[e.kind]} />)}</ul>
      : <Empty title={filters.show || filters.kind || filters.q ? 'Nothing matches' : 'No open errors'}>{!filters.show && !filters.kind && !filters.q && 'When anyone meets an error, it appears here with everything the developer needs to fix it.'}</Empty>}<Pager of={entries} filters={filters} /></Card>
  </>
}

export default function Logs({ tab, openErrors, ...p }: { tab: string; openErrors: number; entries: Paged<any>; filters: Filters; kinds: Record<string, string>; counts: Record<string, number> }) {
  const link = (key: string, href: string, label: string, n?: number) => <Link href={href} aria-current={tab === key ? 'page' : undefined} className={cx('-mb-px flex items-center gap-2 border-b-3 px-1 py-2.5 font-semibold', tab === key ? 'border-accent text-ink' : 'border-transparent text-muted hover:text-ink')}>{label}{!!n && <Badge tone="bad">{n}</Badge>}</Link>
  return (
    <Page title="Logs" note={tab === 'errors' ? 'Every bug and error anyone meets, for the developer to fix. Customer details are left out.' : 'Who signed in, opened and changed what. It cannot be edited.'}>
      <Head title={tab === 'errors' ? 'Error log' : 'Activity log'} />
      <nav aria-label="Logs" className="mb-4 flex gap-6 border-b border-line">{link('activity', '/logs', 'User activity')}{link('errors', '/logs/errors', 'Errors', openErrors)}</nav>
      {tab === 'errors' ? <Errors {...p} /> : <Activity {...p} />}
    </Page>
  )
}
