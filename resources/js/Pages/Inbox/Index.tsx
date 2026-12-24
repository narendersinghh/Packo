import { Head, Link, router } from '@inertiajs/react'
import { ArrowLeft, BarChart3, Link2, Phone, Sparkles } from 'lucide-react'
import { useEffect, useState } from 'react'
import { clean, cx, inputTime, shortDate, telLink, time, today, useShared, type Lead, type Paged } from '../../lib'
import { Conversation, usePulse, type Chat, type Reply } from '../../parts/Chat'
import { StageBadge } from '../../parts/forms'
import { SuggestedCard } from '../../parts/ai'
import { Badge, Empty, Field, go, Input, Modal, Note, Pager, SearchBox, Select, Tabs } from '../../ui'

interface Row { id: number; phone: string | null; name: string; mode: string; unread: number; last_text: string | null; last_message_at: string | null; person: string | null; stopped: boolean }
const opt = { preserveScroll: true, preserveState: true }
const MODE: Record<string, string> = { bot: 'Bot answers', ai: 'AI answers' }

/** Choose the lead that a chat belongs to, or make a new one. */
function LinkForm({ chat, onClose }: { chat: Chat; onClose: () => void }) {
  const [q, setQ] = useState('')
  const [hits, setHits] = useState<Pick<Lead, 'id' | 'number' | 'name' | 'phone'>[]>([])
  const [make, setMake] = useState(false)
  const [form, setForm] = useState({ name: chat.name === 'Hidden number' ? '' : chat.name, phone: chat.phone ? `+${chat.phone}` : '' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  useEffect(() => {
    if (q.trim().length < 2) { setHits([]); return }
    const c = new AbortController()
    const t = setTimeout(() => fetch(`/leads/search?q=${encodeURIComponent(q.trim())}`, { headers: { Accept: 'application/json' }, signal: c.signal }).then(r => (r.ok ? r.json() : [])).then(setHits).catch(() => {}), 220)
    return () => { clearTimeout(t); c.abort() }
  }, [q])
  const save = (data: Record<string, any>) => router.post(`/inbox/${chat.id}/link`, data, { ...opt, onSuccess: onClose, onError: setErrors })
  return (
    <Modal title={make ? 'New lead from this chat' : 'Which lead is this?'} onClose={onClose} footer={make ? <><button className="btn" onClick={() => setMake(false)}>Back</button><button className="btn-primary" onClick={() => save(form)}>Add lead</button></> : <button className="btn" onClick={() => setMake(true)}>Make a new lead</button>}>
      {make ? <div className="space-y-3"><Field label="Name" error={errors.name}><Input value={form.name} onChange={e => setForm({ ...form, name: e.target.value })} /></Field><Field label="Phone" error={errors.phone}><Input inputMode="tel" value={form.phone} onChange={e => setForm({ ...form, phone: e.target.value })} /></Field></div>
        : <><Input data-focus type="search" aria-label="Find a lead" placeholder="Find a lead by name or phone" value={q} onChange={e => setQ(e.target.value)} />{errors.lead_id && <p role="alert" className="mt-1 text-sm text-bad">{errors.lead_id}</p>}
          <ul className="mt-2 divide-y divide-line">{hits.map(l => <li key={l.id}><button className="w-full rounded-lg px-2 py-2.5 text-left hover:bg-soft" onClick={() => save({ lead_id: l.id })}><span className="font-medium">{l.name}</span> <span className="num text-muted">{l.phone}</span><span className="block text-sm text-muted">Lead {l.number}</span></button></li>)}</ul>
          {q.trim().length > 1 && !hits.length && <p className="mt-3 text-muted">No lead matches.</p>}</>}
    </Modal>
  )
}

function ChatHead({ chat, back }: { chat: Chat & { lead: any }; back: string }) {
  const { user, lookups } = useShared()
  const [link, setLink] = useState(false)
  const mode = (m: string) => router.post(`/inbox/${chat.id}/mode`, { mode: m }, opt)
  return (
    <div className="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-2 border-b border-line bg-surface px-3 py-2 sm:px-4">
      <Link href={back} className="btn-icon -ml-2 lg:hidden" aria-label="All chats"><ArrowLeft size={20} /></Link>
      <div className="min-w-0 flex-1"><h2 className="truncate font-semibold">{chat.lead?.open ? <Link href={`/leads/${chat.lead.id}`} className="hover:underline">{chat.name}</Link> : chat.name}</h2>
        <p className="flex flex-wrap items-center gap-x-2 text-sm text-muted">{chat.lead ? <><span>Lead {chat.lead.number}</span><StageBadge id={chat.lead.stage_id} /></> : <span>No lead yet</span>}{chat.marketing_stopped_at && <span>No offers</span>}</p></div>
      {chat.phone && <a className="btn-icon" href={telLink(`+${chat.phone}`)} aria-label={`Call +${chat.phone}`} title={`+${chat.phone}`}><Phone size={18} /></a>}
      <button className="btn-icon" aria-label={chat.lead ? 'Change the lead' : 'Link to a lead'} title={chat.lead ? 'Change the lead' : 'Link to a lead'} onClick={() => setLink(true)}><Link2 size={18} /></button>
      {user.manage && <Select aria-label="Person for this chat" className="mt-0! w-40! max-sm:w-full!" value={chat.assignee_id ?? ''} onChange={e => router.post(`/inbox/${chat.id}/assign`, { user_id: e.target.value || null }, opt)}><option value="">{chat.lead ? 'Lead owner answers' : 'Nobody yet'}</option>{lookups.users.filter(u => u.active || u.id === chat.assignee_id).map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</Select>}
      {chat.mode !== 'person' && <div className="flex w-full flex-wrap items-center justify-between gap-2 rounded-lg bg-info-soft px-3 py-1.5 text-sm text-info"><span>{chat.mode === 'ai' ? chat.suggested ? 'The AI suggests a reply.' : 'The AI is answering this customer.' : 'The bot is answering this customer.'}</span><button className="btn !min-h-9" onClick={() => mode('person')}>Take over</button></div>}
      {chat.ai_ready && <button className="btn !min-h-9 max-sm:w-full" onClick={() => mode('ai')}><Sparkles size={16} aria-hidden /> Let the AI answer</button>}
      {!chat.phone && !chat.blocked && <div className="flex w-full flex-wrap items-center justify-between gap-2 rounded-lg bg-warn-soft px-3 py-1.5 text-sm text-warn"><span>WhatsApp hides this person's number. With the number, Packo makes a lead by itself.</span><button className="btn !min-h-9" onClick={() => router.post(`/inbox/${chat.id}/ask-number`, {}, { ...opt, onError: e => alert(Object.values(e)[0]) })}>Ask for the number</button></div>}
      {link && <LinkForm chat={chat} onClose={() => setLink(false)} />}
    </div>
  )
}

export default function Inbox({ chats, chat, filters, unread, connected, pulse, replies }: { chats: Paged<Row>; chat: (Chat & { lead: any }) | null; filters: Record<string, any>; unread: number; connected: boolean; pulse: number; replies: Reply[] }) {
  const { user } = useShared()
  usePulse(pulse, ['chats', 'unread', 'chat', 'pulse'])
  const query = new URLSearchParams(clean({ ...filters, page: chats.page > 1 ? chats.page : '' })).toString()
  const at = (path: string) => (query ? `${path}?${query}` : path)
  const stamp = (v: string | null) => (!v ? '' : inputTime(v).slice(0, 10) === today() ? time(v) : shortDate(v))
  return (
    <div className="flex h-[calc(100dvh-57px)] min-h-96">
      <Head title={unread ? `(${unread}) Inbox` : 'Inbox'} />
      {chat && <h1 className="sr-only lg:hidden">Inbox</h1>}
      <section aria-label="Chats" className={cx('flex w-full min-w-0 flex-col border-r border-line bg-surface lg:w-88 lg:shrink-0', chat && 'max-lg:hidden')}>
        <div className="shrink-0 space-y-2 border-b border-line p-3">
          <div className="flex items-center justify-between"><h1 className="text-xl font-bold">Inbox</h1><span className="flex"><Link href="/replies" className="btn-icon" aria-label="Replies the AI suggests" title="Replies the AI suggests"><Sparkles size={19} /></Link><Link href="/inbox/report" className="btn-icon" aria-label="WhatsApp report" title="WhatsApp report"><BarChart3 size={19} /></Link></span></div>
          {!connected && <Note tone="warn">WhatsApp is not connected. {user.admin ? <Link className="font-semibold underline" href="/connections">Connect it now</Link> : 'Ask an admin to connect it.'}</Note>}
          <div className="[&_input]:w-full!"><SearchBox value={filters.q ?? ''} placeholder="Find a chat by name or phone" onSearch={q => go({ ...filters, q })} /></div>
          <Tabs label="Show" value={filters.show ?? 'all'} onChange={show => go({ ...filters, show: show === 'all' ? '' : show })} items={[['all', 'All'], ['unread', `Unread${unread ? ` ${unread}` : ''}`], ['mine', 'Mine']]} />
        </div>
        <div className="min-h-0 flex-1 overflow-y-auto">
          {chats.data.length ? <ul className="divide-y divide-line">{chats.data.map(c => (
            <li key={c.id}><Link href={at(`/inbox/${c.id}`)} only={['chat', 'pulse']} preserveState preserveScroll aria-current={c.id === chat?.id ? 'true' : undefined} className={cx('block px-3 py-2.5', c.id === chat?.id ? 'bg-accent-soft' : 'hover:bg-soft')}>
              <span className="flex items-baseline justify-between gap-2"><span className={cx('min-w-0 truncate', c.unread ? 'font-bold' : 'font-medium')}>{c.name}</span><span className="num shrink-0 text-sm text-muted">{stamp(c.last_message_at)}</span></span>
              <span className="flex items-center justify-between gap-2"><span className={cx('min-w-0 truncate text-sm', c.unread ? 'text-ink' : 'text-muted')}>{c.last_text || 'Campaign message only'}</span>{c.unread > 0 && <span className="num shrink-0 rounded-full bg-brand px-2 text-sm font-semibold text-brand-ink" aria-label={`${c.unread} unread`}>{c.unread}</span>}</span>
              {(c.person || MODE[c.mode] || c.stopped) && <span className="mt-1 flex flex-wrap gap-1.5">{MODE[c.mode] && <Badge tone="info">{MODE[c.mode]}</Badge>}{c.person && <Badge>{c.person}</Badge>}{c.stopped && <Badge tone="bad">Sent STOP</Badge>}</span>}
            </Link></li>))}</ul>
            : <Empty title={filters.q ? 'No chat matches' : filters.show === 'unread' ? 'Everything is read' : 'No chats yet'}>{!filters.q && !filters.show && 'When a customer writes to your WhatsApp number, the chat appears here and a lead is made.'}</Empty>}
          {chats.total > 0 && <Pager of={chats} filters={filters} />}
        </div>
      </section>
      <section aria-label="Conversation" className={cx('min-w-0 flex-1 flex-col', chat ? 'flex' : 'hidden lg:flex')}>
        {chat ? <><ChatHead key={`head${chat.id}`} chat={chat} back={at('/inbox')} /><Conversation key={chat.id} chat={chat} replies={replies} className="flex-1" />{chat.suggested && <div className="max-h-1/2 shrink-0 overflow-y-auto border-t border-line p-3"><SuggestedCard key={chat.suggested.id} turn={chat.suggested} title="Suggested reply" /></div>}</> : <div className="m-auto"><Empty title="Choose a chat" /></div>}
      </section>
    </div>
  )
}
