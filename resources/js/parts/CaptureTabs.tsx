import { useShared } from '../lib'
import { TabLinks } from '../ui'

export default function CaptureTabs({ at }: { at: string }) {
  const { user } = useShared()
  return <TabLinks label="Captured leads" at={at} items={[['/captured', 'What arrived'], ['/captured/forms', 'Website forms'], ...(user.admin ? [['/captured/sheet', 'Google Sheet'] as [string, string]] : [])]} />
}
