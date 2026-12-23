import type { LucideIcon } from 'lucide-react'

/** A menu entry. Any other file in this folder that exports a list of these is added to the menu by itself. */
export interface NavItem { group: 'Work' | 'Moving' | 'Money' | 'Manage'; href: string; label: string; icon: LucideIcon; only?: 'admin' | 'manage'; after?: string }

const files = import.meta.glob<{ default: NavItem[] }>(['./*.ts', '!./index.ts'], { eager: true })
export const extraNav: NavItem[] = Object.values(files).flatMap(f => f.default)
