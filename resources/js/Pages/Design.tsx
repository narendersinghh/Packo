import { Head, useForm } from '@inertiajs/react'
import { CheckSquare, House, Users } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { applyTheme, cx, loadFonts, useShared, type Look } from '../lib'
import { CompanyTag, PackoLogo } from '../parts/Logo'
import { Badge, Card, Field, Input, Note, Page, Select, Tabs } from '../ui'

interface Font { key: string; name: string; css: string; hindi: boolean }
const HEX = /^#[0-9a-f]{6}$/i
const SETS: [string, string | null, string | null, string | null][] = [
  ['Packo', null, null, null], ['Royal blue', '#1d4ed8', '#fbbf24', '#172554'], ['Signal red', '#c81e1e', '#facc15', null], ['Forest', '#166534', '#f59e0b', '#14342a'],
  ['Orange', '#c2410c', '#fde047', '#1f2937'], ['Purple', '#6d28d9', '#f9a8d4', null], ['Navy', '#1e3a8a', '#38bdf8', '#0f1c3f'], ['Black', '#1f2937', '#fbbf24', '#111827'],
]

function Colour({ label, hint, value, fallback, reset, error, onChange }: { label: string; hint: string; value: string | null; fallback: string; reset: string; error?: string; onChange: (v: string | null) => void }) {
  const [text, setText] = useState(value ?? '')
  useEffect(() => setText(value ?? ''), [value])
  return (
    <div className="flex items-start gap-3">
      <input type="color" aria-label={`Pick: ${label}`} className="mt-6 h-10 w-14 shrink-0 cursor-pointer rounded-lg border border-line bg-surface p-1" value={value ?? fallback} onChange={e => onChange(e.target.value)} />
      <Field label={label} hint={hint} error={error} className="min-w-0 flex-1"><Input value={text} placeholder={reset} maxLength={7} spellCheck={false}
        onChange={e => { const v = e.target.value.trim(); setText(v); if (HEX.test(v)) onChange(v.toLowerCase()); else if (!v) onChange(null) }} onBlur={() => setText(value ?? '')} /></Field>
    </div>
  )
}

/** A small copy of the real screens, drawn with the choices that are not saved yet. */
function Preview({ look, fonts, name, logo, dark }: { look: Look; fonts: Font[]; name: string; logo: string | null; dark: boolean }) {
  const box = useRef<HTMLDivElement>(null)
  const css = (key: string) => fonts.find(f => f.key === key)!.css
  useEffect(() => applyTheme({ ...look, fontCss: css(look.font), headingCss: css(look.heading) }, box.current!), [look, fonts])
  const item = (Icon: typeof House, label: string, on?: boolean) => <span className={cx('flex min-h-9 items-center gap-2.5 rounded-lg px-2.5 text-sm font-medium', on && 'bg-accent-soft text-brand-text')}><Icon size={16} aria-hidden /> {label}</span>
  return (
    <div ref={box} aria-label="Preview" role="group" className={cx('preview @container overflow-hidden rounded-xl border border-line bg-page font-sans text-ink', dark ? 'dark' : 'light')}>
      <div className="flex flex-col @lg:flex-row">
        <div className="menu border-line bg-surface p-3 border-b @lg:w-56 @lg:shrink-0 @lg:border-r @lg:border-b-0"><PackoLogo /><CompanyTag name={name || 'Your company'} logo={logo} className="my-3" />{item(House, 'Dashboard', true)}{item(Users, 'Leads')}{item(CheckSquare, 'Tasks')}</div>
        <div className="min-w-0 flex-1 space-y-3 p-4">
          <h3 className="text-xl font-bold">Good morning</h3>
          <div className="card p-3.5"><p className="text-sm text-muted">Quotation for a 2 BHK move</p><p className="num text-2xl font-bold">₹24,190</p><p className="mt-1.5 flex flex-wrap gap-2"><Badge tone="good">Accepted</Badge><span className="link">Open job</span></p></div>
          <p className="flex flex-wrap gap-2"><span className="btn-primary">Save</span><span className="btn-accent">New lead</span><span className="btn">Cancel</span></p>
          <p className="text-sm">घर का सामान सुरक्षित पहुँचेगा। Your goods arrive safely.</p>
        </div>
      </div>
    </div>
  )
}

export default function Design({ brand, fonts }: { brand: Look; fonts: Font[] }) {
  const { company } = useShared()
  const f = useForm<Look & { name: string; logo: File | null; remove_logo: boolean }>({ ...brand, name: company.name, logo: null, remove_logo: false })
  const [dark, setDark] = useState('light')
  const [picked, setPicked] = useState<string | null>(null)
  useEffect(() => { loadFonts() }, [])
  useEffect(() => { if (!f.data.logo) { setPicked(null); return } const u = URL.createObjectURL(f.data.logo); setPicked(u); return () => URL.revokeObjectURL(u) }, [f.data.logo])
  const d = f.data
  const look = useMemo(() => ({ color: d.color, accent: d.accent, menu: d.menu, font: d.font, heading: d.heading, corners: d.corners, look: d.look }), [d.color, d.accent, d.menu, d.font, d.heading, d.corners, d.look])
  const logo = picked ?? (d.remove_logo ? null : company.theme.logo)
  const save = () => f.post('/design', { preserveScroll: true, forceFormData: true, onSuccess: () => { f.setData(x => ({ ...x, logo: null, remove_logo: false })) } })
  const fontList = fonts.map(x => <option key={x.key} value={x.key}>{x.name}{x.hindi && x.key !== 'system' ? ' (with Hindi)' : ''}</option>)
  const pick = (key: 'corners' | 'look', items: [string, string][]) => <Tabs label={key} value={d[key]} onChange={v => f.setData(key, v)} items={items} />
  return (
    <Page title="Design" note="Make Packo look like your company. The Packo logo stays at the top, with your name and logo below it." actions={<button className="btn-primary" disabled={f.processing} onClick={save}>Save design</button>}>
      <Head title="Design" />
      {f.hasErrors && <Note tone="bad" className="mb-4">{Object.values(f.errors)[0]}</Note>}
      <div className="grid items-start gap-4 lg:grid-cols-[1fr_22rem] xl:grid-cols-2">
        <div className="space-y-4">
          <Card title="Your company"><div className="space-y-4">
            <Field label="Company name" error={f.errors.name}><Input maxLength={120} value={d.name} onChange={e => f.setData('name', e.target.value)} /></Field>
            <Field label="Logo" hint="PNG, JPG or WebP, up to 4 MB. A PNG with a see-through background looks best." error={f.errors.logo}><Input type="file" accept="image/png,image/jpeg,image/webp" onChange={e => f.setData(x => ({ ...x, logo: e.target.files?.[0] ?? null, remove_logo: false }))} /></Field>
            {logo && <div className="flex items-center gap-4"><img src={logo} alt="Your logo" className="h-16 max-w-48 rounded-lg border border-line bg-white object-contain p-1.5" /><button className="link text-sm" onClick={() => f.setData(x => ({ ...x, logo: null, remove_logo: true }))}>Remove logo</button></div>}
          </div></Card>
          <Card title="Colours"><div className="space-y-4">
            <div className="flex flex-wrap gap-2" role="group" aria-label="Ready-made colours">{SETS.map(([label, color, accent, menu]) => { const on = d.color === color && d.accent === accent && d.menu === menu; return <button key={label} type="button" aria-pressed={on} className={cx('btn', on && 'border-brand! bg-brand-soft!')} onClick={() => f.setData(x => ({ ...x, color, accent, menu }))}><span aria-hidden className="flex overflow-hidden rounded-full border border-line">{[menu ?? '#ffffff', color ?? '#5a2d17', accent ?? '#ffc21a'].map((c, i) => <span key={i} className="h-4 w-2.5" style={{ background: c }} />)}</span>{label}</button> })}</div>
            <Colour label="Main colour" hint="Buttons, links and headings on PDFs" value={d.color} fallback="#5a2d17" reset="Packo chocolate" error={f.errors.color} onChange={v => f.setData('color', v)} />
            <Colour label="Accent colour" hint="Highlights and the New lead button" value={d.accent} fallback="#ffc21a" reset="Packo yellow" error={f.errors.accent} onChange={v => f.setData('accent', v)} />
            <Colour label="Side menu colour" hint="Leave empty for a plain menu" value={d.menu} fallback="#ffffff" reset="Plain" error={f.errors.menu} onChange={v => f.setData('menu', v)} />
            <p className="text-sm text-muted">Packo picks black or white text, and lighter or darker shades, so that everything stays easy to read.</p>
          </div></Card>
          <Card title="Fonts and shape"><div className="grid gap-4 sm:grid-cols-2">
            <Field label="Headings" error={f.errors.heading}><Select value={d.heading} onChange={e => f.setData('heading', e.target.value)}>{fontList}</Select></Field>
            <Field label="Text" error={f.errors.font} hint="Hindi shows in every font. Those marked have matching Hindi letters."><Select value={d.font} onChange={e => f.setData('font', e.target.value)}>{fontList}</Select></Field>
            <div><p className="mb-1.5 text-sm font-medium">Corners</p>{pick('corners', [['square', 'Square'], ['soft', 'Soft'], ['round', 'Round']])}</div>
            <div><p className="mb-1.5 text-sm font-medium">Start in</p>{pick('look', [['light', 'Light'], ['dark', 'Dark'], ['auto', 'Same as device']])}<p className="mt-1 text-sm text-muted">Each person can still switch for themselves.</p></div>
          </div></Card>
        </div>
        <Card title="Preview" className="lg:sticky lg:top-18" actions={<Tabs label="Preview in" value={dark} onChange={setDark} items={[['light', 'Light'], ['dark', 'Dark']]} />}>
          <Preview look={look} fonts={fonts} name={d.name} logo={logo} dark={dark === 'dark'} />
          <p className="mt-3 text-sm text-muted">Your customers see your logo, colours and fonts on the online quotation. PDFs use your logo and main colour.</p>
        </Card>
      </div>
    </Page>
  )
}
