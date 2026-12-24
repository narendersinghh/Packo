import { Link } from '@inertiajs/react'
import { cx, useShared } from '../lib'
import { Strip } from '../ui'

const TABS: [string, string, boolean?][] = [['/captured', 'What arrived'], ['/captured/forms', 'Website forms'], ['/captured/sheet', 'Google Sheet', true]]

export default function CaptureTabs({ at }: { at: string }) {
  const { user } = useShared()
  return (
    <Strip aria-label="Captured leads" className="mb-4 gap-6 border-b border-line">
      {TABS.filter(t => !t[2] || user.admin).map(([href, label]) => <Link key={href} href={href} aria-current={at === href ? 'page' : undefined} className={cx('border-b-3 px-1 py-2.5 font-semibold whitespace-nowrap', at === href ? 'border-accent text-ink' : 'border-transparent text-muted hover:text-ink')}>{label}</Link>)}
    </Strip>
  )
}
