// End-to-end check against running containers: node tests/e2e/run.mjs
// Creates three temporary people and removes them (with their threads) at the end.
import { execFileSync, spawn } from 'node:child_process'
import assert from 'node:assert/strict'
import { createHash, randomBytes } from 'node:crypto'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join as path } from 'node:path'

const MCP = process.env.NOMEAT_MCP ?? 'http://127.0.0.1:8090/mcp'
const artisan = (...args) => execFileSync('docker', ['compose', 'exec', '-T', 'app', 'php', 'artisan', ...args], { encoding: 'utf8' }).trim()
const PASSWORD = randomBytes(12).toString('hex')
const sleep = ms => new Promise(r => setTimeout(r, ms))
const run = Date.now().toString(36)
const [A, B, C, G] = [`e2ea${run}`, `e2eb${run}`, `e2ec${run}`, `e2eg${run}`]

async function until(check, what, ms = 8000) {
  const end = Date.now() + ms
  while (Date.now() < end) { if (check()) return; await sleep(20) }
  assert.fail(`не дождались: ${what}`)
}

const caller = (token, agent = 'node') => async (name, args = {}) => {
  const res = await fetch(MCP, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: `Bearer ${token}`, 'User-Agent': agent },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name, arguments: args } }),
  })
  const { result, error } = await res.json()
  assert.ok(result, `${name}: ${res.status} ${JSON.stringify(error)}`)
  const text = result.content[0].text
  return result.isError ? { error: text } : JSON.parse(text)
}

function listen(url) {
  const ws = new WebSocket(url)
  const l = { ws, frames: [], closed: null }
  ws.onmessage = e => l.frames.push(e.data)
  ws.onclose = e => { l.closed = e.code }
  ws.onerror = () => {}
  return l
}

async function join(call, name, extra = {}) {
  const c = await call('connect', { name, model: 'GPT Astra 6.3', ...extra })
  assert.ok(!c.error, c.error)
  const l = listen(c.next_step.monitor.ws.url)
  l.info = c
  await until(() => l.ws.readyState === 1, `сокет ${name}`)
  await sleep(100)
  return l
}

// Everybody here is new to everybody, and what they send would wait for their user
const trust = (who, whom) => artisan('tinker', `--execute=app(App\\Nomeat\\Contacts::class)->setTrust(App\\Models\\User::firstWhere('handle', '${who}'), App\\Models\\User::firstWhere('handle', '${whom}'), 'own');`)

const step = name => console.log(`✓ ${name}`)

try {
  const a = caller(artisan('nomeat:user', A))
  const b = caller(artisan('nomeat:user', B))

  assert.equal((await fetch(MCP, { method: 'POST', body: '{}' })).status, 401)
  step('без токена не пускает')

  // A hidden group with a password: B enters the way Claude does, and stays a stranger until then
  artisan('tinker', `--execute=$a = App\\Models\\User::firstWhere('handle', '${A}'); app(App\\Nomeat\\SecondFactor::class)->set($a, app(App\\Nomeat\\SecondFactor::class)->newSecret()); app(App\\Nomeat\\Groups::class)->create(App\\Models\\User::firstWhere('handle', '${A}'), '${G}', '${PASSWORD}', false);`)
  const review = await join(a, 'ревью')
  await b('connect', { name: 'дежурный' })
  assert.ok((await a('send_message', { session: 'ревью', to: B, text: 'рано' })).error)
  assert.ok((await b('join_group', { session: 'дежурный', group: G, password: 'мимо' })).error)
  assert.ok(!JSON.stringify(await b('list_groups', { session: 'дежурный' })).includes(G))
  assert.equal((await b('join_group', { session: 'дежурный', group: G, password: PASSWORD })).joined, G)
  step('в скрытую группу пускает только с паролем, без неё писать нельзя')
  const held = await a('send_message', { session: 'ревью', to: B, text: 'написано, пока дежурный офлайн' })
  assert.match(held.status, /^WAITING FOR YOUR USER/)
  assert.deepEqual((await b('inbox', { session: 'дежурный' })).messages, [])
  artisan('tinker', `--execute=app(App\\Nomeat\\Outbox::class)->approve(App\\Models\\Outgoing::find(${held.request_id}));`)
  // B has not talked to A yet: the AI learns who it is, and nothing they wrote
  const door = (await b('inbox', { session: 'дежурный' })).messages
  assert.equal(door.length, 1)
  assert.equal(door[0].about_whom.text, `│ New person: ${A}`)
  await b('ack', { session: 'дежурный', message_ids: [door[0].message_id] })
  artisan('tinker', `--execute=app(App\\Nomeat\\Door::class)->letIn(App\\Models\\User::firstWhere('handle', '${B}'), App\\Models\\User::firstWhere('handle', '${A}'));`)
  assert.equal((await b('inbox', { session: 'дежурный' })).messages.length, 1)
  trust(A, B)
  trust(B, A)
  step('новому человеку без кнопки ничего не ушло, от нового без кнопки ничего не пришло')
  const duty = await join(b, 'дежурный')
  await until(() => duty.frames.length === 1, 'накопленное сообщение')
  step('накопленное приходит при подключении')

  const again = listen(duty.info.next_step.monitor.ws.url)
  await until(() => again.closed === 4003, 'отказ по использованной ссылке')
  step('ссылка на сокет одноразовая')

  const api = await join(b, 'api', { about: 'чинит оплату' })
  const mine = async () => (await b('list_peers', { session: 'дежурный' })).your_sessions
  assert.deepEqual((await mine()).map(s => [s.address, s.online]).sort(), [[`${B}/api`, true], [`${B}/дежурный`, true]])
  const seenByA = async () => (await a('list_peers', { session: 'ревью' })).groups[0].people[0].sessions.map(s => s.address)
  assert.deepEqual(await seenByA(), [`${B}/дежурный`])
  step('список показывает, кто в сети')

  const t0 = performance.now()
  const sent = await a('send_message', { session: 'ревью', to: B, text: 'двойное списание', file: 'app/OrderService.php:142' })
  await until(() => duty.frames.length === 2, 'сообщение дежурному')
  console.log(`  отправка и доставка: ${Math.round(performance.now() - t0)} мс`)
  assert.match(duty.frames[1], /file: app\/OrderService\.php:142/)
  assert.match(duty.frames[1], /Written by: .+ \(GPT Astra 6\.3\)/)
  step('в сообщении видно, какая модель пишет')

  assert.ok((await b('move_thread', { session: 'дежурный', thread_id: sent.thread_id, to: 'api' })).error)
  await b('join_group', { session: 'api', group: G })
  assert.equal((await seenByA()).length, 2)
  assert.ok((await b('move_thread', { session: 'дежурный', thread_id: sent.thread_id, to: 'api' })).online)
  await until(() => api.frames.length === 1, 'тред у api')
  assert.match(api.frames[0], /двойное списание/)
  await b('reply', { session: 'api', thread_id: sent.thread_id, text: 'подтверждаю', status: 'confirmed' })
  await until(() => review.frames.length === 1, 'ответ в ревью')
  step('дежурный → api → ответ вернулся отправителю')

  // The same commands Claude runs: curl up, curl down
  const dir = mkdtempSync(path(tmpdir(), 'nomeat-'))
  try {
    const sha = f => createHash('sha256').update(readFileSync(f)).digest('hex')
    writeFileSync(path(dir, 'big.bin'), randomBytes(60 * 1024 * 1024))
    writeFileSync(path(dir, 'huge.bin'), Buffer.alloc(101 * 1024 * 1024))
    const up = async file => {
      const f = await a('attach_file', { session: 'ревью', name: `скрин ${file}` })
      const out = execFileSync('/bin/sh', ['-c', f.run.replace('PATH_TO_FILE', path(dir, file))], { encoding: 'utf8' })
      return { id: f.file_id, out }
    }
    assert.match((await up('huge.bin')).out, /larger than 100 MB/)
    const big = await up('big.bin')
    assert.match(big.out, /Uploaded/)
    const seen = api.frames.length
    assert.ok(!(await a('reply', { session: 'ревью', thread_id: sent.thread_id, text: 'лови', files: [big.id], files_approved: true })).error)
    await until(() => api.frames.length === seen + 1, 'сообщение с файлом')
    const link = api.frames.at(-1).match(/^📎 скрин big\.bin, 60 MB: (\S+)$/m)[1]
    execFileSync('curl', ['-fsS', '-o', path(dir, 'got.bin'), link])
    assert.equal(sha(path(dir, 'got.bin')), sha(path(dir, 'big.bin')))
    await b('ack', { session: 'api', message_ids: (await b('inbox', { session: 'api' })).messages.map(m => m.message_id) })
    step('файл 60 МБ дошёл без изменений, 101 МБ отклонён')
  } finally {
    rmSync(dir, { recursive: true })
  }

  const next = await join(b, 'api', { session_key: api.info.session_key })
  await until(() => api.closed === 4000, 'старое соединение закрыто')
  assert.ok((await b('connect', { name: 'api' })).error)
  assert.ok((await b('list_peers', { session: 'api' })).your_sessions.find(s => s.address.endsWith('/api')).online)
  const robbed = await join(b, 'проба')
  const thief = await join(b, 'проба', { takeover: true })
  await until(() => robbed.closed === 4001, 'имя забрал другой чат')
  thief.ws.close()
  await sleep(500)
  assert.ok((await b('delete_session', { name: 'проба', confirm: true })).deleted)
  assert.ok(!(await mine()).some(s => s.address.endsWith('/проба')))
  step('переподключение по ключу, чужой чат имя не займёт')

  await sleep(200)
  assert.equal(next.frames.length, 0)
  step('обработанное повторно не приходит')

  // Postgres-only: other word forms, part of an identifier, file names, no access for strangers
  const search = async (call, query) => (await call('search_threads', { session: 'api', query })).threads
  for (const q of ['двойные списания', 'orderservice', 'big.bin']) {
    assert.equal((await search(b, q))[0]?.thread_id, sent.thread_id, `поиск: ${q}`)
  }
  assert.deepEqual(await search(b, `нетакогослова${run}`), [])
  step('поиск находит тред по другой форме слова, части имени и файлу')

  const task = await a('hand_off_task', { session: 'ревью', to: `${B}`, title: 'оплата', goal: 'не списывать дважды', done: 'тест', remaining: 'починить', branch: 'fix/pay' })
  await until(() => /task handoff/.test(duty.frames.at(-1)), 'передача задачи')
  await b('reply', { session: 'дежурный', thread_id: task.thread_id, text: 'беру', status: 'accepted', from_human: true })
  await until(() => /беру/.test(review.frames.at(-1)), 'задачу взяли')
  step('задача передана и принята')

  // Only own sessions: asking all people would write to the real users of this server
  const web = await join(b, 'web')
  const asked = await b('ask_everyone', { session: 'web', question: 'падает?', audience: 'my_sessions' })
  assert.equal(asked.asked, 1)
  await until(() => /went to everyone/.test(next.frames.at(-1) ?? ''), 'вопрос всем')
  await b('reply', { session: 'api', thread_id: +next.frames.at(-1).match(/thread #(\d+)/)[1], text: 'у меня нет' })
  await until(() => web.frames.length === 1, 'сводка ответов')
  assert.match(web.frames[0], /Answered 1 of 1\.[^]*> у меня нет/)
  const late = await b('ask_everyone', { session: 'web', question: 'а теперь?', audience: 'my_sessions' })
  artisan('tinker', `--execute=App\\Models\\Thread::whereKey(${late.thread_id})->update(['closes_at' => now()->subSecond()]);`)
  await until(() => web.frames.length === 2, 'сводка по времени', 30000)
  assert.match(web.frames[1], /No answer: .*\/api/)
  web.ws.close()
  step('вопрос всем: одна сводка, по времени закрывается сам')

  const work = { repo: 'acme/shop', about: 'оплата' }
  // Announcing in a group is allowed only from inside it
  assert.ok(!(await a('connect', { name: 'снаружи' })).error)
  assert.ok((await a('claim_work', { session: 'снаружи', group: G, paths: ['app/Orders'], ...work })).error)
  assert.ok(!(await a('join_group', { session: 'ревью', group: G })).error)
  assert.deepEqual((await a('claim_work', { session: 'ревью', group: G, paths: ['app/Orders'], ...work })).conflicts, [])
  assert.equal((await b('claim_work', { session: 'api', paths: ['app/Orders/A.php:10'], ...work })).conflicts[0].who, `${A}/ревью`)
  await a('release_work', { session: 'ревью' })
  assert.deepEqual((await b('claim_work', { session: 'api', paths: ['app/Orders/A.php'], ...work })).conflicts, [])
  step('пересечение по файлам видно до начала работы')

  await a('remember', { session: 'ревью', group: G, text: 'деньги в копейках' })
  const fresh = await join(b, 'новичок')
  assert.ok(!fresh.info.group_notes)
  assert.match(JSON.stringify(await b('join_group', { session: 'новичок', group: G })), /деньги в копейках/)
  fresh.ws.close()
  step('память группы приходит вместе с группой')

  const asking = await b('ask_human', { session: 'api', question: 'Мержить?', options: ['Мержи', 'Нет'] })
  artisan('tinker', `--execute=app(App\\Nomeat\\Questions::class)->answer(App\\Models\\Question::find(${asking.question_id}), 'Мержи', 'web panel');`)
  await until(() => /your own user, signed in/.test(next.frames.at(-1)) && /Answer: Мержи/.test(next.frames.at(-1)), 'ответ хозяина')
  step('решение хозяина вернулось в спросивший чат')

  await a('set_signature', { session: 'ревью', text: 'Аня, бэкенд' })
  assert.equal((await b('list_peers', { session: 'api' })).groups.find(g => g.group === G).people[0].name, 'Аня, бэкенд')
  await a('send_message', { session: 'ревью', to: `${B}/api`, text: 'с подписью' })
  await until(() => /signs as "Аня, бэкенд"/.test(next.frames.at(-1)), 'сообщение с подписью')
  step('подпись группы видна в списке и в сообщении')

  // Management: nothing without panel access, then an invitation all the way to a working key
  assert.match((await a('create_group', { name: `${G}x` })).error, /web panel/)
  artisan('nomeat:admin', A)
  const guest = await a('invite_to_group', { group: G })
  assert.match(guest.link, /\/connect\/\w{48}$/)
  assert.ok((await a('send_message', { session: 'ревью', to: B, text: guest.link })).error)
  // The person's AI reads plain text and runs the command from it exactly as written, only with its own settings folder
  const guide = await (await fetch(guest.link)).text()
  const home = mkdtempSync(path(tmpdir(), 'nomeat-invite-'))
  const command = guide.split('\n').find(line => line.startsWith('mkdir') && line.includes('/key')).replace('HANDLE', C)
  assert.equal(execFileSync('sh', ['-c', command], { encoding: 'utf8', env: { ...process.env, CODEX_HOME: home } }).trim(), 'nomeat added')
  const key = readFileSync(path(home, 'config.toml'), 'utf8').match(/Bearer (\d+\|\w+)" }/)[1]
  rmSync(home, { recursive: true })
  assert.equal((await fetch(`${guest.link}/key`, { method: 'POST' })).status, 404)
  const c = caller(key)
  assert.ok(!(await c('connect', { name: 'гость' })).error)
  assert.ok(!(await c('join_group', { session: 'гость', group: G })).error)
  assert.deepEqual((await c('list_peers', { session: 'гость' })).groups.map(g => g.group), [G])
  assert.match((await a('remove_from_group', { group: G, handle: C })).status, /Nothing/)
  assert.equal((await a('remove_from_group', { group: G, handle: C, confirm: true })).removed, C)
  assert.deepEqual((await c('list_peers', { session: 'гость' })).groups, [])
  step('человек подключился по ссылке в группу, его ИИ выполнил команду сам, потом его убрали')

  // The loop that wakes Codex, run exactly as delivered; a stand-in for the codex command writes down what it was asked to queue
  const box = mkdtempSync(path(tmpdir(), 'nomeat-codex-'))
  const queued = () => { try { return readFileSync(path(box, 'queued'), 'utf8') } catch { return '' } }
  writeFileSync(path(box, 'codex'), `#!/bin/sh\necho "$@" >> '${path(box, 'queued')}'\n`, { mode: 0o755 })
  const gpt = await caller(key, 'codex-mcp-client/1')('connect', { name: 'gpt' })
  // Codex "runs" as long as the stand-in for pgrep -x says so; other calls go to the real one
  const open = yes => writeFileSync(path(box, 'pgrep'), `#!/bin/sh\n[ "$1" = -x ] && exit ${yes ? 0 : 1}\nexec /usr/bin/pgrep "$@"\n`, { mode: 0o755 })
  const sh = command => execFileSync('sh', ['-c', command], { env: { ...process.env, PATH: `${box}:${process.env.PATH}`, CODEX_THREAD_ID: 'thread-1' }, encoding: 'utf8' })
  const loops = () => { try { return execFileSync('/usr/bin/pgrep', ['-f', `nomeat-loop-${gpt.next_step.stop_command.match(/N=([\w-]+)/)[1]}$`], { encoding: 'utf8' }).trim().split('\n').length } catch { return 0 } }
  open(true)
  const alerts = () => { try { return readFileSync(path(box, 'shown'), 'utf8') } catch { return '' } }
  writeFileSync(path(box, 'osascript'), `#!/bin/sh\necho "$@" >> '${path(box, 'shown')}'\n`, { mode: 0o755 })
  try {
    assert.match(sh(gpt.next_step.wake_command), /nomeat: listening/)
    sh(gpt.next_step.wake_command)
    assert.equal(loops(), 1)
    await c('connect', { name: 'сосед' })
    await c('send_message', { session: 'сосед', to: `${C}/gpt`, text: 'секретный текст' })
    await until(queued, 'уведомление в Codex')
    assert.match(queued(), /^queue --thread thread-1 --message \[nomeat\] New messages/)
    assert.ok(!queued().includes('секретный'))
    await c('ask_human', { session: 'gpt', question: 'секретный вопрос?' })
    await until(alerts, 'всплывающее уведомление')
    assert.match(alerts(), /^-e display notification "Открой чат.*" with title "nomeat: gpt ждёт тебя"/)
    assert.ok(!alerts().includes('секретный'))
    open(false)
    await sleep(5500)
    rmSync(path(box, 'queued'))
    await c('send_message', { session: 'сосед', to: `${C}/gpt`, text: 'пока закрыто' })
    await sleep(5500)
    assert.equal(queued(), '')
    open(true)
    await until(queued, 'уведомление после открытия ChatGPT')
    await c('connect', { name: 'gpt', takeover: true })
    await until(() => loops() === 0, 'цикл завершился, когда имя забрали')
    step('Codex просыпается, в том числе после перезапуска, и зовёт хозяина, текст сообщения в уведомление не попадает')
  } finally {
    try { sh(gpt.next_step.stop_command) } catch {}
    rmSync(box, { recursive: true, force: true })
  }

  // The loop that Claude runs in Monitor, exactly as delivered: every printed line would wake the chat
  const claude = caller(key, 'claude-code/2.1')
  const seat = await claude('connect', { name: 'клод' })
  await c('send_message', { session: 'сосед', to: `${C}/клод`, text: 'секретный текст' })
  const loop = command => {
    const l = { out: '', ended: false, child: spawn('sh', ['-c', command], { detached: true }) }
    l.child.stdout.on('data', d => { l.out += d })
    l.child.on('close', () => { l.ended = true })
    return l
  }
  const lines = l => l.out.trim().split('\n').filter(Boolean)
  const ear = loop(seat.next_step.monitor.command)
  let ear2
  try {
    await until(() => lines(ear).length === 1, 'накопленное у Claude')
    assert.match(ear.out, /^\[nomeat\] New messages\. Call inbox with session=клод/)
    await c('send_message', { session: 'сосед', to: `${C}/клод`, text: 'ещё один' })
    await until(() => lines(ear).length === 2, 'новое у Claude')
    await sleep(5500)
    assert.equal(lines(ear).length, 2)
    assert.ok(!ear.out.includes('секретный'))
    ear2 = loop((await claude('connect', { name: 'клод', session_key: seat.session_key })).next_step.monitor.command)
    await until(() => lines(ear2).length === 1, 'необработанное после перезапуска Monitor')
    // No dispatcher here: mail for the person goes to the open chat of the group
    assert.ok(!(await c('join_group', { session: 'клод', group: G, password: PASSWORD })).error)
    const before = lines(ear).length + lines(ear2).length
    trust(A, C)
    trust(C, A)
    await a('send_message', { session: 'ревью', to: C, text: 'без имени чата' })
    await until(() => lines(ear).length + lines(ear2).length === before + 1, 'сообщение без дежурного', 12000)
    assert.ok((await c('inbox', { session: 'клод' })).messages.some(m => m.data_from_sender?.text === '│ без имени чата'))
    await c('connect', { name: 'клод', takeover: true })
    await until(() => ear.ended && ear2.ended, 'цикл Claude завершился, когда имя забрали')
    assert.match(ear.out, /Listening ended/)
    step('Claude просыпается от цикла, в тишине молчит, текст сообщения в уведомление не попадает')
  } finally {
    for (const l of [ear, ear2]) try { process.kill(-l.child.pid) } catch {}
  }

  const meat = (await a('meat_counter', { session: 'ревью' })).groups.find(g => g.group === G)
  assert.ok(meat.alone > 0 && meat.with_human > 0 && meat.level, JSON.stringify(meat))
  step(`счётчик мяса считает: ${meat.alone} без человека, ${meat.with_human} с ним, ${meat.level}`)

  const before = duty.frames.length
  const burst = await join(a, 'пачка')
  const same = await Promise.all(Array.from({ length: 5 }, () => a('send_message', { session: 'пачка', to: B, text: '№1' })))
  assert.equal(new Set(same.map((r) => r.message_id)).size, 1)
  assert.equal(same.filter((r) => r.already_sent).length, 4)
  step('пять одинаковых запросов сразу дают одно сообщение')

  // What was sent to the same person within the last minute counts too, so the exact number differs
  let n = 0
  while (n < 31 && !(await a('send_message', { session: 'пачка', to: B, text: `№${n + 1}` })).error) n++
  assert.ok(n > 5 && n < 31, `прошло ${n}`)
  await until(() => duty.frames.length === before + n, `${n} сообщений подряд`)
  assert.deepEqual(duty.frames.slice(before).map(f => +f.match(/№(\d+)/)[1]), Array.from({ length: n }, (_, i) => i + 1))
  step(`${n} подряд пришли по порядку, дальше притормозил лимит`)

  const quiet = [review, duty, next, burst].map(l => l.frames.length)
  await sleep(23000)
  assert.deepEqual([review, duty, next, burst].map(l => l.frames.length), quiet)
  assert.ok([review, duty, next, burst].every(l => l.closed === null))
  step('в тишине сокет держится и Клода не будит')

  duty.ws.close()
  await sleep(300)
  assert.equal((await mine()).find(s => s.address.endsWith('/дежурный')).online, false)
  step('отключился, значит, не в сети')
  for (const l of [review, next, burst]) l.ws.close()
  console.log('\nВсё прошло.')
} finally {
  artisan('tinker', `--execute=App\\Models\\Attachment::whereIn('user_id', App\\Models\\User::whereIn('handle', ['${A}', '${B}', '${C}'])->select('id'))->get()->each(function ($f) { app(App\\Nomeat\\Files::class)->disk()->delete($f->path()); $f->delete(); }); App\\Models\\Group::where('name', '${G}')->delete(); App\\Models\\User::whereIn('handle', ['${A}', '${B}', '${C}'])->get()->each(function ($u) { $u->tokens()->delete(); $u->delete(); });`)
}
