// The loop that wakes Codex on Windows, run exactly as the server gives it. Needs a real Windows with php and node:
//   node tests/windows/run.mjs pwsh        (or powershell)
// A small stand-in answers /wake, another one is named codex.exe and writes down what it was asked to queue.
import assert from 'node:assert/strict'
import { execFileSync, spawn } from 'node:child_process'
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { createServer } from 'node:http'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

const shell = process.argv[2] ?? 'pwsh'
const step = text => console.log(`✓ ${text}`)
const sleep = ms => new Promise(r => setTimeout(r, ms))
const until = async (check, what, ms = 25000) => {
  for (const end = Date.now() + ms; Date.now() < end; await sleep(200)) if (check()) return
  assert.fail(`не дождались: ${what}`)
}

const box = mkdtempSync(join(tmpdir(), 'nomeat-windows-'))
const queued = () => existsSync(join(box, 'queued')) ? readFileSync(join(box, 'queued'), 'utf8') : ''
const run = (command, env = {}) => execFileSync(shell, ['-NoProfile', '-NonInteractive', '-Command', command], {
  encoding: 'utf8', timeout: 60000, env: { ...process.env, Path: `${box};${process.env.Path ?? process.env.PATH}`, CODEX_THREAD_ID: 'thread-1', ...env },
}).trim()

writeFileSync(join(box, 'codex.cs'), `class P { static int Main(string[] a) {
  if (a.Length == 0) { System.Threading.Thread.Sleep(-1); }
  System.IO.File.AppendAllText(@"${join(box, 'queued')}", string.Join("|", a) + "\\n", new System.Text.UTF8Encoding(false));
  return 0; } }`)
execFileSync('powershell', ['-NoProfile', '-Command', `Add-Type -Path '${join(box, 'codex.cs')}' -OutputAssembly '${join(box, 'codex.exe')}' -OutputType ConsoleApplication`])

let answer = 204
let asked = 0
const server = createServer((req, res) => { asked++; res.writeHead(answer).end(); if (answer !== 410) answer = 204 })
await new Promise(r => server.listen(0, '127.0.0.1', r))

const php = call => execFileSync('php', ['-r', `require 'app/Nomeat/WindowsLoop.php'; echo App\\Nomeat\\WindowsLoop::${call};`], { encoding: 'utf8' })
const mark = `7-${Date.now().toString(16)}`
const notice = '[nomeat] New messages for the session мой чат. Call inbox.'
const start = php(`command('http://127.0.0.1:${server.address().port}/wake/7/code', '${mark}', '${notice}', 'nomeat: мой чат ждёт тебя', 'Открой чат или раздел «Ждут тебя»')`)
const stop = php(`stopCommand('${mark}')`)
const loops = () => Number(run(`@(Get-CimInstance Win32_Process -Filter "Name = 'powershell.exe'" | Where-Object { $_.CommandLine -like ('*nomeat-' + 'loop-${mark}*') -and $_.ProcessId -ne $PID }).Count`))
let codex

try {
  assert.match(run(start), /NOT listening/)
  assert.equal(loops(), 0)
  step('без процесса codex, как в песочнице, цикл не запускается и говорит почему')

  codex = spawn(join(box, 'codex.exe'), [], { stdio: 'ignore' })
  assert.match(run(start, { CODEX_THREAD_ID: '' }), /CODEX_THREAD_ID is empty/)
  assert.equal(run(start), 'nomeat: listening')
  await until(() => asked > 0, 'первый запрос')
  assert.equal(loops(), 1)
  step('цикл пережил команду, которая его запустила')

  assert.equal(run(start), 'nomeat: listening')
  assert.equal(loops(), 1)
  step('второй запуск заменяет первый, дубликатов нет')

  answer = 200
  await until(queued, 'уведомление в Codex')
  assert.equal(queued(), `queue|--thread|thread-1|--message|${notice}\n`)
  step('сообщение будит чат, русские буквы целы')

  answer = 202
  await until(() => answer === 204, 'вопрос к хозяину')
  const before = asked
  await until(() => asked > before, 'цикл жив после системного уведомления')
  step('системное уведомление цикл не роняет')

  codex.kill()
  await sleep(6000)
  const closed = asked
  await sleep(6000)
  assert.equal(asked, closed)
  codex = spawn(join(box, 'codex.exe'), [], { stdio: 'ignore' })
  await until(() => asked > closed, 'запросы после открытия Codex')
  step('пока Codex закрыт, цикл молчит, потом продолжает')

  answer = 410
  await until(() => loops() === 0, 'конец цикла')
  answer = 204
  assert.equal(run(start), 'nomeat: listening')
  run(stop)
  assert.equal(loops(), 0)
  step('цикл кончается, когда имя забрали, и останавливается командой')
  console.log('Всё прошло.')
} finally {
  try { run(stop) } catch {}
  codex?.kill()
  server.close()
  await sleep(500)
  rmSync(box, { recursive: true, force: true })
}
