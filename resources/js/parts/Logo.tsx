import { cx } from '../lib'

/** The Packo logo and tagline. The same for every company. Its twin for plain pages is resources/views/logo.blade.php. */
export const PackoLogo = () => (
  <span className="flex items-center gap-2.5"><img src="/icon.svg" alt="" width={40} height={40} /><span><span className="packo-name block text-xl leading-tight font-bold">Packo</span><span className="packo-name block text-[0.8125rem] leading-tight text-muted">Every move, on track</span></span></span>
)

/** The company's own name and logo, always below Packo's and never in its place. */
export const CompanyTag = ({ name, logo, className }: { name: string; logo: string | null; className?: string }) => (
  <p className={cx('flex items-center gap-2.5 rounded-lg border border-line p-1.5', className)}>
    {logo ? <img src={logo} alt="" className="h-9 max-w-18 shrink-0 rounded-md bg-white object-contain p-0.5" />
      : <span aria-hidden className="grid size-9 shrink-0 place-items-center rounded-md bg-accent font-bold text-accent-ink">{name.trim().charAt(0).toUpperCase() || '?'}</span>}
    <span className="line-clamp-2 min-w-0 text-sm leading-snug font-semibold break-words">{name}</span>
  </p>
)
