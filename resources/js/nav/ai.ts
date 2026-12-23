import { Bot, MessageSquareReply, Sparkles, Workflow } from 'lucide-react'
import type { NavItem } from './index'

export default [
  { group: 'Work', href: '/assistant', label: 'Assistant', icon: Sparkles, after: '/calendar' },
  { group: 'Work', href: '/replies', label: 'Suggested replies', icon: MessageSquareReply, after: '/calendar' },
  { group: 'Manage', href: '/bots', label: 'Bot flows', icon: Workflow, only: 'manage', after: '/reports' },
  { group: 'Manage', href: '/ai', label: 'AI', icon: Bot, only: 'manage', after: '/bots' },
] satisfies NavItem[]
