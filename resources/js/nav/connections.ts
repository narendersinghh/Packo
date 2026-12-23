import { Plug } from 'lucide-react'
import type { NavItem } from './index'

export default [{ group: 'Manage', href: '/connections', label: 'Connections', icon: Plug, only: 'admin', after: '/design' }] satisfies NavItem[]
