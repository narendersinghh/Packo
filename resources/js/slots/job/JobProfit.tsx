import { cx, money } from '../../lib'
import { Card } from '../../ui'

export const tab: [string, string] = ['costs', 'Costs']
export const order = 5

export default function JobProfit({ data: p }: { data: any }) {
  const row = (label: string, value: number) => value !== 0 && <div className="flex justify-between"><dt>{label}</dt><dd className="num">{money(value)}</dd></div>
  return (
    <Card title="Profit"><dl className="space-y-1.5">
      <div className="flex justify-between"><dt>{{ invoiced: 'Invoiced, without GST', quoted: 'Quoted, without GST', both: 'Quoted, plus other invoices, without GST' }[p.basis as string] ?? 'No quotation or invoice'}</dt><dd className="num">{money(p.income)}</dd></div>
      {row('Trip expenses', -p.expenses)}{row('Vendors', -p.vendor)}{row('Own people', -p.labour)}{row('Packing material', -p.material)}{p.claims > 0 && row('Damage claims', -p.claims)}
      <div className="flex justify-between border-t border-line pt-2 text-lg font-bold"><dt>{p.profit < 0 ? 'Loss' : 'Profit'}</dt><dd className={cx('num', p.profit < 0 && 'text-bad')}>{money(p.profit)}</dd></div>
      {p.margin != null && <div className="flex justify-between text-sm text-muted"><dt>Margin</dt><dd className="num">{p.margin}%</dd></div>}</dl>
      {p.waiting > 0 && <p className="mt-2 text-sm text-warn">{money(p.waiting)} of expenses is waiting for approval and is not counted.</p>}
      <p className="mt-2 text-sm text-muted">Only managers see this.</p></Card>
  )
}
