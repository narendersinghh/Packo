import { router } from '@inertiajs/react'
import { Card, Check } from '../../ui'

export const tab: [string, string] = ['billing', 'Job and billing']
export const order = 30

export default function Reminders({ record, data }: { record: any; data: { off: boolean } }) {
  return <Card title="Payment reminders"><Check label="Remind this customer about unpaid invoices" checked={!data.off} onChange={e => router.post(`/leads/${record.id}/reminders`, { off: !e.target.checked }, { preserveScroll: true, preserveState: true })} /></Card>
}
