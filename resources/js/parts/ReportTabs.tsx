import { router } from '@inertiajs/react'
import { Tabs } from '../ui'
import { useShared } from '../lib'

/** The way between all reports, so the menu needs only one entry for them. */
export function ReportTabs({ value, period }: { value: 'leads' | 'calls' | 'ads' | 'money' | 'dues' | 'profit'; period?: string }) {
  const { user } = useShared()
  const items: [string, string][] = [['leads', 'Leads'], ['calls', 'Calls'], ['ads', 'Ads'], ['money', 'Money'], ['dues', 'Dues and GST'], ...(user.manage ? [['profit', 'Profit'] as [string, string]] : [])]
  const at: Record<string, string> = { calls: '/reports/calls', ads: '/ad-report', dues: '/money-reports', profit: '/profit' }
  const open = (t: string) => t !== value && router.get(at[t] ?? '/reports', { ...(at[t] ? {} : { tab: t }), ...(period && !['dues', 'profit'].includes(t) ? { period } : {}) })
  return <div className="lg:hidden"><Tabs sections label="Report" value={value} onChange={open} items={items} /></div>
}
