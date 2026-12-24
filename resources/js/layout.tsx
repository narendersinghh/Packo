import { Link, router, usePage } from '@inertiajs/react'
import { BarChart3, CalendarDays, CheckSquare, ChevronDown, ClipboardList, Copy, FileText, History, House, LogOut, Menu, Moon, Palette, Plus, Search, Settings, ShieldCheck, Sun, Truck, Users, UsersRound, Wallet, X } from 'lucide-react'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import { cx, useShared, type Lead } from './lib'
import { extraNav } from './nav'
import Guard from './parts/Guard'
import LeadForm from './parts/LeadForm'
import { CompanyTag, PackoLogo } from './parts/Logo'
import { Modal, Note } from './ui'

const NAV: { group: string; items: [string, string, typeof House, ('admin' | 'manage' | undefined)?][] }[] = [
  { group: 'Work', items: [['/', 'Dashboard', House], ['/leads', 'Leads', Users], ['/tasks', 'Tasks', CheckSquare], ['/calendar', 'Calendar', CalendarDays]] },
  { group: 'Moving', items: [['/quotations', 'Quotations', ClipboardList], ['/jobs', 'Jobs', Truck]] },
  { group: 'Money', items: [['/invoices', 'Invoices', FileText], ['/payments', 'Payments', Wallet]] },
  { group: 'Manage', items: [['/reports', 'Reports', BarChart3], ['/team', 'Team', UsersRound, 'admin'], ['/design', 'Design', Palette, 'admin'], ['/settings', 'Settings', Settings, 'admin'], ['/logs', 'Logs', History, 'admin']] },
]

for (const x of extraNav) {
  const items = NAV.find(g => g.group === x.group)!.items
  const at = items.findIndex(i => i[0] === x.after)
  items.splice(at < 0 ? items.length : at + 1, 0, [x.href, x.label, x.icon, x.only])
}

/** All pages by group. A group can be closed, and stays so on this device; the group of the open page always shows. */
function MainMenu({ active }: { active: (href: string) => boolean }) {
  const { user, dueTasks } = useShared()
  const [closed, setClosed] = useState<string[]>(() => { try { return JSON.parse(localStorage.closedMenu ?? '[]') } catch { return [] } })
  const flip = (g: string) => { const next = closed.includes(g) ? closed.filter(x => x !== g) : [...closed, g]; localStorage.closedMenu = JSON.stringify(next); setClosed(next) }
  const nav = useRef<HTMLElement>(null)
  const { url } = usePage()
  // The list is longer than most screens: keep the open page in sight.
  useEffect(() => { nav.current?.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest' }) }, [url.split('?')[0]])
  return (
    <nav ref={nav} aria-label="Main" className="min-h-0 flex-1 overflow-y-auto border-t border-line px-2.5 py-2">
      {NAV.map(g => {
        const items = g.items.filter(i => !i[3] || user[i[3]])
        const here = items.some(i => active(i[0]))
        const open = here || !closed.includes(g.group)
        return (
          <div key={g.group} className="mb-1.5">
            <button type="button" aria-expanded={open} disabled={here} onClick={() => flip(g.group)} className="flex min-h-10 w-full items-center justify-between rounded-lg px-2.5 text-sm text-muted opacity-100! enabled:hover:bg-soft enabled:hover:text-ink disabled:cursor-default lg:min-h-8">{g.group}{!here && <ChevronDown size={16} aria-hidden className={cx(!open && '-rotate-90')} />}</button>
            {open && items.map(([href, label, Icon]) => (
              <Link key={href} href={href} prefetch="hover" cacheFor={5000} aria-current={active(href) ? 'page' : undefined}
                className={cx('flex min-h-10 items-center gap-3 rounded-lg px-2.5 font-medium lg:min-h-9', active(href) ? 'bg-accent-soft text-brand-text' : 'hover:bg-soft')}>
                <Icon size={18} aria-hidden /> {label}
                {href === '/tasks' && dueTasks > 0 && <span className="num ml-auto rounded-md bg-warn-soft px-1.5 text-sm text-warn" aria-label={`${dueTasks} due`}>{dueTasks}</span>}
              </Link>
            ))}
          </div>
        )
      })}
    </nav>
  )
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
  const active = (href: string) => (href === '/' ? path === '/' : path === href || path.startsWith(`${href}/`))

  return (
    <div className="flex min-h-dvh">
      <Progress />
      <a href="#main" className="btn-primary fixed top-2 left-2 z-50 -translate-y-20 focus:translate-y-0">Skip to content</a>
      {menu && <button aria-label="Close menu" className="fixed inset-0 z-30 bg-black/45 lg:hidden" onClick={() => setMenu(false)} />}
      <aside className={cx('fixed inset-y-0 left-0 z-40 flex w-60 flex-col border-r border-line bg-surface lg:sticky lg:top-0 lg:h-dvh lg:visible lg:translate-x-0', menu ? 'visible' : 'invisible -translate-x-full')}>
        <Link href="/" className="shrink-0 px-4 pt-4"><PackoLogo /></Link>
        <CompanyTag name={company.name} logo={company.theme.logo} className="mx-4 my-3 shrink-0" />
        <MainMenu active={active} />
        <div className="shrink-0 border-t border-line px-3 py-2">
          {/* Only on your own computer, see practice/PracticeProvider.php */}
          {practice && user.admin ? <a href="/practice" className="btn mb-1 w-full">Practice accounts</a> : null}
          <div className="flex items-center">
            <p className="min-w-0 flex-1 truncate px-1 font-medium" title={user.name}>{user.name}</p>
            <Link href="/security" className="btn-icon" aria-label="Security and password" title="Security and password"><ShieldCheck size={19} /></Link>
            <button className="btn-icon" onClick={flip} aria-label={dark ? 'Use light colours' : 'Use dark colours'} title={dark ? 'Use light colours' : 'Use dark colours'}>{dark ? <Sun size={19} /> : <Moon size={19} />}</button>
            <button className="btn-icon" onClick={() => router.post('/logout')} aria-label="Sign out" title="Sign out"><LogOut size={19} /></button>
          </div>
          <label className="flex min-h-10 items-center gap-2 px-1 text-sm text-muted lg:min-h-8"><input type="checkbox" className="size-4 accent-brand" checked={user.available} onChange={e => router.post('/availability', { available: e.target.checked }, { preserveScroll: true })} /> Available for new leads</label>
        </div>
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
