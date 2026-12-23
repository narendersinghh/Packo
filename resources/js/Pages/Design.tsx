import { Head, useForm } from '@inertiajs/react'
import { CheckSquare, House, Users } from 'lucide-react'
import { useEffect, useState } from 'react'
import { cx, useShared, type Look } from '../lib'
import { CompanyTag, PackoLogo } from '../parts/Logo'
import { Badge, Card, Field, Input, Note, Page, Tabs } from '../ui'

/** A small copy of the real screens, drawn with the choices that are not saved yet. */
function Preview({ corners, name, logo, dark }: { corners: string; name: string; logo: string | null; dark: boolean }) {
  const item = (Icon: typeof House, label: string, on?: boolean) => <span className={cx('flex min-h-9 items-center gap-2.5 rounded-lg px-2.5 text-sm font-medium', on && 'bg-accent-soft text-brand-text')}><Icon size={16} aria-hidden /> {label}</span>
  return (
    <div data-corners={corners} aria-label="Preview" role="group" className={cx('@container overflow-hidden rounded-xl border border-line bg-page text-ink', dark ? 'dark' : 'light')}>
      <div className="flex flex-col @lg:flex-row">
        <div className="border-b border-line bg-surface p-3 @lg:w-56 @lg:shrink-0 @lg:border-r @lg:border-b-0"><PackoLogo /><CompanyTag name={name || 'Your company'} logo={logo} className="my-3" />{item(House, 'Dashboard', true)}{item(Users, 'Leads')}{item(CheckSquare, 'Tasks')}</div>
        <div className="min-w-0 flex-1 space-y-3 p-4">
          <h3 className="text-xl font-bold">Good morning</h3>
          <div className="card p-3.5"><p className="text-sm text-muted">Quotation for a 2 BHK move</p><p className="num text-2xl font-bold">₹24,190</p><p className="mt-1.5 flex flex-wrap gap-2"><Badge tone="good">Accepted</Badge><span className="link">Open job</span></p></div>
          <p className="flex flex-wrap gap-2"><span className="btn-primary">Save</span><span className="btn-accent">New lead</span><span className="btn">Cancel</span></p>
        </div>
      </div>
    </div>
  )
}

export default function Design({ brand }: { brand: Look }) {
  const { company } = useShared()
  const f = useForm<Look & { name: string; logo: File | null; remove_logo: boolean }>({ ...brand, name: company.name, logo: null, remove_logo: false })
  const [dark, setDark] = useState('light')
  const [picked, setPicked] = useState<string | null>(null)
  useEffect(() => { if (!f.data.logo) { setPicked(null); return } const u = URL.createObjectURL(f.data.logo); setPicked(u); return () => URL.revokeObjectURL(u) }, [f.data.logo])
  const d = f.data
  const logo = picked ?? (d.remove_logo ? null : company.theme.logo)
  const save = () => f.post('/design', { preserveScroll: true, forceFormData: true, onSuccess: () => { f.setData(x => ({ ...x, logo: null, remove_logo: false })) } })
  return (
    <Page title="Design" note="The Packo logo stays at the top, with your company's name and logo below it." actions={<button className="btn-primary" disabled={f.processing} onClick={save}>Save design</button>}>
      <Head title="Design" />
      {f.hasErrors && <Note tone="bad" className="mb-4">{Object.values(f.errors)[0]}</Note>}
      <div className="grid items-start gap-4 lg:grid-cols-[1fr_22rem] xl:grid-cols-2">
        <div className="space-y-4">
          <Card title="Your company"><div className="space-y-4">
            <Field label="Company name" error={f.errors.name}><Input maxLength={120} value={d.name} onChange={e => f.setData('name', e.target.value)} /></Field>
            <Field label="Logo" hint="PNG, JPG or WebP, up to 4 MB. A PNG with a see-through background looks best." error={f.errors.logo}><Input type="file" accept="image/png,image/jpeg,image/webp" onChange={e => f.setData(x => ({ ...x, logo: e.target.files?.[0] ?? null, remove_logo: false }))} /></Field>
            {logo && <div className="flex items-center gap-4"><img src={logo} alt="Your logo" className="h-16 max-w-48 rounded-lg border border-line bg-white object-contain p-1.5" /><button className="link text-sm" onClick={() => f.setData(x => ({ ...x, logo: null, remove_logo: true }))}>Remove logo</button></div>}
          </div></Card>
          <Card title="Screen"><div className="grid gap-4 sm:grid-cols-2">
            <div><p className="mb-1.5 text-sm font-medium">Corners</p><Tabs label="Corners" value={d.corners} onChange={v => f.setData('corners', v)} items={[['square', 'Square'], ['soft', 'Soft'], ['round', 'Round']]} /></div>
            <div><p className="mb-1.5 text-sm font-medium">Start in</p><Tabs label="Start in" value={d.look} onChange={v => f.setData('look', v)} items={[['light', 'Light'], ['dark', 'Dark'], ['auto', 'Same as device']]} /><p className="mt-1 text-sm text-muted">Each person can still switch for themselves.</p></div>
          </div></Card>
        </div>
        <Card title="Preview" className="lg:sticky lg:top-18" actions={<Tabs label="Preview in" value={dark} onChange={setDark} items={[['light', 'Light'], ['dark', 'Dark']]} />}>
          <Preview corners={d.corners} name={d.name} logo={logo} dark={dark === 'dark'} />
          <p className="mt-3 text-sm text-muted">Your customers see your name and logo on the online quotation and on every PDF.</p>
        </Card>
      </div>
    </Page>
  )
}
