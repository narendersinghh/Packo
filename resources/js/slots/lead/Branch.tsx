import { router } from '@inertiajs/react'
import { BranchField } from '../../parts/Branch'
import { Card } from '../../ui'

export const order = 10

export default function Branch({ record, data }: { record: any; data: { branch_id: number | null } }) {
  return <Card title="Branch"><div className="-mt-2"><BranchField label="Handled by" hint="Its open job moves with it." value={data.branch_id} onChange={branch_id => router.post(`/leads/${record.id}/branch`, { branch_id }, { preserveScroll: true, preserveState: true })} /></div></Card>
}
