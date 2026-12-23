import { MapPinned, ShieldAlert, Star, Warehouse } from 'lucide-react'
import type { NavItem } from './index'

export default [
  { group: 'Moving', href: '/warehouse', label: 'Storage', icon: Warehouse },
  { group: 'Moving', href: '/claims', label: 'Damage claims', icon: ShieldAlert },
  { group: 'Moving', href: '/feedback', label: 'Feedback', icon: Star },
  { group: 'Manage', href: '/moving-settings', label: 'Moving settings', icon: MapPinned, only: 'admin', after: '/settings' },
] satisfies NavItem[]
