import { Head, Link } from '@inertiajs/react'
import { Download } from 'lucide-react'
import { clean, cx, money, useShared } from '../lib'
import { BranchFilter } from '../parts/Branch'
import { ReportTabs } from '../parts/ReportTabs'
import { Card, Empty, go, Page, Pager, Select, Table, Tabs } from '../ui'

const AGES: [string, string][] = [['not_due', 'Not due yet'], ['d0_30', '0 to 30 days'], ['d31_60', '31 to 60 days'], ['d61_90', '61 to 90 days'], ['d90_plus', 'Over 90 days']]
const SPLIT: [string, string][] = [['taxable_paise', 'Taxable value'], ['cgst_paise', 'CGST'], ['sgst_paise', 'SGST'], ['igst_paise', 'IGST'], ['round_off_paise', 'Round off'], ['total_paise', 'Net total']]
const month = (m: string) => new Intl.DateTimeFormat('en-IN', { month: 'long', year: 'numeric' }).format(new Date(`${m}-15`))

export default function MoneyReports({ filters: f, data: d }: { filters: { tab: string; branch: number | null; year: number }; data: any }) {
  const { user } = useShared()
  const set = (p: Record<string, any>) => go({ ...f, ...p })
  const file = (more = '') => `/money-reports/export?${new URLSearchParams(clean(f) as Record<string, string>)}${more}`
  const now = new Date()
  const last = now.getMonth() >= 3 ? now.getFullYear() : now.getFullYear() - 1
  const sum = (k: string) => d.months.reduce((a: number, m: any) => a + m[k], 0)
  return (
    <Page title="Dues and GST" actions={<><Tabs label="Show" value={f.tab} onChange={tab => set({ tab })} items={[['ageing', 'Still to collect'], ['revenue', 'Revenue and GST']]} /><BranchFilter value={f.branch} onChange={branch => set({ branch })} />
      {f.tab === 'revenue' && <Select aria-label="Financial year" className="mt-0! w-auto!" value={f.year} onChange={e => set({ year: e.target.value })}>{[...new Set([f.year, ...Array.from({ length: 6 }, (_, i) => last - i)])].sort((a, b) => b - a).map(y => <option key={y} value={y}>April {y} to March {y + 1}</option>)}</Select>}
      {user.manage && <a className="btn" href={file()}><Download size={16} aria-hidden /> Download CSV</a>}{user.manage && f.tab === 'revenue' && <a className="btn" href={file('&documents=1')}><Download size={16} aria-hidden /> Every document</a>}</>}>
      <Head title="Dues and GST" />
      <ReportTabs value="dues" />
      {f.tab === 'ageing' && <>
        <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-5">{AGES.map(([k, l]) => <div key={k} className="card p-4"><p className="text-sm text-muted">{l}</p><p className={cx('num mt-1 text-lg font-bold', k === 'd90_plus' && d.totals[k] > 0 && 'text-bad')}>{money(d.totals[k])}</p></div>)}</div>
        <Card title={`By customer: ${money(d.totals.total)}`} flush>{d.customers.data.length ? <Table head={<><th className="th">Customer</th><th className="th text-right">Invoices</th>{AGES.map(([k, l]) => <th key={k} className="th text-right">{l}</th>)}<th className="th text-right">Total</th></>}>
          {d.customers.data.map((r: any) => <tr key={r.lead_id}><td className="td"><Link className="link" href={`/leads/${r.lead_id}?tab=billing`}>{r.name}</Link></td><td className="td num text-right">{r.invoices}</td>{AGES.map(([k]) => <td key={k} className="td num text-right">{r[k] ? money(r[k]) : ''}</td>)}<td className="td num text-right font-semibold">{money(r.total)}</td></tr>)}
        </Table> : <Empty title="Nothing is owed" />}<Pager of={d.customers} filters={f} /><p className="px-4 pb-3 text-sm text-muted">Counted from the due date. An invoice due today is in the first late group. Advances that are not on an invoice yet are not taken off.</p></Card></>}
      {f.tab === 'revenue' && <Card flush><Table head={<><th className="th">Month</th><th className="th text-right">Billed</th><th className="th text-right">Credit notes</th>{SPLIT.map(([k, l]) => <th key={k} className="th text-right">{l}</th>)}</>}>
        {d.months.map((m: any) => <tr key={m.month}><td className="td whitespace-nowrap">{month(m.month)}</td><td className="td num text-right">{money(m.billed)}</td><td className="td num text-right">{m.credited ? money(-m.credited) : ''}</td>{SPLIT.map(([k]) => <td key={k} className={cx('td num text-right', k === 'total_paise' && 'font-semibold')}>{money(m[k])}</td>)}</tr>)}
        <tr className="font-bold"><td className="td">Total</td><td className="td num text-right">{money(sum('billed'))}</td><td className="td num text-right">{sum('credited') ? money(-sum('credited')) : ''}</td>{SPLIT.map(([k]) => <td key={k} className="td num text-right">{money(sum(k))}</td>)}</tr>
      </Table><p className="px-4 py-3 text-sm text-muted">Taxable value, GST and the net total are after credit notes. A credit note counts in the month it was issued. Drafts are left out. Tax that the customer pays under reverse charge is not included.</p></Card>}
    </Page>
  )
}
