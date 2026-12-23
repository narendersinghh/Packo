import type { ComponentType } from 'react'

/**
 * Extra panels on the lead and job pages. A file in slots/lead or slots/job has a default component that gets
 * { record, data }, where record is the lead or the job and data comes from the PHP class with the same name in app/Slots.
 * tab: ['key', 'Label'] puts it in that tab of the lead page (a new tab is made when needed). Without a tab it goes in the side column.
 * On the job page, wide: true puts it in the main column. order sorts panels; the default is 50.
 */
interface Slot { default: ComponentType<{ record: any; data: any }>; tab?: [string, string]; wide?: boolean; order?: number }
const load = (files: Record<string, Slot>) => Object.entries(files).map(([path, s]) => ({ name: path.split('/').pop()!.replace('.tsx', ''), ...s })).sort((a, b) => (a.order ?? 50) - (b.order ?? 50))
export const leadSlots = load(import.meta.glob<Slot>('./lead/*.tsx', { eager: true }))
export const jobSlots = load(import.meta.glob<Slot>('./job/*.tsx', { eager: true }))
export type Loaded = (typeof leadSlots)[number]

export const Panels = ({ slots, extras, record }: { slots: Loaded[]; extras: Record<string, any>; record: any }) => <>{slots.map(s => extras[s.name] != null && <s.default key={s.name} record={record} data={extras[s.name]} />)}</>
