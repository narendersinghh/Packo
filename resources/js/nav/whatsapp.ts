import { Megaphone, MessageCircle } from 'lucide-react'
import type { NavItem } from './index'

export default [
  { group: 'Work', href: '/inbox', label: 'Inbox', icon: MessageCircle, after: '/leads' },
  { group: 'Work', href: '/campaigns', label: 'Campaigns', icon: Megaphone, only: 'manage', after: '/inbox' },
] satisfies NavItem[]
