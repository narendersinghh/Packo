import { Link } from '@inertiajs/react'
import { cx, useShared } from '../lib'

const TABS: [string, string, boolean?][] = [['/captured', 'What arrived'], ['/captured/forms', 'Website forms'], ['/captured/sheet', 'Google Sheet', true]]

export default function CaptureTabs({ at }: { at: string }) {
  const { user } = useShared()
  return (
    <nav aria-label="Captured leads" className="mb-4 flex gap-6 overflow-x-auto border-b border-line [scrollbar-width:none]">
      {TABS.filter(t => !t[2] || user.admin).map(([href, label]) => <Link key={href} href={href} aria-current={at === href ? 'page' : undefined} className={cx('-mb-px border-b-3 px-1 py-2.5 font-semibold whitespace-nowrap', at === href ? 'border-accent text-ink' : 'border-transparent text-muted hover:text-ink')}>{label}</Link>)}
    </nav>
  )
}
