import { Link, router, usePage } from '@inertiajs/react'
import { Copy, LogOut, Menu, Moon, Plus, Search, Sun, X } from 'lucide-react'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import { cx, useShared, type Lead } from './lib'
import { NAV } from './nav'
import Guard from './parts/Guard'
import LeadForm from './parts/LeadForm'
import { CompanyTag, PackoLogo } from './parts/Logo'
import { Modal, Note } from './ui'

/** The strip shows the groups; the menu next to it shows the pages of one group. */
const tool = 'grid size-10 place-items-center rounded-lg text-strip-ink hover:bg-white/10'

function MainMenu({ top, foot, tools }: { top: ReactNode; foot: ReactNode; tools: ReactNode }) {
  const { user, dueTasks } = useShared()
  const { url } = usePage()
  const [path, query = ''] = url.split('?')
  const [looking, setLooking] = useState<string | null>(null)
  useEffect(() => setLooking(null), [url])
  const groups = NAV.map(g => ({ ...g, items: g.items.filter(i => !i.only || user[i.only]) })).filter(g => g.items.length)
  // The longest address that fits is the open page: /reports/calls and not /reports.
  const here = groups.flatMap(g => g.items.map(i => ({ g, i }))).filter(({ i }) => { const [p, q] = i.href.split('?'); return (path === p || (p !== '/' && path.startsWith(`${p}/`)) || i.also?.some(a => path.startsWith(a))) && (!q || query.includes(q)) }).sort((a, b) => b.i.href.length - a.i.href.length)[0]
  const last = useRef('Home')
  if (here) last.current = here.g.group
  const open = groups.find(g => g.group === (looking ?? last.current)) ?? groups[0]
  return <>
    <div className="flex w-18 flex-col bg-strip py-2"><nav aria-label="Groups" className="flex min-h-0 flex-1 flex-col gap-0.5 overflow-y-auto px-1.5 [scrollbar-width:none]">
      {groups.map(g => <button key={g.group} type="button" aria-pressed={g === open} aria-controls="menu" onClick={() => setLooking(g.group)}
        className={cx('relative flex min-h-13 shrink-0 flex-col items-center justify-center gap-0.5 rounded-lg text-xs font-medium', g === open ? 'bg-accent text-accent-ink' : 'text-strip-ink hover:bg-white/10')}>
        <g.icon size={20} aria-hidden />{g.group}{g.group === 'Home' && dueTasks > 0 && <span aria-hidden className="absolute top-1.5 right-3 size-2 rounded-full bg-accent ring-2 ring-strip" />}</button>)}
    </nav>{tools}</div>
    <div className="flex w-50 flex-col border-r border-line bg-surface">{top}<nav id="menu" aria-label={open.group} className="min-h-0 flex-1 overflow-y-auto px-2 py-2">
      <p className="px-2.5 pb-1 text-sm text-muted">{open.title ?? open.group}</p>
      {open.items.map(i => <Link key={i.href} href={i.href} prefetch="hover" cacheFor={5000} aria-current={here?.i === i ? 'page' : undefined} onClick={() => setLooking(null)}
        className={cx('flex min-h-10 items-center gap-2.5 rounded-lg px-2.5 font-medium', here?.i === i ? 'bg-accent-soft text-brand-text' : 'hover:bg-soft')}>
        <i.icon size={18} aria-hidden className="shrink-0" /> <span className="min-w-0">{i.label}</span>
        {i.href === '/tasks' && dueTasks > 0 && <span className="num ml-auto rounded-md bg-warn-soft px-1.5 text-sm text-warn" aria-label={`${dueTasks} due`}>{dueTasks}</span>}</Link>)}
    </nav>{foot}</div>
  </>
}

function Progress() {
  const [on, setOn] = useState(false)
  useEffect(() => {
    let t: ReturnType<typeof setTimeout>
    const a = router.on('start', () => { t = setTimeout(() => setOn(true), 200) })
    const b = router.on('finish', () => { clearTimeout(t); setOn(false) })
    return () => { a(); b(); clearTimeout(t) }
  }, [])
  return on ? <div role="progressbar" aria-label="Loading" className="fixed inset-x-0 top-0 z-50 h-1 animate-pulse bg-accent" /> : null
}

function QuickSearch() {
  const [q, setQ] = useState('')
  const [hits, setHits] = useState<Pick<Lead, 'id' | 'number' | 'name' | 'phone' | 'pickup_city' | 'drop_city'>[] | null>(null)
  const box = useRef<HTMLDivElement>(null)
  useEffect(() => {
    if (q.trim().length < 2) { setHits(null); return }
    const c = new AbortController()
    const t = setTimeout(() => fetch(`/leads/search?q=${encodeURIComponent(q.trim())}`, { headers: { Accept: 'application/json' }, signal: c.signal }).then(r => (r.ok ? r.json() : null)).then(setHits).catch(() => {}), 220)
    return () => { clearTimeout(t); c.abort() }
  }, [q])
  useEffect(() => {
    const close = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setHits(null) }
    document.addEventListener('click', close)
    return () => document.removeEventListener('click', close)
  }, [])
  const pick = () => { setQ(''); setHits(null) }
  return (
    <div ref={box} className="relative min-w-0 flex-1 sm:max-w-sm">
      <Search size={17} aria-hidden className="pointer-events-none absolute top-3 left-3 text-muted" />
      <input type="search" aria-label="Find a lead" placeholder="Find a name or phone" value={q} onChange={e => setQ(e.target.value)} onKeyDown={e => e.key === 'Escape' && pick()} className="input mt-0! pl-9!" />
      {hits && (
        <ul className="absolute inset-x-0 top-full z-40 mt-1 max-h-96 overflow-y-auto rounded-xl border border-line bg-surface p-1 shadow-lg">
          {hits.map(l => <li key={l.id}><Link href={`/leads/${l.id}`} onClick={pick} className="block rounded-lg px-3 py-2 hover:bg-soft focus:bg-soft"><span className="font-medium">{l.name}</span> <span className="num text-muted">{l.phone}</span>
            <span className="block text-sm text-muted">#{l.number} {[l.pickup_city, l.drop_city].filter(Boolean).join(' to ')}</span></Link></li>)}
          {!hits.length && <li className="px-3 py-2 text-muted">No lead matches.</li>}
        </ul>
      )}
    </div>
  )
}

function Flash() {
  const { flash } = useShared()
  const [shown, setShown] = useState(flash)
  const [copied, setCopied] = useState(false)
  useEffect(() => {
    setShown(flash); setCopied(false)
    if (!flash.success || flash.link) return
    const t = setTimeout(() => setShown({}), 5000)
    return () => clearTimeout(t)
  }, [flash])
  if (shown.link) return (
    <Modal title="Private link" onClose={() => setShown({})} footer={<><button className="btn" onClick={() => setShown({})}>Done</button>
      <button className="btn-primary" onClick={() => navigator.clipboard.writeText(shown.link!).then(() => setCopied(true))}><Copy size={16} aria-hidden /> {copied ? 'Copied' : 'Copy link'}</button></>}>
      <p>{shown.success ?? 'Send this link to the customer. It is shown only once; you can make a new one any time.'}</p>
      <input readOnly aria-label="Link" value={shown.link} onFocus={e => e.target.select()} className="input mt-3!" />
    </Modal>
  )
  const text = shown.error ?? shown.success
  return text ? (
    <div role={shown.error ? 'alert' : 'status'} className="fixed inset-x-4 bottom-4 z-50 mx-auto max-w-lg shadow-lg">
      <Note tone={shown.error ? 'bad' : 'good'} className="flex items-start justify-between gap-3 border border-line"><span>{text}</span><button className="-my-1.5 -mr-2 grid size-9 shrink-0 place-items-center rounded-lg" aria-label="Close message" onClick={() => setShown({})}><X size={18} /></button></Note>
    </div>
  ) : null
}

export default function Layout({ children }: { children: ReactNode }) {
  const { user, company, practice } = useShared()
  const { url } = usePage()
  const [menu, setMenu] = useState(false)
  const [adding, setAdding] = useState(false)
  const [dark, setDark] = useState(() => document.documentElement.classList.contains('dark'))
  useEffect(() => { document.documentElement.dataset.corners = company.theme.corners }, [company.theme.corners])
  useEffect(() => { setMenu(false); setAdding(false) }, [url.split('?')[0]])
  const flip = () => { document.documentElement.classList.toggle('dark', !dark); localStorage.theme = dark ? 'light' : 'dark'; setDark(!dark) }
  const path = url.split('?')[0]

  return (
    <div className="flex min-h-dvh">
      <Progress />
      <a href="#main" className="btn-primary fixed top-2 left-2 z-50 -translate-y-20 focus:translate-y-0">Skip to content</a>
      {menu && <button aria-label="Close menu" className="fixed inset-0 z-30 bg-black/45 lg:hidden" onClick={() => setMenu(false)} />}
      <aside className={cx('fixed inset-y-0 left-0 z-40 flex lg:sticky lg:top-0 lg:h-dvh lg:visible lg:translate-x-0', menu ? 'visible' : 'invisible -translate-x-full')}>
        <MainMenu
          tools={<div className="flex shrink-0 flex-col items-center border-t border-white/15 pt-1.5">
            <button className={tool} onClick={flip} aria-label={dark ? 'Use light colours' : 'Use dark colours'} title={dark ? 'Use light colours' : 'Use dark colours'}>{dark ? <Sun size={19} /> : <Moon size={19} />}</button>
            <button className={tool} onClick={() => router.post('/logout')} aria-label="Sign out" title="Sign out"><LogOut size={19} /></button></div>}
          top={<div className="shrink-0 border-b border-line p-3"><Link href="/" className="block"><PackoLogo /></Link><CompanyTag name={company.name} logo={company.theme.logo} className="mt-2" /></div>}
          foot={<div className="shrink-0 border-t border-line px-3 py-2">
            {/* Only on your own computer, see practice/PracticeProvider.php */}
            {practice && user.admin ? <a href="/practice" className="btn mb-1.5 w-full">Practice accounts</a> : null}
            <p className="truncate px-1 font-medium" title={user.name}>{user.name}</p>
            <label className="flex min-h-10 items-center gap-2 px-1 text-sm text-muted lg:min-h-8"><input type="checkbox" className="size-4 accent-brand" checked={user.available} onChange={e => router.post('/availability', { available: e.target.checked }, { preserveScroll: true })} /> Takes new leads</label></div>} />
      </aside>
      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-20 flex items-center gap-2 border-b border-line bg-surface px-3 py-2 sm:px-6">
          <button className="btn-icon lg:hidden" aria-label="Open menu" aria-expanded={menu} onClick={() => setMenu(true)}><Menu size={21} /></button>
          <QuickSearch />
          <button className="btn-accent ml-auto" onClick={() => setAdding(true)}><Plus size={18} aria-hidden /><span className="max-sm:sr-only">New lead</span></button>
        </header>
        <main id="main" className="flex-1"><Guard page={path}>{children}</Guard></main>
      </div>
      {adding && <LeadForm onClose={() => setAdding(false)} />}
      <Flash />
    </div>
  )
}
