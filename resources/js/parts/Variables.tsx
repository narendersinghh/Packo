/** Buttons that put a {name} into the text. */
export default function Variables({ items, onPick }: { items: Record<string, string>; onPick: (text: string) => void }) {
  return (
    <div><p className="text-sm text-muted">Add a detail that Packo fills in:</p>
      <div className="mt-1.5 flex flex-wrap gap-1.5">{Object.entries(items).map(([k, l]) => <button key={k} type="button" className="min-h-8 rounded-md bg-soft px-2.5 text-sm hover:bg-brand-soft" onClick={() => onPick(`{${k}}`)}>{l}</button>)}</div></div>
  )
}
