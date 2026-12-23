import { Inbox, Megaphone, Workflow } from 'lucide-react'
import type { NavItem } from './index'

export default [
  { group: 'Manage', href: '/automations', label: 'Automations', icon: Workflow, only: 'manage', after: '/reports' },
  { group: 'Manage', href: '/captured', label: 'Captured leads', icon: Inbox, only: 'manage', after: '/reports' },
  { group: 'Manage', href: '/ad-report', label: 'Ad report', icon: Megaphone, after: '/reports' },
] satisfies NavItem[]
