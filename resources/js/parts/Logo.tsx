import logo from '../../svg/packo.svg?raw'
import { cx } from '../lib'

/** The Packo logo and tagline. The same for every company. Plain pages use resources/views/logo.blade.php with the same drawing. */
export const PackoLogo = () => <span className="block w-36 max-w-full" dangerouslySetInnerHTML={{ __html: logo }} />

/** The company's own name and logo, always below Packo's and never in its place. */
export const CompanyTag = ({ name, logo, className }: { name: string; logo: string | null; className?: string }) => (
  <p className={cx('flex items-center gap-2 rounded-lg border border-line p-1', className)}>
    {logo ? <img src={logo} alt="" className="h-7 max-w-14 shrink-0 rounded-md bg-white object-contain p-0.5" />
      : <span aria-hidden className="grid size-7 shrink-0 place-items-center rounded-md bg-accent font-bold text-accent-ink">{name.trim().charAt(0).toUpperCase() || '?'}</span>}
    <span className="line-clamp-2 min-w-0 text-sm leading-snug font-semibold break-words">{name}</span>
  </p>
)
