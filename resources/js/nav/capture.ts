import { Inbox, Workflow } from 'lucide-react'
import type { NavItem } from './index'

export default [
  { group: 'Manage', href: '/automations', label: 'Automations', icon: Workflow, only: 'manage', after: '/reports' },
  { group: 'Manage', href: '/captured', label: 'Captured leads', icon: Inbox, only: 'manage', after: '/reports' },
] satisfies NavItem[]
