import { useShared } from '../lib'
import { Field, Select } from '../ui'

/** Both show nothing while the company has no branches. */
export function BranchFilter({ value, onChange }: { value?: string | number | null; onChange: (v: string) => void }) {
  const { branches } = useShared().lookups
  if (!branches?.length) return null
  return <Select aria-label="Branch" className="mt-0! w-auto!" value={value ?? ''} onChange={e => onChange(e.target.value)}><option value="">All branches</option>{branches.map(b => <option key={b.id} value={b.id}>{b.name}</option>)}</Select>
}

export function BranchField({ value, onChange, disabled, error, hint, label = 'Bill from' }: { value: number | null; onChange: (id: number | null) => void; disabled?: boolean; error?: string; hint?: string; label?: string }) {
  const { branches } = useShared().lookups
  if (!branches?.length) return null
  return <Field label={label} error={error} hint={hint}><Select disabled={disabled} value={value ?? ''} onChange={e => onChange(+e.target.value || null)}><option value="">Main office</option>{branches.filter(b => b.active || b.id === value).map(b => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field>
}

/** The state that decides between CGST with SGST and IGST. */
export const useHomeState = (branch: number | null) => { const { lookups, company } = useShared(); return (branch && lookups.branches?.find(b => b.id === branch)?.state_code) || company.state }
