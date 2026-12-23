/**
 * The crew page and the customer's page. No framework, so it opens fast on a slow phone.
 * On the crew page everything goes into an outbox on the phone first and is sent from there, one by one.
 * It stays until the server answers, also when the phone is switched off. The server accepts the same thing twice.
 */
interface Entry { id?: number; job: string; url: string; label: string; fields: [string, string][]; file?: { name: string; blob: Blob }; quiet?: boolean; error?: string }

const $ = <T extends Element = HTMLElement>(s: string, root: ParentNode = document) => root.querySelector<T>(s)
const $$ = <T extends Element = HTMLElement>(s: string, root: ParentNode = document) => [...root.querySelectorAll<T>(s)]
const newKey = () => crypto.randomUUID?.() ?? [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join('')

/** A phone photo of 5 MB becomes about 250 KB. If the browser cannot do it, the photo goes as it is. */
async function shrink(file: File): Promise<Blob> {
  try {
    const picture = await createImageBitmap(file, { imageOrientation: 'from-image' })
    const scale = Math.min(1, 1600 / Math.max(picture.width, picture.height))
    const c = document.createElement('canvas')
    c.width = Math.round(picture.width * scale); c.height = Math.round(picture.height * scale)
    c.getContext('2d')!.drawImage(picture, 0, 0, c.width, c.height)
    picture.close()
    const small = await new Promise<Blob | null>(done => c.toBlob(done, 'image/jpeg', 0.75))
    return small && small.size < file.size ? small : file
  } catch { return file }
}

/* The customer's page: smaller photos, and no second report from a double tap. */
$$<HTMLInputElement>('input[data-shrink]').forEach(input => input.addEventListener('change', async () => {
  const button = $<HTMLButtonElement>('button', input.form!)!
  button.disabled = true
  try {
    const small = new DataTransfer()
    for (const f of input.files ?? []) small.items.add(new File([await shrink(f)], f.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }))
    input.files = small.files
  } catch { /* the photos stay as they were */ }
  button.disabled = false
}))
$$<HTMLFormElement>('form[data-once]').forEach(f => f.addEventListener('submit', () => setTimeout(() => $$<HTMLButtonElement>('button', f).forEach(b => { b.disabled = true; b.textContent = 'Sending…' }))))
addEventListener('pageshow', e => { if (e.persisted) location.reload() })

/* The outbox, in the phone's own database. Without one (private windows), things wait in memory only. */
let memory: Entry[] = [], count = 0
const opening = new Promise<IDBDatabase | null>(done => {
  try {
    const r = indexedDB.open('packo-crew', 1)
    r.onupgradeneeded = () => r.result.createObjectStore('outbox', { keyPath: 'id', autoIncrement: true })
    r.onsuccess = () => done(r.result)
    r.onerror = r.onblocked = () => done(null)
  } catch { done(null) }
})
async function store<T>(mode: IDBTransactionMode, work: (s: IDBObjectStore) => IDBRequest<T>): Promise<T | null> {
  const db = await opening
  if (!db) return null
  return new Promise((done, fail) => {
    const t = db.transaction('outbox', mode), r = work(t.objectStore('outbox'))
    t.oncomplete = () => done(r.result); t.onerror = t.onabort = () => fail(t.error)
  })
}
async function add(e: Entry) {
  try { if (await store('readwrite', s => s.add(e)) !== null) return } catch { /* the phone is full */ }
  memory.push({ ...e, id: -++count })
}
const all = async (job: string) => [...((await store<Entry[]>('readonly', s => s.getAll()).catch(() => null)) ?? []), ...memory].filter(e => e.job === job)
const remove = async (e: Entry) => { if (e.id! < 0) memory = memory.filter(m => m.id !== e.id); else await store('readwrite', s => s.delete(e.id!)) }
const change = async (e: Entry) => { if (e.id! < 0) memory = memory.map(m => (m.id === e.id ? e : m)); else await store('readwrite', s => s.put(e)) }

const page = $('#crew')
if (page) crew(page)

function crew(page: HTMLElement) {
  const base = page.dataset.base!, job = page.dataset.id!, box = $('#waiting')!
  let csrf = page.dataset.csrf!, busy = false, again = false, offline = false, pin = false
  const draftKey = (name: string) => `packo-crew:${job}:${name}`
  const save = (key: string, value: string | null) => { try { if (value === null) localStorage.removeItem(key); else localStorage.setItem(key, value) } catch { /* no room */ } }
  const read = (key: string) => { try { return localStorage.getItem(key) } catch { return null } }

  async function draw() {
    const list = await all(job), failed = list.filter(e => e.error), n = list.length - failed.length
    box.hidden = !list.length
    box.replaceChildren()
    const line = (text: string) => { const p = document.createElement('p'); p.textContent = text; box.append(p) }
    const button = (text: string, work: () => void) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn mt-2 mr-2 min-h-11'; b.textContent = text; b.onclick = work; box.append(b) }
    if (n) {
      const things = n === 1 ? '1 thing' : `${n} things`
      line(pin ? `${things} waiting. Enter the PIN again to send.` : offline ? `No connection. ${things} saved on this phone. They will be sent by themselves.` : `Sending ${things}…`)
      if (pin) button('Enter PIN', () => location.assign(base))
      else if (offline) button('Try now', () => void send())
    }
    for (const e of failed) {
      line(`Not accepted: ${e.label}. ${e.error}`)
      button('Try again', async () => { await change({ ...e, error: undefined }); void send() })
      button('Remove', async () => { await remove(e); void draw() })
    }
  }

  /** The page was open for so long that its protection code ran out. */
  async function renew() {
    const r = await fetch(`${base}/ready`, { headers: { Accept: 'application/json' }, cache: 'no-store' })
    if (!r.ok) return false
    const data = await r.json()
    csrf = data.csrf; pin = !data.open
    return data.open as boolean
  }

  async function send() {
    if (busy) { again = true; return }
    busy = true
    let sent = 0, renewed = false
    try {
      for (;;) {
        const e = (await all(job)).find(x => !x.error)
        if (!e) break
        await draw()
        const body = new FormData()
        e.fields.forEach(([k, v]) => body.append(k, v))
        if (e.file) body.append(e.file.name, e.file.blob, e.file.blob.type === 'image/png' ? 'picture.png' : 'picture.jpg')
        const stop = new AbortController(), timer = setTimeout(() => stop.abort(), 90_000)
        try {
          const r = await fetch(e.url, { method: 'POST', body, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, signal: stop.signal })
          offline = false
          if (r.ok) { await remove(e); if (!e.quiet) sent++; continue }
          if (r.status === 419 && !renewed) { renewed = true; if (await renew()) continue; offline = !pin; break }
          if (r.status === 401) { pin = true; break }
          if (r.status === 419 || r.status === 429 || r.status >= 500) { offline = true; break }
          const answer = await r.json().catch(() => ({}))
          await change({ ...e, error: answer.message ?? 'Please check it and send it again.' })
        } catch { offline = true; break } finally { clearTimeout(timer) }
      }
    } finally { busy = false }
    await draw()
    if (again) { again = false; return void send() }
    // Show the new state from the server, unless someone is in the middle of something that a reload would lose.
    const typing = document.activeElement?.matches('textarea, input:not([type=file], [type=checkbox], [type=radio])')
    if (sent && !typing && !(await all(job)).length && !$$<HTMLInputElement>('input[type=file]').some(i => i.files?.length)) location.reload()
  }

  const queue = async (e: Omit<Entry, 'job'>) => { await add({ ...e, job }); await draw() }
  const text = (form: HTMLFormElement, by?: HTMLElement | null) => [...new FormData(form, by)].filter((f): f is [string, string] => typeof f[1] === 'string' && f[0] !== '_token')
  const photos = async (files: Iterable<File>, stage: string, more: [string, string][] = []) => {
    for (const f of files) await queue({ url: `${base}/photos`, label: 'Photo', fields: [['stage', stage], ['key', newKey()], ...more], file: { name: 'photo', blob: await shrink(f) } })
  }

  /* Ticks go out together, a moment after the last tap. */
  const ticks = $$<HTMLInputElement>('[data-tick]')
  const totals = () => {
    for (const k of ['loaded', 'delivered']) { const n = $(`[data-count=${k}]`); if (n) n.textContent = String(ticks.filter(t => t.dataset.tick === k && t.checked).length) }
    const m = $('[data-count=missing]'); if (m) m.textContent = String(ticks.filter(t => t.dataset.tick === 'delivered' && !t.checked).length)
  }
  let changed = new Map<string, string>(), pause = 0
  const flushTicks = async () => {
    clearTimeout(pause)
    if (!changed.size) return
    const fields = [...changed]; changed = new Map()
    await queue({ url: `${base}/packages`, label: 'Packages', fields, quiet: true })
    void send()
  }
  ticks.forEach(t => t.addEventListener('change', () => { changed.set(t.name, t.checked ? '1' : '0'); totals(); clearTimeout(pause); pause = window.setTimeout(flushTicks, 700) }))
  addEventListener('pagehide', () => void flushTicks())

  /* Photos start sending as soon as they are chosen. */
  const camera = $<HTMLFormElement>('form[data-photos]')
  const input = camera && $<HTMLInputElement>('input[type=file]', camera)
  if (camera && input) {
    input.name = ''; input.multiple = true
    input.addEventListener('change', async () => {
      const files = [...(input.files ?? [])]
      input.value = ''
      await photos(files, $<HTMLSelectElement>('select', camera)!.value)
      void send()
    })
    camera.addEventListener('submit', e => e.preventDefault())
  }

  /* The signature. It is always dark ink on white, so it prints well. */
  const pad = $<HTMLCanvasElement>('canvas[data-sign]')
  const pen = pad?.getContext('2d')
  let ink = 0
  const wipe = () => { if (!pad || !pen) return; pen.fillStyle = '#ffffff'; pen.fillRect(0, 0, pad.width, pad.height); ink = 0 }
  if (pad && pen) {
    wipe()
    pen.lineWidth = 5; pen.lineCap = pen.lineJoin = 'round'; pen.strokeStyle = '#101828'
    let last: [number, number] | null = null
    const at = (e: PointerEvent): [number, number] => { const r = pad.getBoundingClientRect(); return [(e.clientX - r.left) * pad.width / r.width, (e.clientY - r.top) * pad.height / r.height] }
    pad.addEventListener('pointerdown', e => { e.preventDefault(); try { pad.setPointerCapture(e.pointerId) } catch { /* old browser */ } last = at(e) })
    pad.addEventListener('pointermove', e => {
      if (!last) return
      const p = at(e)
      pen.beginPath(); pen.moveTo(...last); pen.lineTo(...p); pen.stroke()
      ink += Math.hypot(p[0] - last[0], p[1] - last[1]); last = p
    })
    const end = () => { if (last) { last = null; save(draftKey('sign'), `${Math.round(ink)}|${pad.toDataURL('image/png')}`) } }
    pad.addEventListener('pointerup', end); pad.addEventListener('pointercancel', end)
    $('[data-clear]')?.addEventListener('click', () => { wipe(); save(draftKey('sign'), null) })
    const old = read(draftKey('sign'))
    if (old) { const cut = old.indexOf('|'), picture = new Image(); picture.onload = () => { pen.drawImage(picture, 0, 0); ink = Number(old.slice(0, cut)) }; picture.src = old.slice(cut + 1) }
  }

  /* What is typed is kept on the phone until it is sent. */
  $$<HTMLFormElement>('form[data-draft]').forEach(form => {
    const key = draftKey(form.dataset.draft!)
    try {
      for (const [name, value] of JSON.parse(read(key) ?? '[]') as [string, string][]) {
        const field = form.elements.namedItem(name)
        if (field && 'value' in field) (field as unknown as HTMLInputElement).value = value
      }
      if (read(key)) form.closest('details')?.setAttribute('open', '')
    } catch { save(key, null) }
    form.addEventListener('input', () => save(key, JSON.stringify(text(form))))
  })

  $$<HTMLFormElement>('form[data-send]').forEach(form => form.addEventListener('submit', async e => {
    e.preventDefault()
    const signs = pad && form.contains(pad), wrong = $('[data-sign-error]', form)
    if (signs) { wrong!.hidden = ink >= 150; if (ink < 150) return }
    const button = e.submitter as HTMLButtonElement | null
    if (button) button.disabled = true
    await flushTicks()
    const fields = text(form, button), files = $$<HTMLInputElement>('input[type=file]', form).flatMap(i => [...(i.files ?? [])])
    const key = fields.find(f => f[0] === 'key')?.[1] ?? ''
    // Photos of the delivery go first, because nothing can be added after the signature.
    if (form.dataset.before) await photos(files, form.dataset.before)
    const picture = signs ? await new Promise<Blob | null>(done => pad.toBlob(done, 'image/png')) : null
    if (picture) fields.push(['signed_at', new Date().toISOString()])
    await queue({ url: form.action, label: form.dataset.send!, fields, file: picture ? { name: 'signature', blob: picture } : undefined })
    if (form.dataset.after) await photos(files, form.dataset.after, [['claim_key', key]])
    if (form.dataset.draft) save(draftKey(form.dataset.draft), null)
    if (signs) { save(draftKey('sign'), null); wipe() }
    form.reset()
    const next = form.elements.namedItem('key') as HTMLInputElement | null
    if (next) next.value = newKey()
    if (button && form.dataset.draft === 'problem') button.disabled = false
    void send()
  }))

  /* Ticks that are still waiting belong on the screen too. */
  void all(job).then(list => {
    for (const e of list) if (e.quiet) for (const [name, value] of e.fields) { const t = ticks.find(x => x.name === name); if (t) t.checked = value === '1' }
    totals()
    void send()
  })
  addEventListener('online', () => void send())
  document.addEventListener('visibilitychange', () => { if (!document.hidden) void send() })
  setInterval(() => { if (offline && !pin) void send() }, 15_000)
}
