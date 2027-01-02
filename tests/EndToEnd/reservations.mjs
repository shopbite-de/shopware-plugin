// Table reservations against a running Shopware with the plugin and a real database: the routes, two
// requests at once, the rights of the staff roles and the deletion. `make test-reservations`.
//
// Only for a throwaway shop: it replaces the opening hours, holidays, tables and reservations of the
// first two sales channels and creates staff accounts and customers. The first one (by name, Z to A) needs
// a domain, for the registration.
//
//   SHOPWARE_URL    http://localhost:8000
//   ADMIN_USER      admin
//   ADMIN_PASSWORD  shopware
//   CONSOLE         docker compose exec -T web php bin/console
//   SQL             docker compose exec -T database mariadb -uroot -proot -N shopware
//   LOGS            prints the logs of the shop (docker compose logs web, and var/log/*.log in it if there are any)
//                   The check of the logs needs the log level `error` in the shop (MONOLOG_LOG_LEVEL): at `debug`
//                   Shopware itself logs names and mail addresses.
//                   It should print the log of the worker too.
//   PUSH            http://localhost:8749, the stand-in for the push services: push-service.mjs says how to start it.
//                   Needs a worker and the scheduler that run. Empty: the messages to guests are skipped.
//   MEMORY          prints the bytes the shop uses (docker compose exec -T web cat /sys/fs/cgroup/memory.current)
//
// The guests of the flood have their own addresses in X-Forwarded-For, so the shop has to trust the
// address the script comes from (TRUSTED_PROXIES).
import { execSync, spawn } from 'node:child_process'
import { createDecipheriv, createECDH, createPublicKey, hkdfSync, randomBytes, randomUUID, verify } from 'node:crypto'

const URL = process.env.SHOPWARE_URL ?? 'http://localhost:8000'
const CONSOLE = process.env.CONSOLE ?? 'docker compose exec -T web php bin/console'
const SQL = process.env.SQL ?? 'docker compose exec -T database mariadb -uroot -proot -N shopware'
const LOGS = process.env.LOGS ?? "docker compose logs web; docker compose exec -T web sh -c 'cat var/log/*.log 2>/dev/null || true'"
const MEMORY = process.env.MEMORY ?? 'docker compose exec -T web cat /sys/fs/cgroup/memory.current'
const PUSH = process.env.PUSH ?? ''
const GUEST = 'Guest ' + randomBytes(4).toString('hex')
const PHONE = '+49 ' + randomBytes(4).readUInt32BE()

let failed = 0
const check = (name, ok, seen) => {
  if (!ok) failed++
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${ok ? '' : ': ' + JSON.stringify(seen)}`)
}
const equal = (name, seen, expected) => check(name, JSON.stringify(seen) === JSON.stringify(expected), { seen, expected })
const console_ = (args) => execSync(`${CONSOLE} ${args}`, { encoding: 'utf8' })
const sql = (query) => execSync(SQL, { input: query, encoding: 'utf8' }).trim()
// The same without waiting for it: another session that holds locks.
const sqlMeanwhile = (query) => new Promise((resolve) => {
  const child = spawn(SQL, { shell: true, stdio: ['pipe', 'ignore', 'ignore'] })
  child.on('close', resolve)
  child.stdin.end(query)
})
const sleep = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds))
const id = () => randomUUID().replaceAll('-', '')

const token = async (username, password) => {
  const response = await fetch(`${URL}/api/oauth/token`, {
    method: 'POST',
    headers: { 'content-type': 'application/json' },
    body: JSON.stringify({ grant_type: 'password', client_id: 'administration', scopes: 'write', username, password }),
  })
  return (await response.json()).access_token
}
// Renews its token: it is valid for ten minutes, and a run can take longer.
const client = (bearer, renew) => async (method, path, body, isAgain = false) => {
  const response = await fetch(`${URL}/api/${path}`, {
    method,
    headers: { authorization: `Bearer ${bearer}`, accept: 'application/json', 'content-type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  if (response.status === 401 && renew && !isAgain) {
    bearer = await renew()
    return client(bearer, renew)(method, path, body, true)
  }
  const text = await response.text()
  // A fatal error of PHP is HTML: a failed check, not the end of the run.
  let json = null
  try {
    json = JSON.parse(text)
  } catch {}
  return { status: response.status, json, code: json?.errors?.[0]?.code, meta: json?.errors?.[0]?.meta }
}
const signIn = async (username, password) => client(await token(username, password), () => token(username, password))
const seen = (answer) => [answer.status, answer.code]

// Days and times in Berlin, the default time zone of a sales channel.
const berlin = (date) => {
  const part = Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Berlin', year: 'numeric', month: '2-digit', day: '2-digit', timeZoneName: 'longOffset' }).formatToParts(date).map(({ type, value }) => [type, value]))
  return { day: `${part.year}-${part.month}-${part.day}`, offset: part.timeZoneName.slice(3) || '+00:00' }
}
const inDays = (days) => berlin(new Date(Date.now() + days * 86400_000)).day
const at = (day, time) => `${day}T${time}:00${berlin(new Date(`${day}T12:00:00Z`)).offset}`
const weekday = (day) => new Date(`${day}T12:00:00Z`).getUTCDay() || 7
const minutesAgo = (minutes) => new Date(Date.now() - minutes * 60_000).toISOString()

const admin = await signIn(process.env.ADMIN_USER ?? 'admin', process.env.ADMIN_PASSWORD ?? 'shopware')
const [A, B] = (await admin('POST', 'search/sales-channel', { limit: 2, sort: [{ field: 'name', order: 'DESC' }] })).json.data.map((channel) => channel.id)
const base = `_action/shopbite/reservations/${A}`

// Open around the clock, except three days that show the rules.
const [LIMITED, NIGHT, HOLIDAY, FREE] = [3, 4, 5, 6].map(inDays)
sql(`DELETE FROM shopbite_reservation; DELETE FROM shopbite_reservation_room; DELETE FROM shopbite_reservation_settings;
  DELETE FROM shopbite_holiday; DELETE FROM shopbite_business_hour;`)
await admin('POST', '_action/sync', [
  { entity: 'shopbite_business_hour', action: 'upsert', payload: [1, 2, 3, 4, 5, 6, 7].map((day) => ({
    id: id(),
    salesChannelId: A,
    dayOfWeek: day,
    openingTime: { [weekday(LIMITED)]: '11:00', [weekday(NIGHT)]: '18:00' }[day] ?? '00:00',
    closingTime: { [weekday(LIMITED)]: '22:00', [weekday(NIGHT)]: '02:00' }[day] ?? '24:00',
  })) },
  { entity: 'shopbite_holiday', action: 'upsert', payload: [{ id: id(), salesChannelId: A, start: `${HOLIDAY}T12:00:00Z`, end: `${HOLIDAY}T12:00:00Z` }] },
])

const staff = async (name, role, branch) => {
  const username = `${name}-${randomBytes(3).toString('hex')}`
  const out = console_(`shopbite:staff:create ${username} --role=${role} --branch=${branch} --name="${name} Test" --generate-password`)
  return signIn(username, /Password: (\S+)/.exec(out)[1])
}
const manager = await staff('Manager', 'management', A)
const desk = await staff('Desk', 'personal', A)
const other = await staff('Other', 'personal', B)

const entry = (startsAt, more = {}) => ({ attemptId: randomUUID(), people: 2, startsAt, name: GUEST, phone: PHONE, ...more })
const enter = (startsAt, more, by = desk) => by('POST', base, entry(startsAt, more))
const step = (reservation, name, more = {}, by = desk) => by('POST', `${base}/${reservation.id}/${name}`, { revision: reservation.revision, ...more })
const history = (reservation) => Number(sql(`SELECT COUNT(*) FROM state_machine_history WHERE referenced_id = UNHEX('${reservation.id}')`))

// ---- off
for (const [method, path, body] of [
  ['GET', '/tables'], ['PUT', '/tables', { revision: 0, rooms: [] }], ['GET', `?day=${FREE}`], ['GET', `/free-tables?people=2&startsAt=${encodeURIComponent(at(FREE, '19:00'))}`],
  ['POST', '', entry(at(FREE, '19:00'))], ['POST', `/${id()}/cancel`, { revision: 1 }], ['POST', `/${id()}/change`, { revision: 1, people: 3 }],
  ['GET', `/free-times?people=2&day=${FREE}`], ['POST', '/walk-in', { attemptId: randomUUID(), people: 2 }], ['POST', `/${id()}/restore`, { revision: 1 }], ['POST', `/${id()}/resume`, { revision: 1 }],
]) {
  equal(`off: ${method} ${path.split('?')[0]}`, seen(await manager(method, base + path, body)), [409, 'SHOPBITE__RESERVATIONS_OFF'])
}
equal('off: the settings answer', (await desk('GET', `${base}/settings`)).json, {
  reservations: 'off',
  durations: [{ upToPeople: 2, minutes: 90 }, { upToPeople: 4, minutes: 120 }, { upToPeople: 8, minutes: 150 }, { upToPeople: null, minutes: 180 }],
  deleteAfterDays: 30,
  deletion: { lastRunAt: null, overdue: false },
})

// ---- settings and tables
equal('settings: only the management changes them', (await desk('PATCH', `${base}/settings`, { reservations: 'book' })).status, 403)
equal('settings: a wrong value changes nothing', seen(await manager('PATCH', `${base}/settings`, { reservations: 'book', deleteAfterDays: 0 })), [400, 'SHOPBITE__RESERVATION_INVALID'])
sql(`DELETE FROM scheduled_task WHERE name = 'shopbite.reservation.delete_old'`)
equal('settings: switched on', (({ reservations, features }) => [reservations, features])((await manager('PATCH', `${base}/settings`, { reservations: 'book' })).json), ['book', ['freeTimes', 'walkIn', 'restore', 'resume', 'requests', 'push', 'pushCancelled']])
equal('settings: switching on makes sure that the deletion is scheduled', sql(`SELECT status FROM scheduled_task WHERE name = 'shopbite.reservation.delete_old'`), 'scheduled')
const [ROOM, T1, T2, T3] = [id(), id(), id(), id()]
const table = (tableId, name, minPeople, maxPeople) => ({ id: tableId, name, minPeople, maxPeople, active: true })
const rooms = [{ id: ROOM, name: 'Main room', active: true, tables: [table(T1, 'T1', 1, 2), table(T2, 'T2', 2, 4), table(T3, 'T3', 2, 4)] }]
equal('tables: only the management changes them', (await desk('PUT', `${base}/tables`, { revision: 0, rooms })).status, 403)
equal('tables: stored', (await manager('PUT', `${base}/tables`, { revision: 0, rooms })).json.revision, 1)
equal('tables: sent twice, stored once', (await manager('PUT', `${base}/tables`, { revision: 0, rooms })).json.revision, 1)
equal('tables: somebody else changed them', seen(await manager('PUT', `${base}/tables`, { revision: 0, rooms: [] })), [409, 'SHOPBITE__RESERVATION_TABLES_CHANGED'])
equal('tables: ids of another sales channel', await (async () => {
  await admin('PATCH', `_action/shopbite/reservations/${B}/settings`, { reservations: 'book' })
  return seen(await admin('PUT', `_action/shopbite/reservations/${B}/tables`, { revision: 0, rooms }))
})(), [400, 'SHOPBITE__RESERVATION_INVALID'])

// ---- entries
const first = await enter(at(FREE, '19:00'), { note: 'Window' })
equal('entry: smallest free table', [first.status, first.json.state, first.json.tables.map(({ name }) => name), first.json.startsAt, first.json.endsAt, first.json.day],
  [201, 'confirmed', ['T1'], at(FREE, '19:00'), at(FREE, '20:30'), FREE])
const taken = await enter(at(FREE, '20:00'), { tableIds: [T1] })
equal('entry: a taken table is refused and the free ones are named', [...seen(taken), taken.meta.tableIds, taken.meta.suggestedTableIds, taken.meta.freeTables.map(({ name }) => name)],
  [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN', [T1], [T2], ['T2', 'T3']])
equal('entry: right after another one', (await enter(at(FREE, '20:30'), { tableIds: [T1] })).status, 201)
equal('entry: right before another one', (await enter(at(FREE, '17:30'), { tableIds: [T1] })).status, 201)
equal('entry: several tables for a group', (await enter(at(FREE, '12:00'), { people: 8, tableIds: [T3, T2] })).json.tables.map(({ name }) => name), ['T2', 'T3'])
equal('entry: no table fits a group, nor do all together', seen(await enter(at(FREE, '15:00'), { people: 9 })), [409, 'SHOPBITE__RESERVATION_NO_TABLE'])
equal('entry: outside the opening hours', seen(await enter(at(LIMITED, '22:00'))), [400, 'SHOPBITE__RESERVATION_CLOSED'])
equal('entry: holiday', seen(await enter(at(HOLIDAY, '19:00'))), [400, 'SHOPBITE__RESERVATION_HOLIDAY'])
equal('entry: over', seen(await enter(minutesAgo(200))), [400, 'SHOPBITE__RESERVATION_OVER'])
const night = await enter(at(HOLIDAY, '00:30'))
equal('entry: past midnight into a holiday belongs to the evening', [night.status, night.json.day], [201, NIGHT])
equal('day: the evening lists it', (await desk('GET', `${base}?day=${NIGHT}`)).json.reservations.map(({ id: listed }) => listed), [night.json.id])
const lost = entry(at(LIMITED, '12:00'))
const [stored, repeated] = [await desk('POST', base, lost), await desk('POST', base, lost)]
equal('entry: sent twice, stored once', [stored.status, repeated.status, repeated.json], [201, 200, stored.json])
const free = await desk('GET', `${base}/free-tables?people=2&startsAt=${encodeURIComponent(at(FREE, '19:00'))}`)
equal('free tables: the best first', [free.json.suggestedTableIds, free.json.freeTables.map(({ name }) => name)], [[T2], ['T2', 'T3']])
const days = (await desk('GET', `${base}?day=${LIMITED}&until=${HOLIDAY}`)).json
equal('days: holidays and services', days.days.map(({ day, holiday, services }) => [day, holiday, services[0].closesAt]),
  [[LIMITED, false, at(LIMITED, '22:00')], [NIGHT, false, at(HOLIDAY, '02:00')], [HOLIDAY, true, at(inDays(6), '00:00')]])
equal('days: a year far away', seen(await desk('GET', `${base}?day=9999-10-31&until=9999-12-31`)), [400, 'SHOPBITE__RESERVATION_INVALID'])
equal('days: too many', seen(await desk('GET', `${base}?day=2027-01-01&until=2027-03-04`)), [400, 'SHOPBITE__RESERVATION_INVALID'])

// ---- steps, each one sent twice as after a lost answer
const twice = async (name, reservation, stepName, state, more = {}) => {
  const before = history(reservation)
  const [once, again] = [await step(reservation, stepName, more), await step(reservation, stepName, more)]
  equal(`${name}: ${reservation.state} becomes ${state}`, once.json.state, state)
  equal(`${name}: again gives the same`, [once.status, again.status, again.json], [200, 200, once.json])
  equal(`${name}: one entry in the history for one change of the state, and for free and resume`, history(reservation) - before, state === reservation.state && !['free', 'resume'].includes(stepName) ? 0 : 1)
  return once.json
}
let visit = (await enter(minutesAgo(30), { tableIds: [T1] })).json
const confirmed = visit
visit = await twice('seat', visit, 'seat', 'seated')
equal('seat: who did it', [visit.state, visit.stateChangedBy, visit.steps], ['seated', 'Desk Test', ['no-show', 'free', 'move', 'change']])
equal('late cancel: the guests have come', (({ status, code, meta }) => [status, code, meta.reservation.state])(await step(confirmed, 'cancel')), [409, 'SHOPBITE__RESERVATION_CHANGED', 'seated'])
equal('cancel of seated guests', seen(await step(visit, 'cancel')), [409, 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE'])
visit = await twice('take back seated', visit, 'no-show', 'confirmed')
equal('late seat: does not undo it', seen(await step(confirmed, 'seat')), [409, 'SHOPBITE__RESERVATION_CHANGED'])
visit = await twice('no-show', visit, 'no-show', 'no_show')
equal('no-show: the table is free', (await desk('GET', `${base}/free-tables?people=2&startsAt=${encodeURIComponent(minutesAgo(5))}`)).json.suggestedTableIds, [T1])
const walkIn = (await enter(minutesAgo(5), { tableIds: [T1] })).json
const late = await step(visit, 'seat')
equal('seat after a no-show: the table is taken now', [...seen(late), late.meta.suggestedTableIds], [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN', [T2]])
equal('seat after a no-show: nothing changed', history(visit), 3)
visit = await twice('seat after a no-show at another table', visit, 'seat', 'seated', { tableIds: [T2] })
visit = await twice('move seated guests', visit, 'move', 'seated', { tableIds: [T3] })
equal('move seated guests to another time', seen(await step(visit, 'move', { startsAt: at(FREE, '10:00') })), [409, 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE'])
visit = await twice('free', visit, 'free', 'seated')
equal('free: the table can be taken at once', (await enter(minutesAgo(10), { tableIds: [T3] })).status, 201)
let moved = (await enter(at(LIMITED, '18:00'), { tableIds: [T1] })).json
equal('no-show before the start', seen(await step(moved, 'no-show')), [409, 'SHOPBITE__RESERVATION_NOT_STARTED'])
equal('move onto a taken table', seen(await step(moved, 'move', { startsAt: at(FREE, '19:30') })), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
equal('move to a time that is over', (({ status, code, meta }) => [status, code, meta.reservation?.id])(await step(moved, 'move', { startsAt: minutesAgo(600) })), [400, 'SHOPBITE__RESERVATION_OVER', moved.id])
equal('move to a holiday', seen(await step(moved, 'move', { startsAt: at(HOLIDAY, '19:30') })), [400, 'SHOPBITE__RESERVATION_HOLIDAY'])
moved = await twice('move to another time', moved, 'move', 'confirmed', { startsAt: at(FREE, '10:00') })
equal('move: day, end and table follow', [moved.day, moved.endsAt, moved.tables[0].id], [FREE, at(FREE, '11:30'), T1])
moved = await twice('cancel', moved, 'cancel', 'cancelled')
equal('cancelled: it can be restored', moved.steps, ['restore'])

// ---- tables in use
equal('tables: one with reservations to come cannot be deleted', (({ status, code, meta }) => [status, code, meta.tables.map(({ name }) => name)])(
  await manager('PUT', `${base}/tables`, { revision: 1, rooms: [{ ...rooms[0], tables: [rooms[0].tables[1]] }] })), [409, 'SHOPBITE__RESERVATION_TABLE_IN_USE', ['T1', 'T3']])
const off = [{ ...rooms[0], tables: rooms[0].tables.map((one) => ({ ...one, active: one.id !== T1 })) }]
equal('tables: it can be switched off', (await manager('PUT', `${base}/tables`, { revision: 1, rooms: off })).json.rooms[0].tables.map(({ active, upcoming }) => [active, upcoming > 0]), [[false, true], [true, true], [true, true]])
equal('tables: switched off, no new reservation', seen(await enter(at(FREE, '05:00'), { tableIds: [T1] })), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
await manager('PUT', `${base}/tables`, { revision: 2, rooms })

// ---- two at once, with real parallel requests
const tally = (answers) => answers.map(({ status }) => status).sort().join()
const parallel = 6
const expected = [201, ...Array(parallel - 1).fill(409)].join()
const clock = (round) => `${String(round).padStart(2, '0')}:00`
const openDays = [8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18].map(inDays).filter((day) => ![weekday(LIMITED), weekday(NIGHT)].includes(weekday(day)))
let results = []
for (let round = 0; round < 24; round += 2) results.push(tally(await Promise.all(Array.from({ length: parallel }, () => enter(at(openDays[0], clock(round)), { tableIds: [T1] })))))
equal(`race: ${parallel} entries for one table, 12 rounds, one is stored each time`, [...new Set(results)], [expected])
results = []
for (let round = 0; round < 24; round += 3) results.push(tally(await Promise.all(Array.from({ length: parallel }, () => enter(at(openDays[1], clock(round)), { people: 4 })))))
equal(`race: ${parallel} entries for the two best tables, 8 rounds, two are stored each time`, [...new Set(results)], [[201, 201, ...Array(parallel - 2).fill(409)].join()])
results = []
for (let round = 0; round < 24; round += 2) {
  const same = entry(at(openDays[2], clock(round)))
  const answers = await Promise.all(Array.from({ length: parallel }, () => desk('POST', base, same)))
  results.push(`${tally(answers)} ${new Set(answers.map(({ json }) => json.id)).size}`)
}
equal('race: the same entry at once is stored once', [...new Set(results)], [`${[...Array(parallel - 1).fill(200), 201].join()} 1`])
results = []
for (let round = 0; round < 24; round += 4) {
  const [one, two] = [(await enter(at(openDays[3], clock(round)), { tableIds: [T1] })).json, (await enter(at(openDays[3], clock(round)), { tableIds: [T2] })).json]
  results.push(tally(await Promise.all([step(one, 'move', { tableIds: [T3] }), step(two, 'move', { tableIds: [T3] }), enter(at(openDays[3], clock(round)), { tableIds: [T3] })])).replace('201', '200'))
}
equal('race: two moves and an entry for one table', [...new Set(results)], ['200,409,409'])
results = []
for (let round = 0; round < 6; round++) {
  const one = (await enter(new Date().toISOString(), { tableIds: [T2] })).json
  const answers = await Promise.all([step(one, 'seat'), step(one, 'cancel'), step(one, 'seat'), step(one, 'cancel')])
  results.push(`${tally(answers)} ${history(one)}`)
  await step({ ...one, revision: 2 }, 'free')
}
equal('race: seat and cancel at once, one of them happens', [...new Set(results)], ['200,200,409,409 1'])
equal('race: nothing overlaps in the database', sql(`SELECT COUNT(*) FROM shopbite_reservation r JOIN shopbite_reservation_table_assignment a ON a.reservation_id = r.id
  JOIN shopbite_reservation_table_assignment b ON b.table_id = a.table_id AND b.reservation_id > a.reservation_id JOIN shopbite_reservation o ON o.id = b.reservation_id
  JOIN state_machine_state s ON s.id = r.state_id JOIN state_machine_state t ON t.id = o.state_id
  WHERE s.technical_name IN ('confirmed','seated') AND t.technical_name IN ('confirmed','seated') AND r.starts_at > UTC_TIMESTAMP() AND o.starts_at > UTC_TIMESTAMP() AND r.starts_at < o.ends_at AND o.starts_at < r.ends_at`), '0')

// ---- rights
const nobody = await staff('Nobody', 'personal', A)
const NO_PRIVILEGE = id()
sql(`INSERT INTO acl_role (id, name, privileges, created_at) VALUES (UNHEX('${NO_PRIVILEGE}'), 'No reservations', '["shopbite_settings:read"]', NOW());
  UPDATE acl_user_role SET acl_role_id = UNHEX('${NO_PRIVILEGE}') WHERE user_id = (SELECT id FROM \`user\` WHERE first_name = 'Nobody' ORDER BY created_at DESC LIMIT 1)`)
for (const [method, path, body] of [
  ['GET', '/settings'], ['PATCH', '/settings', { reservations: 'off' }], ['GET', '/tables'], ['PUT', '/tables', { revision: 3, rooms: [] }], ['GET', `?day=${FREE}`],
  ['GET', `/free-tables?reservationId=${walkIn.id}`], ['POST', '', entry(at(FREE, '03:00'))], ['POST', `/${walkIn.id}/cancel`, { revision: 1 }], ['POST', `/${walkIn.id}/change`, { revision: 1, name: 'x' }],
  ['GET', '/requests'], ['POST', `/${walkIn.id}/confirm`, { revision: 1 }], ['POST', `/${walkIn.id}/decline`, { revision: 1 }],
  ['GET', `/free-times?day=${FREE}&people=2`], ['POST', '/walk-in', { attemptId: randomUUID(), people: 2 }], ['POST', `/${walkIn.id}/restore`, { revision: 1 }], ['POST', `/${walkIn.id}/resume`, { revision: 1 }],
]) {
  equal(`without the privilege: ${method} ${path.split('?')[0]}`, seen(await nobody(method, base + path, body)), [403, 'FRAMEWORK__MISSING_PRIVILEGE_ERROR'])
}
const target = walkIn
const fingerprint = () => sql(`SELECT HEX(state_id), revision, name, updated_at FROM shopbite_reservation WHERE id = UNHEX('${target.id}'); SELECT COUNT(*) FROM shopbite_reservation`)
const untouched = fingerprint()
const branch = [403, 'SHOPBITE__BRANCH_ACCESS_DENIED']
equal('other branch: settings', seen(await other('GET', `${base}/settings`)), branch)
equal('other branch: tables', seen(await other('GET', `${base}/tables`)), branch)
equal('other branch: requests', seen(await other('GET', `${base}/requests`)), branch)
equal('other branch: confirm', seen(await step(target, 'confirm', {}, other)), branch)
equal('other branch: day', seen(await other('GET', `${base}?day=${FREE}`)), branch)
equal('other branch: free tables', seen(await other('GET', `${base}/free-tables?reservationId=${target.id}`)), branch)
equal('other branch: entry', seen(await enter(at(FREE, '03:00'), {}, other)), branch)
equal('other branch: step', seen(await step(target, 'cancel', {}, other)), branch)
equal('other branch: change', seen(await step(target, 'change', { name: 'x' }, other)), branch)
equal('other branch: free times', seen(await other('GET', `${base}/free-times?day=${FREE}&people=2`)), branch)
equal('other branch: free times for a reservation', seen(await other('GET', `${base}/free-times?day=${FREE}&reservationId=${target.id}`)), branch)
equal('other branch: guests without a reservation', seen(await other('POST', `${base}/walk-in`, { attemptId: randomUUID(), people: 2 })), branch)
equal('other branch: restore', seen(await step(target, 'restore', {}, other)), branch)
equal('other branch: resume', seen(await step(target, 'resume', {}, other)), branch)
equal('other branch: free times with a foreign id below the own branch', seen(await other('GET', `_action/shopbite/reservations/${B}/free-times?day=${FREE}&reservationId=${target.id}`)), [404, 'SHOPBITE__RESERVATION_NOT_FOUND'])
equal('other branch: a foreign id below the own branch', seen(await other('POST', `_action/shopbite/reservations/${B}/${target.id}/cancel`, { revision: 1 })), [404, 'SHOPBITE__RESERVATION_NOT_FOUND'])
for (const [name, by] of [['staff', desk], ['management', manager], ['other branch', other], ['administrator', admin]]) {
  for (const [route, ...request] of [
    ['search', 'POST', 'search/shopbite-reservation', {}],
    ['search ids', 'POST', 'search-ids/shopbite-reservation', {}],
    ['aggregation', 'POST', 'search/shopbite-reservation', { limit: 1, aggregations: [{ name: 'names', type: 'terms', field: 'name' }] }],
    ['detail', 'GET', `shopbite-reservation/${target.id}`],
    ['update', 'PATCH', `shopbite-reservation/${target.id}`, { name: 'x' }],
    ['delete', 'DELETE', `shopbite-reservation/${target.id}`],
    ['sync upsert', 'POST', '_action/sync', [{ entity: 'shopbite_reservation', action: 'upsert', payload: [{ id: target.id, name: 'x' }] }]],
    ['sync delete', 'POST', '_action/sync', [{ entity: 'shopbite_reservation', action: 'delete', payload: [{ id: target.id }] }]],
  ]) {
    const answer = await by(...request)
    check(`${name}: Shopware's ${route} is refused`, answer.status === 403 && !JSON.stringify(answer.json).includes(GUEST), [answer.status, answer.json])
  }
  if (by !== admin) {
    equal(`${name}: Shopware's state route is refused`, (await by('POST', `_action/state-machine/shopbite_reservation/${target.id}/state/cancel`)).status, 403)
    equal(`${name}: Shopware's list of transitions is refused`, (await by('GET', `_action/state-machine/shopbite_reservation/${target.id}/state`)).status, 403)
    equal(`${name}: the state history is refused`, (await by('POST', 'search/state-machine-history', {})).status, 403)
  }
  for (const entity of ['room', 'table', 'settings', 'table-assignment']) {
    equal(`${name}: Shopware does not know shopbite-reservation-${entity}`, (await by('POST', `search/shopbite-reservation-${entity}`, {})).status, 404)
  }
}
equal('rights: nothing changed', fingerprint(), untouched)

// ---- deletion
const old = (await enter(minutesAgo(60), { tableIds: [T2] })).json
await step(old, 'seat')
const early = (await enter(at(FREE, '22:30'))).json
await step(early, 'cancel')
const kept = (await enter(at(FREE, '22:30'), { tableIds: [T2] })).json
sql(`UPDATE shopbite_reservation SET starts_at = starts_at - INTERVAL 31 DAY, ends_at = ends_at - INTERVAL 31 DAY, day = day - INTERVAL 31 DAY WHERE id = UNHEX('${old.id}');
  UPDATE shopbite_reservation SET cancelled_at = cancelled_at - INTERVAL 31 DAY WHERE id = UNHEX('${early.id}');
  -- A scheduler that runs may have had its first deletion already.
  UPDATE shopbite_reservation_settings SET created_at = created_at - INTERVAL 3 DAY, last_deletion_at = NULL`)
const listed = async (day) => (await desk('GET', `${base}?day=${day}`)).json.reservations.map((reservation) => reservation.id)
check('deletion: an old one is not listed, before the task runs', !(await listed(inDays(-31))).includes(old.id) && !(await listed(FREE)).includes(early.id))
equal('deletion: nor can it be changed', seen(await step({ ...old, revision: 2 }, 'free')), [404, 'SHOPBITE__RESERVATION_NOT_FOUND'])
equal('deletion: the settings say that it is overdue', (await desk('GET', `${base}/settings`)).json.deletion, { lastRunAt: null, overdue: true })
const rows = (reservation) => sql(`SELECT (SELECT COUNT(*) FROM shopbite_reservation WHERE id = UNHEX('${reservation.id}')), (SELECT COUNT(*) FROM shopbite_reservation_table_assignment WHERE reservation_id = UNHEX('${reservation.id}')), (SELECT COUNT(*) FROM state_machine_history WHERE referenced_id = UNHEX('${reservation.id}'))`)
equal('deletion: before', [rows(old), rows(early), rows(kept)], ['1\t1\t1', '1\t1\t1', '1\t1\t0'])
console_('scheduled-task:run-single shopbite.reservation.delete_old')
equal('deletion: reservation, tables and history are gone, the others stay', [rows(old), rows(early), rows(kept)], ['0\t0\t0', '0\t0\t0', '1\t1\t0'])
const deletion = (await desk('GET', `${base}/settings`)).json.deletion
check('deletion: the settings say when it ran', !deletion.overdue && Date.now() - Date.parse(deletion.lastRunAt) < 60_000, deletion)

// ---- who sits at a table: the guests of now, whatever was planned
const clear = () => sql('DELETE FROM shopbite_reservation')
const inMinutes = (minutes) => minutesAgo(-minutes)
const seat = async (startsAt, tableId) => (await step((await enter(startsAt, { tableIds: [tableId] })).json, 'seat')).json
const free_ = async (query) => (await desk('GET', `${base}/free-tables?${query}`)).json
const now = () => `people=2&startsAt=${encodeURIComponent(inMinutes(1))}`
const names = ({ freeTables = [] }) => freeTables.map(({ name }) => name).sort()
clear()
await seat(inMinutes(105), T1)
equal('seated early: the table is taken from now on', seen(await enter(inMinutes(5), { tableIds: [T1] })), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
equal('seated early: it is not among the free ones', names(await free_(now())), ['T2', 'T3'])
clear()
let sitting = await seat(minutesAgo(70), T1)
const next = (await enter(inMinutes(30), { tableIds: [T2] })).json
equal('seat early at a table where guests still sit', seen(await step(next, 'seat', { tableIds: [T1] })), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
equal('free tables to seat them: from now on', [names(await free_(`reservationId=${next.id}`)), names(await free_(`reservationId=${next.id}&step=seat`))], [['T1', 'T2', 'T3'], ['T2', 'T3']])
const own = (await enter(inMinutes(30), { tableIds: [T1] })).json
equal('seat early at the own table where guests still sit', seen(await step(own, 'seat')), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
await step(sitting, 'free')
equal('seat early at the own table, once it is freed', (await step(own, 'seat')).json.state, 'seated')
const shift = ({ id: shifted }, minutes) => sql(`UPDATE shopbite_reservation SET starts_at = starts_at - INTERVAL ${minutes} MINUTE, ends_at = ends_at - INTERVAL ${minutes} MINUTE WHERE id = UNHEX('${shifted}')`)
clear()
sitting = await seat(minutesAgo(80), T1)
shift(sitting, 30)
let tablesNow = await free_(now())
equal('stay longer: marked and suggested last', [tablesNow.suggestedTableIds, tablesNow.freeTables.find(({ id: table_ }) => table_ === T1)?.stillSeated], [[T2], sitting.id])
tablesNow = await free_(`people=2&startsAt=${encodeURIComponent(at(FREE, '19:00'))}`)
equal('stay longer: no mark for another day', [tablesNow.suggestedTableIds, tablesNow.freeTables[0].stillSeated], [[T1], null])
equal('stay longer: the table can be given away', (await enter(inMinutes(5), { tableIds: [T1] })).status, 201)
sitting = (await desk('GET', `${base}?day=${sitting.day}`)).json.reservations.find((reservation) => reservation.id === sitting.id)
equal('stay longer: possible steps', sitting.steps, ['no-show', 'free', 'move', 'change'])
equal('stay longer: they can be moved', (await step(sitting, 'move', { tableIds: [T3] })).json.tables?.[0].id, T3)
clear()
let missed = (await step((await enter(minutesAgo(80), { tableIds: [T1] })).json, 'no-show')).json
equal('no-show: can still come', missed.steps, ['seat'])
shift(missed, 30)
missed = (await desk('GET', `${base}?day=${missed.day}`)).json.reservations[0]
equal('no-show, time over: no step', [missed.steps, ...seen(await step(missed, 'seat'))], [[], 400, 'SHOPBITE__RESERVATION_OVER'])

// ---- change: more or fewer people, other texts. 2 people take 90 minutes, 3 and 4 take 120, 5 to 8 take 150
clear()
let call = (await enter(at(FREE, '19:00'), { tableIds: [T2] })).json
const shown = ({ people, name, phone, note, startsAt, endsAt, tables, revision: revision_ }) => [people, name, phone, note, startsAt, endsAt, tables.map((one) => one.name).join(), revision_]
call = await twice('change of the texts', call, 'change', 'confirmed', { name: `  ${GUEST}\u202e\n B `, phone: '', note: 'Child seat' })
equal('change: only the texts, cleaned as in an entry', shown(call), [2, `${GUEST} B`, null, 'Child seat', at(FREE, '19:00'), at(FREE, '20:30'), 'T2', 2])
call = await twice('change of the number', call, 'change', 'confirmed', { people: 4 })
equal('change: four stay longer at the same table', shown(call), [4, `${GUEST} B`, null, 'Child seat', at(FREE, '19:00'), at(FREE, '21:00'), 'T2', 3])
const stale = call
call = await twice('change of everything', call, 'change', 'confirmed', { people: 3, name: GUEST, phone: PHONE, note: null, startsAt: at(LIMITED, '20:00'), tableIds: [T3] })
equal('change: everything in one request', [...shown(call), call.day], [3, GUEST, PHONE, null, at(LIMITED, '20:00'), at(LIMITED, '22:00'), 'T3', 4, LIMITED])
const older = await step(stale, 'change', { name: 'Late' })
equal('change with an old revision', [...seen(older), older.meta.reservation], [409, 'SHOPBITE__RESERVATION_CHANGED', call])
const stays = async (name, request, expected) => {
  const answer = await step(call, 'change', request)
  equal(name, seen(answer), expected)
  equal(`${name}: nothing is changed`, (await desk('GET', `${base}?day=${LIMITED}`)).json.reservations, [call])
  return answer
}
await stays('change to a holiday', { people: 4, startsAt: at(HOLIDAY, '19:00') }, [400, 'SHOPBITE__RESERVATION_HOLIDAY'])
await stays('change to a time outside the opening hours', { people: 4, startsAt: at(LIMITED, '23:00') }, [400, 'SHOPBITE__RESERVATION_CLOSED'])
await stays('change to a time that is over', { people: 4, startsAt: minutesAgo(600) }, [400, 'SHOPBITE__RESERVATION_OVER'])
await stays('change without anything to change', {}, [400, 'SHOPBITE__RESERVATION_INVALID'])
await stays('change of a text that is too long', { people: 4, note: 'x'.repeat(201) }, [400, 'SHOPBITE__RESERVATION_INVALID'])
const crowd = await stays('change to more people than the table holds', { people: 5 }, [409, 'SHOPBITE__RESERVATION_NO_TABLE'])
equal('change to more people: the free tables', [crowd.meta.suggestedTableIds, names(crowd.meta)], [[T2, T1], ['T1', 'T2', 'T3']])
const five = await desk('GET', `${base}/free-tables?reservationId=${call.id}&people=5&step=change`)
equal('free tables for a change: as long as it will be', [five.json.endsAt, five.json.freeTables], [at(LIMITED, '22:30'), crowd.meta.freeTables])
call = await twice('change to two tables', call, 'change', 'confirmed', { people: 5, tableIds: [T2, T3] })
call = await twice('change within two tables', call, 'change', 'confirmed', { people: 8 })
await stays('change to more people than two tables hold', { people: 9 }, [409, 'SHOPBITE__RESERVATION_NO_TABLE'])
call = await twice('change to more people than two tables hold, on purpose', call, 'change', 'confirmed', { people: 9, tableIds: [T3, T2] })
call = await twice('change to fewer people', call, 'change', 'confirmed', { people: 1 })
equal('change to fewer people: shorter, at the same tables', shown(call).slice(4, 7), [at(LIMITED, '20:00'), at(LIMITED, '21:30'), 'T2,T3'])
const nextVisit = (await enter(at(LIMITED, '21:30'), { tableIds: [T2] })).json
const meets = await step(call, 'change', { people: 3 })
equal('change: the longer visit meets the next one', [...seen(meets), meets.meta.tableIds, meets.meta.suggestedTableIds, names(meets.meta)], [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN', [T2], [T3], ['T1', 'T3']])
equal('change: another name needs no table', (await step(call, 'change', { name: GUEST + ' C', people: 1, tableIds: [T2, T3] })).status, 200)
equal('change: the longer visit at the suggested table', shown((await step({ ...call, revision: call.revision + 1 }, 'change', { people: 3, tableIds: meets.meta.suggestedTableIds })).json).slice(5, 7), [at(LIMITED, '22:00'), 'T3'])
for (const [name, state] of [['cancel', 'cancelled'], ['seat', 'seated']]) {
  let done = (await step((await enter(at(FREE, '10:00'))).json, name)).json
  if (state === 'seated') done = (await step(done, 'free')).json
  equal(`change when ${state}${state === 'seated' ? ' and freed' : ''}`, [...seen(await step(done, 'change', { people: 1 })), done.steps], [409, 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE', [state === 'seated' ? 'resume' : 'restore']])
}
const missing = (await step((await enter(minutesAgo(5))).json, 'no-show')).json
equal('change after a no-show', [...seen(await step(missing, 'change', { people: 1 })), missing.steps], [409, 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE', ['seat']])

clear()
sitting = await seat(minutesAgo(60), T2)
const start = Date.parse(sitting.startsAt)
const planned = ({ endsAt }) => (Date.parse(endsAt) - start) / 60_000
sitting = await twice('change of seated guests', sitting, 'change', 'seated', { people: 4, note: 'Child seat' })
equal('change of seated guests: the end counts from their start', planned(sitting), 120)
equal('change of seated guests: who seated them stays', [sitting.stateChangedBy, history(sitting)], ['Desk Test', 1])
equal('change of seated guests to another time', seen(await step(sitting, 'change', { people: 3, startsAt: inMinutes(30) })), [409, 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE'])
await enter(inMinutes(60), { tableIds: [T2] })
equal('change of seated guests: they meet the next visit', seen(await step(sitting, 'change', { people: 5, tableIds: [T2] })), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
sitting = await twice('change of seated guests to other tables', sitting, 'change', 'seated', { people: 5, tableIds: [T3, T1] })
equal('change of seated guests: tables and end', [planned(sitting), sitting.tables.map(({ id: table_ }) => table_)], [150, [T1, T3]])
sitting = await twice('change of seated guests to fewer', sitting, 'change', 'seated', { people: 2 })
shift(sitting, 60)
equal('change after the planned end: the table was given away', (await enter(inMinutes(5), { tableIds: [T3] })).status, 201)
sitting = await twice('change of a name after the planned end', sitting, 'change', 'seated', { name: GUEST + ' D' })
equal('change after the planned end: staying on needs the table', seen(await step(sitting, 'change', { people: 5, tableIds: [T3] })), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])

clear()
await manager('PATCH', `${base}/settings`, { durations: [{ upToPeople: 4, minutes: 60 }, { upToPeople: null, minutes: 180 }] })
let lasting = (await enter(at(FREE, '19:00'), { tableIds: [T2] })).json
await manager('PATCH', `${base}/settings`, { durations: [{ upToPeople: 2, minutes: 90 }, { upToPeople: 4, minutes: 120 }, { upToPeople: 8, minutes: 150 }, { upToPeople: null, minutes: 180 }] })
lasting = (await step(lasting, 'change', { people: 2, name: GUEST + ' E' })).json
equal('change of the settings: the same number keeps its length', lasting.endsAt, at(FREE, '20:00'))
equal('change of the settings: another number takes the new length', (await step(lasting, 'change', { people: 1 })).json.endsAt, at(FREE, '20:30'))

// ---- change, move and new entries at once
const OVERLAPS = `SELECT COUNT(*) FROM shopbite_reservation r JOIN shopbite_reservation_table_assignment a ON a.reservation_id = r.id
  JOIN shopbite_reservation_table_assignment b ON b.table_id = a.table_id AND b.reservation_id > a.reservation_id JOIN shopbite_reservation o ON o.id = b.reservation_id
  WHERE r.starts_at < o.ends_at AND o.starts_at < r.ends_at`
clear()
results = []
for (let round = 0; round < 24; round += 3) {
  // For T3 at the same time: a change, a move and an entry. Any one of them excludes the others.
  const [one, two] = [(await enter(at(openDays[0], clock(round)), { tableIds: [T1] })).json, (await enter(at(openDays[0], clock(round)), { tableIds: [T2] })).json]
  results.push(tally(await Promise.all([
    step(one, 'change', { people: 4, tableIds: [T3] }), step(two, 'move', { tableIds: [T3] }), enter(at(openDays[0], clock(round)), { tableIds: [T3] }), step(one, 'change', { people: 4, tableIds: [T3] }),
  ])).replace('201', '200'))
}
check('race: change (sent twice), move and entry for one table, 8 rounds, one of them gets it', results.every((result) => ['200,200,409,409', '200,409,409,409'].includes(result)), results)
results = []
for (let round = 0; round < 24; round += 3) {
  // The visit gets longer while others want the half hour after it.
  const [one, two] = [(await enter(at(openDays[1], clock(round)), { tableIds: [T2] })).json, (await enter(at(openDays[1], clock(round)), { tableIds: [T3] })).json]
  const after = at(openDays[1], clock(round)).replace(`T${clock(round)}`, `T${String(round + 1).padStart(2, '0')}:30`)
  results.push(tally(await Promise.all([step(one, 'change', { people: 4 }), step(two, 'move', { startsAt: after, tableIds: [T2] }), enter(after, { tableIds: [T2] }), enter(after, { tableIds: [T2] })])).replace('201', '200'))
}
equal('race: a longer visit, a move and two entries for the time after it, 8 rounds, one of them gets it', [...new Set(results)], ['200,409,409,409'])
results = []
for (let round = 0; round < 24; round += 3) {
  const one = (await enter(at(openDays[2], clock(round)), { tableIds: [T2] })).json
  const answers = await Promise.all([step(one, 'change', { people: 3 }), step(one, 'change', { people: 4 }), step(one, 'change', { name: GUEST + ' F' }), step(one, 'cancel')])
  results.push(tally(answers))
}
equal('race: different changes and a cancel of one reservation, 8 rounds, one happens', [...new Set(results)], ['200,409,409,409'])
results = []
for (let round = 0; round < 24; round += 3) {
  const one = (await enter(at(openDays[3], clock(round)), { tableIds: [T2] })).json
  const answers = await Promise.all(Array.from({ length: parallel }, () => step(one, 'change', { people: 4, note: 'Child seat' })))
  results.push(`${tally(answers)} ${[...new Set(answers.map(({ json }) => json.revision))]}`)
}
equal('race: the same change at once is carried out once', [...new Set(results)], [`${Array(parallel).fill(200).join()} 2`])
equal('race: after the changes nothing overlaps in the database', sql(OVERLAPS), '0')

// ---- a table that is switched off keeps its reservations
clear()
let kept_ = (await enter(inMinutes(60), { tableIds: [T1] })).json
const revision = () => Number(sql(`SELECT tables_revision FROM shopbite_reservation_settings WHERE sales_channel_id = UNHEX('${A}')`))
await manager('PUT', `${base}/tables`, { revision: revision(), rooms: off })
const moved_ = await step(kept_, 'move', { startsAt: inMinutes(75) })
equal('switched off: its reservation moves to another time', [moved_.status, moved_.json.tables?.[0].id], [200, T1])
equal('switched off: free for its reservation', names(await free_(`reservationId=${kept_.id}`)), ['T1', 'T2', 'T3'])
equal('switched off: its guests sit down there', (await step({ ...kept_, revision: moved_.json.revision ?? 1 }, 'seat', { tableIds: [T1] })).status, 200)
equal('switched off: nobody else gets it', seen(await enter(at(FREE, '05:00'), { tableIds: [T1] })), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
await manager('PUT', `${base}/tables`, { revision: revision(), rooms })

// ---- free times: what the list says is what an entry gets, at every quarter hour of the day
clear()
const freeTimes = async (query) => (await desk('GET', `${base}/free-times?${query}`)).json
const openings = (rows) => admin('POST', '_action/sync', [{ entity: 'shopbite_business_hour', action: 'upsert', payload: rows.map(([dayOfWeek, openingTime, closingTime]) => ({ id: id(), salesChannelId: A, dayOfWeek, openingTime, closingTime })) }])
const berlinHour = (moment) => new Intl.DateTimeFormat('en-GB', { timeZone: 'Europe/Berlin', hour: '2-digit', minute: '2-digit' }).format(new Date(moment))
const hoursBefore = sql(`SELECT LOWER(HEX(id)), day_of_week, opening_time, closing_time FROM shopbite_business_hour WHERE sales_channel_id = UNHEX('${A}')`).split('\n').map((row) => row.split('\t'))
sql('DELETE FROM shopbite_business_hour')
await openings([1, 2, 3, 4, 5, 6, 7].flatMap((day) => [[day, '11:40', '14:00'], [day, '18:00', '04:00']]))
// The evenings before both clock changes of the next twelve months.
const evenings = []
for (let day = 7; day < 364; day++) if (berlin(new Date(`${inDays(day)}T12:00:00Z`)).offset !== berlin(new Date(`${inDays(day + 1)}T12:00:00Z`)).offset) evenings.push(inDays(day))
equal('free times: there are two clock changes', evenings.length, 2)
for (const [day, count] of [[FREE, 10 + 40], [HOLIDAY, 0], ...evenings.map((evening) => [evening, 10 + (berlin(new Date(`${evening}T12:00:00Z`)).offset === '+01:00' ? 36 : 44)])]) {
  clear()
  if (count) {
    for (const [time, tableIds] of [['12:00', [T1, T2]], ['19:00', [T1]], ['19:30', [T2, T3]], ['22:00', [T1, T2, T3]]]) await enter(at(day, time).replace(/.{6}$/, berlin(new Date(`${day}T10:00:00Z`)).offset), { tableIds })
  }
  const before = sql('SELECT COUNT(*) FROM shopbite_reservation')
  for (const people of [2, 4, 7]) {
    const list = await freeTimes(`day=${day}&people=${people}`)
    const wrong = []
    let entered = 0
    for (const time of list.times) {
      const answer = await enter(time.startsAt, { people })
      const got = answer.status === 201 ? [true, answer.json.tables.map((one) => one.id).sort().join(), answer.json.endsAt, answer.json.day] : [false, '', time.endsAt, day]
      if (JSON.stringify(got) !== JSON.stringify([time.free, [...time.suggestedTableIds].sort().join(), time.endsAt, day]) || ![201, 409].includes(answer.status)) wrong.push([time, seen(answer)])
      if (answer.status === 201) { entered++; sql(`DELETE FROM shopbite_reservation WHERE id = UNHEX('${answer.json.id}')`) }
    }
    equal(`free times: ${people} people on ${day} (${count} times): every entry gets what the list says`, [list.times.length, wrong], [count, []])
    if (count) check(`free times: ${people} people on ${day}: some are free, some are taken`, entered > 0 && entered < count, [entered, count])
  }
  equal(`free times: ${day}: nothing else is stored`, sql('SELECT COUNT(*) FROM shopbite_reservation'), before)
}
const night_ = (await freeTimes(`day=${evenings.find((evening) => berlin(new Date(`${evening}T12:00:00Z`)).offset === '+02:00')}&people=2`)).times
equal('free times: the hour that comes twice is there twice', night_.filter(({ startsAt }) => berlinHour(startsAt) === '02:15').map(({ startsAt }) => startsAt.slice(-6)), ['+02:00', '+01:00'])
clear()
const planned_ = (await enter(at(FREE, '19:00'), { tableIds: [T1] })).json
await enter(at(FREE, '21:00'), { tableIds: [T1] })
const changes = await freeTimes(`day=${FREE}&reservationId=${planned_.id}`)
const deviating = []
for (const time of changes.times) {
  const answer = await step(planned_, 'change', { startsAt: time.startsAt })
  if ((answer.status === 200) !== time.keepsTables) deviating.push([time, seen(answer)])
  if (answer.status === 200) sql(`UPDATE shopbite_reservation r JOIN (SELECT '${new Date(planned_.startsAt).toISOString().slice(0, 23).replace('T', ' ')}' AS s, '${new Date(planned_.endsAt).toISOString().slice(0, 23).replace('T', ' ')}' AS e) x SET r.revision = 1, r.starts_at = x.s, r.ends_at = x.e, r.day = '${FREE}' WHERE r.id = UNHEX('${planned_.id}')`)
}
equal('free times for a change: it keeps its table where the list says so', [deviating, new Set(changes.times.map(({ keepsTables }) => keepsTables)).size], [[], 2])

// 25 tables and 60 reservations, seen from the client.
clear()
const many = Array.from({ length: 25 }, (_, index) => table(id(), `M${index}`, 1, 2 + (index % 4) * 2))
await manager('PUT', `${base}/tables`, { revision: revision(), rooms: [{ id: ROOM, name: 'Main room', active: true, tables: many }] })
await Promise.all([0, 1, 2].map(async (worker) => { for (let index = worker; index < 60; index += 3) await enter(at(FREE, ['18:00', '20:30', '23:00'][index % 3]), { tableIds: [many[index % 25].id] }) }))
const stored_ = Number(sql('SELECT COUNT(*) FROM shopbite_reservation'))
const measured = []
for (let round = 0; round < 20; round++) {
  const began = performance.now()
  const list = await freeTimes(`day=${FREE}&people=${4 + (round % 2) * 10}`)
  measured.push(Math.round(performance.now() - began))
  if (list.times.length !== 50) check('free times: fifty of them', false, list)
}
measured.sort((a, b) => a - b)
check(`free times: 25 tables, ${stored_} reservations: median ${measured[10]} ms, slowest ${measured[19]} ms, limit 200 ms`, stored_ === 60 && measured[19] < 200, [stored_, measured])
clear()
await manager('PUT', `${base}/tables`, { revision: revision(), rooms })
sql('DELETE FROM shopbite_business_hour')
await openings([1, 2, 3, 4, 5, 6, 7].map((day) => [day, '00:00', '24:00']))
// Today is open, also when the holiday of the first part was today.
const walkInOf = (more = {}, by = desk, attemptId = randomUUID()) => by('POST', `${base}/walk-in`, { attemptId, people: 2, ...more })

// ---- guests without a reservation
const attempt = randomUUID()
const [walked, walkedAgain] = [await walkInOf({ tableIds: [T1] }, desk, attempt), await walkInOf({ tableIds: [T1] }, desk, attempt)]
equal('walk-in: seated at once, stored once', [walked.status, walked.json.state, walked.json.name, walked.json.phone, walked.json.stateChangedBy, walkedAgain.status, walkedAgain.json], [201, 'seated', '', null, 'Desk Test', 200, walked.json])
check('walk-in: from this minute, as long as the settings say', Math.abs(Date.now() - Date.parse(walked.json.startsAt)) < 120_000 && Date.parse(walked.json.endsAt) - Date.parse(walked.json.startsAt) === 90 * 60_000, walked.json)
equal('walk-in: one row in the history', history(walked.json), 1)
const second = await walkInOf({ tableIds: [T1] })
equal('walk-in: the table is taken', [...seen(second), second.meta.suggestedTableIds], [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN', [T2]])
await enter(inMinutes(60), { tableIds: [T2] })
equal('walk-in: the table is reserved soon', seen(await walkInOf({ tableIds: [T2] })), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
equal('walk-in: a shorter stay', (await walkInOf({ tableIds: [T2], until: inMinutes(50), name: GUEST })).status, 201)
equal('walk-in: without tables it gets the best one', (await walkInOf()).json.tables?.map(({ name }) => name), ['T3'])
equal('walk-in: nothing is free', seen(await walkInOf()), [409, 'SHOPBITE__RESERVATION_NO_TABLE'])
equal('walk-in: arrives after its end', seen(await walkInOf({ until: minutesAgo(5) })), [400, 'SHOPBITE__RESERVATION_OVER'])
results = []
for (let round = 0; round < 8; round++) {
  clear()
  const early_ = (await enter(inMinutes(5), { tableIds: [T2] })).json
  // For T1 now: four times guests without a reservation, and somebody who seats a reservation there.
  const answers = await Promise.all([...Array.from({ length: 4 }, () => walkInOf({ tableIds: [T1] })), step(early_, 'seat', { tableIds: [T1] })])
  results.push(tally(answers).replace('201', '200'))
}
equal('race: guests seated at one table, 8 rounds, exactly one gets it', [...new Set(results)], ['200,409,409,409,409'])
results = []
for (let round = 0; round < 6; round++) {
  clear()
  const same = randomUUID()
  const answers = await Promise.all(Array.from({ length: parallel }, () => walkInOf({}, desk, same)))
  results.push(`${tally(answers)} ${new Set(answers.map(({ json }) => json.id)).size} ${history(answers[0].json)}`)
}
equal('race: the same guests at once are stored once', [...new Set(results)], [`${[...Array(parallel - 1).fill(200), 201].join()} 1 1`])

// ---- a tap taken back
clear()
let back = (await enter(at(FREE, '19:00'), { tableIds: [T1], note: 'Window' })).json
const whole = ({ revision: _, steps: __, stateChangedAt: ___, stateChangedBy: ____, ...rest }) => rest
const asEntered = whole(back)
back = await twice('cancel, to restore it', back, 'cancel', 'cancelled')
const cancelled = back
back = await twice('restore', back, 'restore', 'confirmed')
equal('restore: everything is as it was', whole(back), asEntered)
equal('restore: who did it', [back.stateChangedBy, history(back)], ['Desk Test', 2])
equal('restore: a cancel that arrives late', seen(await step({ ...cancelled, revision: 1 }, 'cancel')), [409, 'SHOPBITE__RESERVATION_CHANGED'])
equal('restore: the deletion counts from the visit again', sql(`SELECT cancelled_at IS NULL FROM shopbite_reservation WHERE id = UNHEX('${back.id}')`), '1')
back = await twice('cancel again', back, 'cancel', 'cancelled')
await enter(at(FREE, '19:30'), { tableIds: [T1] })
const lostTable = await step(back, 'restore')
equal('restore: others have the table', [...seen(lostTable), lostTable.meta.tableIds, lostTable.meta.suggestedTableIds, history(back)], [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN', [T1], [T2], 3])
back = await twice('restore at another table', back, 'restore', 'confirmed', { tableIds: [T2] })
back = await twice('cancel, table switched off', back, 'cancel', 'cancelled')
await manager('PUT', `${base}/tables`, { revision: revision(), rooms: [{ ...rooms[0], tables: rooms[0].tables.map((one) => ({ ...one, active: one.id !== T2 })) }] })
back = await twice('restore at the table that is switched off', back, 'restore', 'confirmed')
await manager('PUT', `${base}/tables`, { revision: revision(), rooms })
back = await twice('cancel, table deleted', back, 'cancel', 'cancelled')
await manager('PUT', `${base}/tables`, { revision: revision(), rooms: [{ ...rooms[0], tables: rooms[0].tables.filter((one) => one.id !== T2) }] })
equal('restore: the table is deleted', seen(await step(back, 'restore')), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
await manager('PUT', `${base}/tables`, { revision: revision(), rooms })
// Two tables of a group, one of them is deleted: never back at only the other one.
const withoutT3 = [{ ...rooms[0], tables: rooms[0].tables.filter((one) => one.id !== T3) }]
for (const [name, tap, begin] of [
  ['restore', 'cancel', async () => (await enter(at(FREE, '12:00'), { people: 8, tableIds: [T2, T3] })).json],
  ['resume', 'free', async () => (await walkInOf({ people: 8, tableIds: [T2, T3] })).json],
]) {
  const group = (await step(await begin(), tap)).json
  await manager('PUT', `${base}/tables`, { revision: revision(), rooms: withoutT3 })
  const refused_ = await step(group, name)
  equal(`${name}: one of two tables is deleted`, [...seen(refused_), refused_.meta?.tableIds, names(refused_.meta ?? {})], [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN', [], ['T1', 'T2']])
  const squeezed = (await twice(`${name}: squeezed in on purpose`, group, name, tap === 'free' ? 'seated' : 'confirmed', { tableIds: [T2] }))
  equal(`${name}: squeezed in at the named table`, squeezed.tables.map((one) => one.name), ['T2'])
  await step(squeezed, tap)
  await manager('PUT', `${base}/tables`, { revision: revision(), rooms })
}
sql(`UPDATE shopbite_reservation SET cancelled_at = cancelled_at - INTERVAL 31 DAY WHERE id = UNHEX('${back.id}')`)
equal('restore: deleted meanwhile', seen(await step(back, 'restore')), [404, 'SHOPBITE__RESERVATION_NOT_FOUND'])

clear()
let leaving = await seat(minutesAgo(30), T1)
const since = [leaving.stateChangedAt, leaving.stateChangedBy]
leaving = await twice('free, to resume', leaving, 'free', 'seated')
equal('free: the last change of the state stays', [leaving.stateChangedAt, leaving.stateChangedBy, leaving.steps], [...since, ['resume']])
leaving = await twice('resume', leaving, 'resume', 'seated')
equal('resume: they sit there again', [leaving.freedAt, leaving.steps, history(leaving), seen(await walkInOf({ tableIds: [T1] }))], [null, ['no-show', 'free', 'move', 'change'], 3, [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN']])
const INTEGRATION = id()
sql(`INSERT INTO integration (id, access_key, secret_access_key, label, admin, created_at) SELECT UNHEX('${INTEGRATION}'), 'SWIA${INTEGRATION.toUpperCase()}', password, 'Reservations', 1, NOW() FROM \`user\` WHERE username = '${process.env.ADMIN_USER ?? 'admin'}'`)
const machine = client((await (await fetch(`${URL}/api/oauth/token`, {
  method: 'POST', headers: { 'content-type': 'application/json' },
  body: JSON.stringify({ grant_type: 'client_credentials', client_id: `SWIA${INTEGRATION.toUpperCase()}`, client_secret: process.env.ADMIN_PASSWORD ?? 'shopware' }),
})).json()).access_token)
const byMachine = await seat(minutesAgo(20), T3)
await step((await step(byMachine, 'free', {}, machine)).json, 'resume', {}, machine)
equal('history: an integration is named', sql(`SELECT GROUP_CONCAT(CONCAT(action_name, ' ', IFNULL(LOWER(HEX(integration_id)), '-')) ORDER BY created_at, id) FROM state_machine_history WHERE referenced_id = UNHEX('${byMachine.id}')`), `seat -,free ${INTEGRATION},resume ${INTEGRATION}`)
sql(`DELETE FROM shopbite_reservation WHERE id = UNHEX('${byMachine.id}')`)
equal('history: who took back what', sql(`SELECT GROUP_CONCAT(h.action_name ORDER BY h.created_at, h.id), COUNT(DISTINCT h.user_id) FROM state_machine_history h WHERE referenced_id = UNHEX('${leaving.id}')`), 'seat,free,resume\t1')
leaving = await twice('free again', leaving, 'free', 'seated')
await walkInOf({ tableIds: [T1] })
equal('resume: others sit there', seen(await step(leaving, 'resume')), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
sql(`UPDATE shopbite_reservation SET starts_at = starts_at - INTERVAL 95 MINUTE, ends_at = ends_at - INTERVAL 95 MINUTE WHERE freed_at IS NULL AND id <> UNHEX('${leaving.id}')`)
const crowded = await step(leaving, 'resume')
equal('resume: others still sit there after their planned end', [...seen(crowded), crowded.meta?.tableIds, names(crowded.meta ?? {})], [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN', [T1], ['T2', 'T3']])
leaving = await twice('resume at another table', leaving, 'resume', 'seated', { tableIds: [T3] })
leaving = await twice('free, the day before', leaving, 'free', 'seated')
sql(`UPDATE shopbite_reservation SET starts_at = starts_at - INTERVAL 1 DAY, ends_at = ends_at - INTERVAL 1 DAY, day = day - INTERVAL 1 DAY WHERE id = UNHEX('${leaving.id}')`)
equal('resume: the day has passed', seen(await step(leaving, 'resume')), [400, 'SHOPBITE__RESERVATION_OVER'])
results = []
for (let round = 0; round < 8; round++) {
  clear()
  const left = (await step(await seat(minutesAgo(30), T1), 'free')).json
  const called = (await step((await enter(inMinutes(10), { tableIds: [T1] })).json, 'cancel')).json
  // For T1: two take back their tap, two others seat new guests there.
  results.push(tally(await Promise.all([step(left, 'resume'), step(called, 'restore'), walkInOf({ tableIds: [T1] }), walkInOf({ tableIds: [T1] })])).replace('201', '200'))
}
equal('race: resume, restore and two walk-ins for one table, 8 rounds, exactly one gets it', [...new Set(results)], ['200,409,409,409'])
sql('DELETE FROM shopbite_business_hour')
await openings(hoursBefore.map(([, day, opens, closes]) => [Number(day), opens, closes]))

// ---- a deadlock inside Shopware's state machine, and a book that somebody else holds
clear()
const victim = (await enter(inMinutes(60), { tableIds: [T1] })).json
const settingsRow = `shopbite_reservation_settings WHERE sales_channel_id = UNHEX('${A}')`
// Many changed rows make the other session the one that InnoDB keeps.
let meanwhile = sqlMeanwhile(`BEGIN; UPDATE country_state SET position = position + 1; UPDATE \`user\` SET title = 'x' WHERE first_name = 'Desk';
  SELECT SLEEP(3); SELECT mode FROM ${settingsRow} FOR UPDATE; ROLLBACK;`)
await sleep(1500)
equal('deadlock: busy', seen(await step(victim, 'cancel')), [503, 'SHOPBITE__RESERVATION_BUSY'])
await meanwhile
equal('deadlock: nothing is stored, the same request again works', [history(victim), (await step(victim, 'cancel')).json.state, history(victim)], [0, 'cancelled', 1])
meanwhile = sqlMeanwhile(`BEGIN; SELECT mode FROM ${settingsRow} FOR UPDATE; SELECT SLEEP(9); ROLLBACK;`)
await sleep(1000)
const asked = Date.now()
const held = await manager('PATCH', `${base}/settings`, { deleteAfterDays: 30 })
check('held book: a change of the settings waits five seconds at most', held.status === 503 && Date.now() - asked < 6500, [held.status, Date.now() - asked])
await meanwhile

// ---- the tasks of the shop
const cleanup = () => sql("SELECT status, YEAR(next_execution_time) FROM scheduled_task WHERE name = 'log_entry.cleanup'")
const ownTask = () => sql("SELECT scheduled_task_class, run_interval, default_run_interval, status, last_execution_time, next_execution_time <= UTC_TIMESTAMP(3) FROM scheduled_task WHERE name = 'shopbite.reservation.delete_old'")
sql("UPDATE scheduled_task SET status = 'queued', next_execution_time = '2020-01-01' WHERE name = 'log_entry.cleanup'; DELETE FROM scheduled_task WHERE name = 'shopbite.reservation.delete_old'")
await manager('PATCH', `${base}/settings`, { reservations: 'book' })
equal('settings: the missing task is added', ownTask(), 'ShopBite\\\\Reservation\\\\Deletion\\\\DeleteOldReservationsTask\t86400\t86400\tscheduled\tNULL\t1')
equal('settings: another task that is queued stays as it is', cleanup(), 'queued\t2020')
sql("UPDATE scheduled_task SET status = 'queued' WHERE name = 'shopbite.reservation.delete_old'")
await Promise.all([1, 2, 3].map(() => manager('PATCH', `${base}/settings`, { reservations: 'book' })))
equal('settings: a task that is there stays as it is', sql("SELECT status FROM scheduled_task WHERE name = 'shopbite.reservation.delete_old'"), 'queued')
console_('scheduled-task:register')
equal("settings: Shopware's own registration takes it as its own", ownTask().split('\t')[3], 'scheduled')
console_('scheduled-task:run-single shopbite.reservation.delete_old')

// ---- guests ask online
const KEY = Object.fromEntries((await admin('POST', 'search/sales-channel', { ids: [A, B] })).json.data.map(({ id: channel, accessKey, attributes }) => [channel, accessKey ?? attributes.accessKey]))
// Never seen by the shop before, so that no limit of an earlier check counts.
// Never the same one twice: chance gives some client a fourth request in ten minutes, and a 429.
let clients = randomBytes(4).readUInt32BE()
const address = () => {
  const client = ++clients % 131072
  return `198.${18 + (client >> 16)}.${(client >> 8) % 256}.${client % 256}`
}
const phone = () => `+49 30 ${10_000_000 + randomBytes(4).readUInt32BE() % 89_999_999}`
const phones = []
const codes = []
const guest = async (route, body, { from = address(), channel = A, method = 'POST', token, path = `shopbite/${route}` } = {}) => {
  const started = Date.now()
  const response = await fetch(`${URL}/store-api/${path}`, {
    method,
    headers: { 'sw-access-key': KEY[channel], accept: 'application/json', 'content-type': 'application/json', 'x-forwarded-for': from, ...(token ? { 'sw-context-token': token } : {}) },
    body: method === 'GET' ? undefined : JSON.stringify(body),
  })
  const text = await response.text()
  let json = null
  try {
    json = JSON.parse(text)
  } catch {}
  if (json?.code) codes.push(json.code)
  return { status: response.status, json, text, headers: response.headers, code: json?.errors?.[0]?.code, meta: json?.errors?.[0]?.meta, took: Date.now() - started }
}
const wish = (startsAt, more = {}) => {
  const own = phone()
  phones.push(own.slice(-8))
  return { attemptId: randomBytes(24).toString('base64url'), people: 2, startsAt, name: GUEST, phone: own, ...more }
}
const ask = (startsAt, more, options) => guest('reservation', wish(startsAt, more), options)
const options_ = (day, time, people = 2) => guest('reservation/options', { people, day, time })
const status_ = (code) => guest('reservation/status', { code })
const cancel_ = (code) => guest('reservation/cancel', { code })
const requests = async () => (await desk('GET', `${base}/requests`)).json.reservations
const holdEnds = ({ code }, when = '- INTERVAL 1 SECOND') => sql(`UPDATE shopbite_reservation SET hold_until = UTC_TIMESTAMP(3) ${when} WHERE id = UNHEX('${idOf(code)}')`)
const idOf = (code) => Buffer.from(code, 'base64url').subarray(0, 16).toString('hex')
const count = () => Number(sql('SELECT COUNT(*) FROM shopbite_reservation'))
const NOT_AVAILABLE = [409, 'SHOPBITE__RESERVATION_NOT_AVAILABLE']
clear()

for (const mode of ['off', 'book']) {
  await manager('PATCH', `${base}/settings`, { reservations: mode })
  for (const [route, body] of [['reservation/options', { people: 2, day: FREE, time: '19:00' }], ['reservation', wish(at(FREE, '19:00'))], ['reservation/status', { code: 'x' }], ['reservation/cancel', { code: 'x' }]]) {
    const isNew = !/status|cancel/.test(route)
    equal(`${mode}: guests, ${route}`, seen(await guest(route, body)), mode === 'off' || isNew ? [409, 'SHOPBITE__RESERVATIONS_OFF'] : [404, 'SHOPBITE__RESERVATION_NOT_FOUND'])
  }
  check(`${mode}: the config of the shop is as before`, !((await guest('config', null, { method: 'GET' })).text.includes('reservations')))
}
equal('book: an answer of the staff has nothing about requests', Object.keys((await enter(at(FREE, '09:00'))).json).includes('request'), false)
sql("DELETE FROM scheduled_task WHERE name = 'shopbite.reservation.expire_requests'")
const online = (await manager('PATCH', `${base}/settings`, { reservations: 'online', daysAhead: 365 })).json
equal('online: the settings', [online.reservations, online.minimumNoticeMinutes, online.daysAhead, online.lastArrivalMinutes, online.largestOnlineGroup, online.holdMinutes], ['online', 120, 365, 60, 9, 120])
equal('online: the task is scheduled', sql("SELECT status FROM scheduled_task WHERE name = 'shopbite.reservation.expire_requests'"), 'scheduled')
equal('online: the config of the shop says what a form needs', (await guest('config', null, { method: 'GET' })).json.reservations, { largestGroup: 4, daysAhead: 365 })
clear()

// ---- what is offered can be asked for, what is not is refused
const sundayOf = (month) => {
  for (const year of [new Date().getUTCFullYear(), new Date().getUTCFullYear() + 1]) {
    const last = new Date(Date.UTC(year, month, 0))
    last.setUTCDate(last.getUTCDate() - last.getUTCDay())
    if (last > Date.now() + 9 * 86400_000) return last
  }
}
const dayBefore = (date) => new Date(date.getTime() - 86400_000).toISOString().slice(0, 10)
const [SPRING, AUTUMN] = [dayBefore(sundayOf(3)), dayBefore(sundayOf(10))]
const upcomingDay = (day) => [8, 9, 10, 11, 12, 13, 14].map(inDays).find((one) => weekday(one) === day)
const EXTRA = id()
const [TWICE, LATE, CLOSED, PUBLIC] = [upcomingDay(1), upcomingDay(3), upcomingDay(2), upcomingDay(4)]
const hours = sql(`SELECT LOWER(HEX(id)), day_of_week, opening_time, closing_time FROM shopbite_business_hour WHERE sales_channel_id = UNHEX('${A}')`).split('\n').map((row) => row.split('\t'))
sql(`DELETE FROM shopbite_business_hour WHERE sales_channel_id = UNHEX('${A}')`)
await admin('POST', '_action/sync', [
  { entity: 'shopbite_business_hour', action: 'upsert', payload: [[1, '11:40', '14:00'], [1, '17:00', '22:00'], [3, '18:00', '02:00'], [4, '18:00', '23:00'], [5, '18:00', '23:00'], [6, '18:00', '03:30']].map(([dayOfWeek, openingTime, closingTime]) => ({ id: id(), salesChannelId: A, dayOfWeek, openingTime, closingTime })) },
  { entity: 'shopbite_holiday', action: 'upsert', payload: [{ id: EXTRA, salesChannelId: A, start: `${PUBLIC}T12:00:00Z`, end: `${PUBLIC}T12:00:00Z` }] },
])
const quarters = Array.from({ length: 48 }, (_, index) => `${String(Math.floor(index / 2)).padStart(2, '0')}:${index % 2 ? '30' : '00'}`)
// The moments at which the clock in Berlin shows this: none or two in the night it is changed.
const onTheClock = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Berlin', dateStyle: 'short', timeStyle: 'short' })
const moments = (one, time) => ['+01:00', '+02:00'].map((offset) => new Date(`${one}T${time}:00${offset}`)).filter((date) => onTheClock.format(date) === `${one} ${time}`).map((date) => date.toISOString())
const agree = async (name, day, offered, extra = []) => {
  const different = []
  const found = []
  for (const time of [...quarters, ...extra]) {
    const answer = await options_(day, time)
    const isFree = answer.json.wished === 'free'
    const next = new Date(new Date(`${day}T12:00:00Z`).getTime() + 86400_000).toISOString().slice(0, 10)
    const instants = isFree ? [answer.json.options[0].startsAt] : [day, next].flatMap((one) => moments(one, time))
    if (isFree) found.push(time)
    for (const instant of instants) {
      const sent = await ask(instant)
      if ((sent.status === 201) !== isFree) {
        // Of the next morning, where the answer was about this one or the other way round.
        const own = await options_(sent.json?.day ?? day, time)
        if (own.json.wished !== 'free' || own.json.options[0].startsAt !== sent.json?.startsAt) different.push([time, answer.json.wished, instant, sent.status, sent.code])
      }
      if (isFree && (sent.json?.tables?.[0]?.name !== answer.json.options[0].table.name || sent.json?.day !== answer.json.options[0].day)) different.push([time, 'another table or day'])
      if (sent.status === 201) sql(`DELETE FROM shopbite_reservation WHERE id = UNHEX('${idOf(sent.json.code)}')`)
    }
    // Every other option can be asked for as well.
    if (!isFree) {
      for (const option of answer.json.options.slice(0, 4)) {
        const sent = await ask(option.startsAt, { roomId: option.room.id })
        if (sent.status !== 201 || sent.json.tables[0].name !== option.table.name || sent.json.day !== option.day || sent.json.endsAt !== option.endsAt) different.push([time, option, sent.status, sent.code])
        if (sent.status === 201) sql(`DELETE FROM shopbite_reservation WHERE id = UNHEX('${idOf(sent.json.code)}')`)
      }
    }
  }
  equal(`options and requests agree: ${name}`, different, [])
  equal(`options: ${name}`, [found.length, found[0], found.at(-1)], offered)
}
await agree('two openings', TWICE, [14, '12:00', '11:45'], ['11:40', '11:45', '13:15', '18:10'])
await agree('past midnight', LATE, [15, '00:00', '23:30'])
await agree('a closed day', CLOSED, [0, undefined, undefined])
// The night before is that of a day that is open.
await agree('a holiday', PUBLIC, [3, '00:00', '01:00'])
await agree('clocks go forward', SPRING, [16, '00:00', '23:30'])
await agree('clocks go back', AUTUMN, [18, '00:00', '23:30'])
// A night entered as one row or as two is the same one, for guests and for the staff.
const weekBefore = sql(`SELECT LOWER(HEX(id)), day_of_week, opening_time, closing_time FROM shopbite_business_hour WHERE sales_channel_id = UNHEX('${A}')`).split('\n').map((row) => row.split('\t'))
const everyDay = [1, 2, 3, 4, 5, 6, 7]
const NIGHTS = { 'one row': [...everyDay.map((day) => [day, '06:00', '10:00']), ...everyDay.map((day) => [day, '17:30', '02:00'])] }
NIGHTS['two rows'] = [...everyDay.flatMap((day) => [[day, '00:00', '02:00'], [day, '06:00', '10:00'], [day, '17:30', '24:00']])]
const dayAfter = (day) => new Date(new Date(`${day}T12:00:00Z`).getTime() + 86400_000).toISOString().slice(0, 10)
const nightly = {}
for (const [name, rows] of Object.entries(NIGHTS)) {
  sql(`DELETE FROM shopbite_business_hour WHERE sales_channel_id = UNHEX('${A}')`)
  await openings(rows)
  nightly[name] = {}
  // An ordinary day, a holiday, the day after it, and both nights in which the clock is changed.
  for (const day of [CLOSED, PUBLIC, dayAfter(PUBLIC), SPRING, AUTUMN]) {
    for (const time of quarters) {
      const { wished, options, reason } = (await options_(day, time)).json
      nightly[name][`${day} ${time} options`] = [wished, reason, options]
      const instant = moments(day, time)[0]
      if (instant === undefined) continue
      const sent = await ask(instant)
      nightly[name][`${day} ${time} request`] = [sent.status, sent.json.day, sent.json.startsAt, sent.json.tables, sent.meta?.wished, sent.meta?.options]
      if (sent.status === 201) sql(`DELETE FROM shopbite_reservation WHERE id = UNHEX('${idOf(sent.json.code)}')`)
      const entered = await enter(instant)
      nightly[name][`${day} ${time} entry`] = [entered.status, entered.code, entered.json.day, entered.json.startsAt]
      if (entered.status === 201) sql(`DELETE FROM shopbite_reservation WHERE id = UNHEX('${entered.json.id}')`)
    }
    nightly[name][`${day} free times`] = await freeTimes(`day=${day}&people=2`)
    nightly[name][`${day} day`] = (await desk('GET', `${base}?day=${day}`)).json.days
  }
}
// The openings of a day come in the order of their rows, which have random ids here.
const inOrder = (answer) => JSON.stringify(answer, (key, value) => (key === 'services' ? [...value].sort((a, b) => a.opensAt.localeCompare(b.opensAt)) : value))
const differ = Object.keys(nightly['one row']).filter((key) => inOrder(nightly['one row'][key]) !== inOrder(nightly['two rows'][key]))
equal(`a night in two rows: ${Object.keys(nightly['one row']).length} answers as in one row`, differ.slice(0, 5).map((key) => [key, nightly['one row'][key], nightly['two rows'][key]]), [])
equal('a night in two rows: 00:30 is in the night of the wished day', nightly['two rows'][`${CLOSED} 00:30 options`][2].map(({ day, startsAt }) => [day, startsAt.slice(0, 16)]), [[CLOSED, `${dayAfter(CLOSED)}T00:30`]])
sql(`DELETE FROM shopbite_business_hour WHERE sales_channel_id = UNHEX('${A}')`)
await openings(weekBefore.map(([, day, opens, closes]) => [Number(day), opens, closes]))

for (const tableId of [T1, T2, T3]) equal('a full evening: filled by the staff', (await enter(at(TWICE, '18:00'), { tableIds: [tableId], people: 2 })).status, 201)
await agree('a full evening', TWICE, [7, '12:00', '21:00'])
const full = (await options_(TWICE, '18:30')).json
equal('a full evening: the nearest free times', [full.wished, full.options.map(({ startsAt }) => startsAt.slice(11, 16)), full.reason], ['taken', ['19:30', '20:00', '20:30'], null])
const closed = (await options_(CLOSED, '19:00')).json
equal('a closed day: the same time on the next open days', [closed.wished, closed.options.map(({ startsAt }) => startsAt.slice(11, 16)), closed.options[0].day], ['closed', ['19:00', '19:00', '19:00'], sql(`SELECT '${LATE}' > '${CLOSED}'`) === '1' ? LATE : closed.options[0].day])
for (const [name, day, people, answer] of [['a large group', TWICE, 5, 'groupTooLarge'], ['too far away', inDays(400), 2, 'nothingFree']]) {
  equal(`${name}: please call`, (({ options, reason }) => [options, reason])((await options_(day, '19:00', people)).json), [[], answer])
}

// Open around the clock again.
sql(`DELETE FROM shopbite_business_hour WHERE sales_channel_id = UNHEX('${A}'); DELETE FROM shopbite_holiday WHERE id = UNHEX('${EXTRA}')`)
await admin('POST', '_action/sync', [{ entity: 'shopbite_business_hour', action: 'upsert', payload: hours.map(([hour, dayOfWeek, openingTime, closingTime]) => ({ id: hour, salesChannelId: A, dayOfWeek: Number(dayOfWeek), openingTime, closingTime })) }])
await manager('PATCH', `${base}/settings`, { daysAhead: 60 })
clear()

// ---- a request while it is closed is not over before anybody could see it
sql(`DELETE FROM shopbite_business_hour WHERE sales_channel_id = UNHEX('${A}')`)
await admin('POST', '_action/sync', [{ entity: 'shopbite_business_hour', action: 'upsert', payload: [{ id: id(), salesChannelId: A, dayOfWeek: weekday(FREE), openingTime: '17:00', closingTime: '23:00' }] }])
if (weekday(FREE) !== weekday(inDays(0))) {
  for (const [time, end] of [['17:15', '17:15'], ['17:45', '17:45'], ['18:15', '17:45'], ['20:00', '19:00']]) {
    equal(`closed until 17:00, a request for ${time} holds until ${end}`, (await ask(at(FREE, time), { people: 1 })).json.holdUntil, at(FREE, end))
    clear()
  }
}
sql(`DELETE FROM shopbite_business_hour WHERE sales_channel_id = UNHEX('${A}')`)
await admin('POST', '_action/sync', [{ entity: 'shopbite_business_hour', action: 'upsert', payload: hours.map(([hour, dayOfWeek, openingTime, closingTime]) => ({ id: hour, salesChannelId: A, dayOfWeek: Number(dayOfWeek), openingTime, closingTime })) }])

// ---- the life of a request
const sent = wish(at(FREE, '19:00'), { note: 'Secret note' })
const made = await guest('reservation', sent)
equal('request: stored and named', [made.status, made.json.state, made.json.tables, made.json.canCancel], [201, 'requested', [{ name: 'T1', roomName: 'Main room' }], true])
equal('request: not cached', made.headers.get('cache-control'), 'no-store, private')
const again = await guest('reservation', { ...sent, people: 4, name: 'Somebody else' })
equal('request: sent twice, stored once', [again.status, again.json, count()], [200, made.json, 1])
const looked = await status_(made.json.code)
check('status: no name, no number, no note', looked.status === 200 && ![GUEST, sent.phone, 'Secret note', idOf(made.json.code)].some((secret) => looked.text.includes(secret)), looked.json)
const forged = Buffer.from(made.json.code, 'base64url')
forged[31] ^= 1
const unknown = await status_(forged.toString('base64url'))
equal('status: a wrong code', seen(unknown), [404, 'SHOPBITE__RESERVATION_NOT_FOUND'])
equal('status: rubbish gets the same answer', (await status_('x')).text, unknown.text)
await admin('PATCH', `_action/shopbite/reservations/${B}/settings`, { reservations: 'online' })
equal('status: the code in another sales channel gets the same answer', (await guest('reservation/status', { code: made.json.code }, { channel: B })).text, unknown.text)
equal('cancel: a wrong code', (await cancel_(forged.toString('base64url'))).text, unknown.text)
await admin('PATCH', `_action/shopbite/reservations/${B}/settings`, { reservations: 'book' })
let [open] = await requests()
equal('staff: sees the request', [open.state, open.name, open.steps, open.request.cancelledBy, open.request.holdUntil], ['requested', GUEST, ['confirm', 'decline', 'move', 'change'], null, made.json.holdUntil])
equal('staff: the table is held', seen(await enter(at(FREE, '19:30'), { tableIds: [T1] })), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
equal('staff: seat, cancel and no-show need a confirmation first', [await step(open, 'seat'), await step(open, 'cancel'), await step(open, 'no-show')].map(({ code }) => code), Array(3).fill('SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE'))
open = (await step(open, 'move', { tableIds: [T2] })).json
equal('staff: moves the request before the confirmation', [open.state, open.tables[0].name], ['requested', 'T2'])
open = await twice('confirm', open, 'confirm', 'confirmed')
equal('guest: sees the confirmation and the new table', (({ state, tables, holdUntil }) => [state, tables[0].name, holdUntil])((await status_(made.json.code)).json), ['confirmed', 'T2', null])
equal('decline after the confirmation', seen(await step(open, 'decline')), [409, 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE'])
const givenUp = await cancel_(made.json.code)
equal('guest: cancels', [givenUp.status, givenUp.json.state, givenUp.json.tables, (await cancel_(made.json.code)).text === givenUp.text], [200, 'cancelled', [], true])
open = (await desk('GET', `${base}?day=${FREE}`)).json.reservations.find(({ id: one }) => one === idOf(made.json.code))
equal('staff: sees who cancelled', [open.state, open.request.cancelledBy, open.stateChangedBy], ['cancelled', 'guest', null])
equal('guest: cancelled, the table is free', (await enter(at(FREE, '19:00'), { tableIds: [T2] })).status, 201)

let two = (await ask(at(FREE, '12:00'))).json
let of = async ({ code }) => (await desk('GET', `${base}?day=${FREE}`)).json.reservations.find(({ id: one }) => one === idOf(code))
let refused = await twice('decline', await of(two), 'decline', 'declined')
equal('guest: sees that it is declined', (({ state, canCancel }) => [state, canCancel])((await status_(two.code)).json), ['declined', false])
equal('confirm after the decline', seen(await step(refused, 'confirm')), [409, 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE'])

// The hold time is over, and nothing runs that would write it down.
two = (await ask(at(FREE, '14:00'))).json
const before = await of(two)
holdEnds(two)
equal('expired: guest and staff see it at once', [(await status_(two.code)).json.state, (await of(two)).state, (await of(two)).steps, (await of(two)).revision], ['expired', 'expired', ['confirm', 'decline'], before.revision])
equal('expired: still in the list of the staff', (await requests()).map(({ state }) => state), ['expired'])
equal('expired: the table is free', (await ask(at(FREE, '14:00'))).json.tables[0].name, 'T1')
equal('expired: a late confirmation needs a free table', (({ code, meta }) => [code, meta.suggestedTableIds])(await step(before, 'confirm')), ['SHOPBITE__RESERVATION_TABLE_TAKEN', [T2]])
equal('expired: confirmed at another table', (await step(before, 'confirm', { tableIds: [T2] })).json.state, 'confirmed')
two = (await ask(at(FREE, '16:00'))).json
const seenBefore = await of(two)
holdEnds(two)
console_('scheduled-task:run-single shopbite.reservation.expire_requests')
equal('expired: the task writes it down and changes no revision', [sql(`SELECT s.technical_name FROM shopbite_reservation r JOIN state_machine_state s ON s.id = r.state_id WHERE r.id = UNHEX('${idOf(two.code)}')`), (await of(two)).revision, history({ id: idOf(two.code) })], ['expired', seenBefore.revision, 1])
equal('expired: the late answer of the staff still counts', (await step(seenBefore, 'confirm')).json.state, 'confirmed')
const early_ = wish(at(FREE, '17:00'))
two = (await guest('reservation', early_)).json
const waiting = await of(two)
const calledOff = (await ask(at(FREE, '22:00'))).json
await manager('PATCH', `${base}/settings`, { reservations: 'off' })
equal('switched off: guests get no answer', [await status_(two.code), await cancel_(two.code), await guest('reservation', early_)].map(({ code }) => code), Array(3).fill('SHOPBITE__RESERVATIONS_OFF'))
await manager('PATCH', `${base}/settings`, { reservations: 'book' })
equal('switched back: the guest still sees the request, also when it is sent again', [(await status_(two.code)).json.state, await guest('reservation', early_).then(({ status, json }) => [status, json.code === two.code])], ['requested', [200, true]])
equal('switched back: the guest still cancels', (await cancel_(calledOff.code)).json.state, 'cancelled')
equal('switched back: nothing new', [(await ask(at(FREE, '23:00'))).code, (await options_(FREE, '23:00')).code], Array(2).fill('SHOPBITE__RESERVATIONS_OFF'))
equal('switched back: the staff still answers', [(await requests()).some(({ id: one }) => one === waiting.id), (await step(waiting, 'confirm')).json.state], [true, 'confirmed'])
await manager('PATCH', `${base}/settings`, { reservations: 'online' })
equal('switched on again: the guest sees the confirmation', (await status_(two.code)).json.state, 'confirmed')
two = (await ask(at(FREE, '09:00'))).json
await step(await of(two), 'confirm')
sql(`UPDATE shopbite_reservation SET starts_at = UTC_TIMESTAMP(3) - INTERVAL 1 MINUTE, ends_at = UTC_TIMESTAMP(3) + INTERVAL 60 MINUTE WHERE id = UNHEX('${idOf(two.code)}')`)
equal('guest: cannot cancel once the visit has begun', (({ status, code, meta }) => [status, code, meta.reservation.canCancel])(await cancel_(two.code)), [409, 'SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE', false])
clear()

// ---- the telephone number is for the staff only
const NUMBER = '+49 30 5550123'
// The hold time runs from the moment of the request, so its end is compared on its own.
const holds = []
const withoutIds = ({ status, json }) => {
  if (json.holdUntil) holds.push(Date.parse(json.holdUntil))
  return [status, { ...json, code: null, tables: null, holdUntil: null }]
}
const cleanNumber = [withoutIds(await options_(FREE, '12:00')), withoutIds(await ask(at(FREE, '12:00'), { phone: NUMBER }))]
clear()
const sameOnes = []
for (const [time, own] of [['15:00', '030/5550123'], ['18:00', '0049 (0)30 555 01 23'], ['21:00', '040 5550123'], ['09:00', NUMBER]]) sameOnes.push((await ask(at(FREE, time), { phone: own })).json)
holdEnds(sameOnes[3])
equal('number: every answer to a guest is the same with requests that have it', [withoutIds(await options_(FREE, '12:00')), withoutIds(await ask(at(FREE, '12:00'), { phone: NUMBER }))], cleanNumber)
check('number: nor does the hold time depend on it', holds.length === 2 && holds[1] >= holds[0] && holds[1] - holds[0] < 30_000, holds)
equal('number: the staff sees how many others have it', (await requests()).map(({ startsAt, request }) => `${startsAt.slice(11, 16)} ${request.sameNumber}`).sort(), ['09:00 3', '12:00 3', '15:00 3', '18:00 3', '21:00 0'])
await step(await of(sameOnes[0]), 'decline')
equal('number: an answered request counts no more', [(await of(sameOnes[1])).request.sameNumber, (await of(sameOnes[0])).request.sameNumber], [2, null])
equal('number: a name that shows nothing', seen(await ask(at(FREE, '12:00'), { name: '\u3164' })), [400, 'SHOPBITE__RESERVATION_INVALID'])
clear()

// ---- requests: the order, and more than the list has room for
const ordered = {}
for (const time of ['20:00', '08:00', '16:00', '12:00']) ordered[time] = (await ask(at(FREE, time))).json
holdEnds(ordered['20:00'], '+ INTERVAL 50 MINUTE')
holdEnds(ordered['08:00'], '+ INTERVAL 70 MINUTE')
holdEnds(ordered['16:00'], '- INTERVAL 1 MINUTE')
holdEnds(ordered['12:00'], '- INTERVAL 9 MINUTE')
const list = async () => (await desk('GET', `${base}/requests`)).json
equal('requests: the next hold end first, then the expired ones by their visit', [(await list()).truncated, (await list()).reservations.map(({ startsAt }) => startsAt.slice(11, 16))], [false, ['20:00', '08:00', '12:00', '16:00']])
sql(`INSERT INTO shopbite_reservation (id, sales_channel_id, state_id, attempt_id, revision, day, starts_at, ends_at, people, name, phone, created_at, is_online, hold_until)
  SELECT UNHEX(REPLACE(UUID(), '-', '')), r.sales_channel_id, r.state_id, UUID(), 1, r.day, r.starts_at + INTERVAL n.n DAY, r.ends_at + INTERVAL n.n DAY, 2, r.name, '030 7777777', r.created_at, 1, UTC_TIMESTAMP(3) - INTERVAL 1 SECOND
  FROM shopbite_reservation r JOIN (WITH RECURSIVE n AS (SELECT 1 AS n UNION ALL SELECT n + 1 FROM n WHERE n < 120) SELECT n FROM n) n WHERE r.id = UNHEX('${idOf(ordered['12:00'].code)}')`)
const cut = await list()
equal('requests: rubbish hides neither a request nor the next visits', [cut.truncated, cut.reservations.length, cut.reservations.slice(0, 4).map(({ startsAt }) => startsAt.slice(11, 16))], [true, 100, ['20:00', '08:00', '12:00', '16:00']])
clear()

// ---- a request moved to a visit that is about to begin, and one an administrator confirms past the plugin
two = (await ask(at(FREE, '12:00'))).json
const soon = Math.ceil((Date.now() + 120_000) / 60_000) * 60_000
const broughtForward = await step(await of(two), 'move', { startsAt: new Date(soon).toISOString().replace('.000Z', 'Z') })
equal('move: a request holds until its visit begins at the latest', [broughtForward.status, broughtForward.json.state, Date.parse(broughtForward.json.request?.holdUntil)], [200, 'requested', soon])
clear()
two = (await ask(at(FREE, '12:00'))).json
await admin('POST', `_action/state-machine/shopbite_reservation/${idOf(two.code)}/state/confirm`)
holdEnds(two, '- INTERVAL 40 DAY')
equal('confirmed through Shopware: the hold time says nothing any more', [(await of(two)).state, (await of(two)).request, (await status_(two.code)).json.state], ['confirmed', { holdUntil: null, cancelledBy: null, sameNumber: null }, 'confirmed'])
console_('scheduled-task:run-single shopbite.reservation.delete_old')
equal('confirmed through Shopware: not deleted before the visit', count(), 1)
clear()

// ---- an administrator changes the state past the plugin: what an earlier state has left says nothing
const pastThePlugin = async (reservation, action) => equal(`past the plugin: ${action}`, (await admin('POST', `_action/state-machine/shopbite_reservation/${reservation}/state/${action}`)).status, 200)
const cancelledLongAgo = () => sql(`UPDATE shopbite_reservation SET cancelled_at = cancelled_at - INTERVAL 31 DAY`)
const cancelledNow = () => sql(`SELECT cancelled_at > UTC_TIMESTAMP(3) - INTERVAL 1 MINUTE FROM shopbite_reservation`)
for (const [who, cancelAgain] of [['guest', () => cancel_(two.code)], ['staff', async () => step((await of(two)) ?? { id: idOf(two.code) }, 'cancel')]]) {
  two = (await ask(at(FREE, '12:00'))).json
  await cancel_(two.code)
  await pastThePlugin(idOf(two.code), 'restore')
  cancelledLongAgo()
  equal(`restored through Shopware: the list shows it (${who})`, (({ state, request } = {}) => [state, request?.cancelledBy])(await of(two)), ['confirmed', null])
  equal(`restored through Shopware: so does its own page (${who})`, (await desk('GET', `${base}/free-tables?reservationId=${idOf(two.code)}`)).status, 200)
  equal(`restored through Shopware: and the guest sees it (${who})`, (({ state, canCancel }) => [state, canCancel])((await status_(two.code)).json), ['confirmed', true])
  console_('scheduled-task:run-single shopbite.reservation.delete_old')
  equal(`restored through Shopware: not deleted before the visit (${who})`, count(), 1)
  await cancelAgain()
  equal(`restored through Shopware: cancelled again, from now on (${who})`, [(await of(two))?.state, (await of(two))?.request.cancelledBy, cancelledNow()], ['cancelled', who, '1'])
  cancelledLongAgo()
  equal(`restored through Shopware: cancelled again, hidden in time (${who})`, [await of(two), (await status_(two.code)).status], [undefined, 404])
  clear()
}

let up = await seat(minutesAgo(30), T1)
await step(up, 'free')
await pastThePlugin(up.id, 'take_back')
const upNow = async () => (await desk('GET', `${base}?day=${up.day}`)).json.reservations.find(({ id: one }) => one === up.id)
equal('taken back through Shopware: not freed any more', (({ state, freedAt }) => [state, freedAt])(await upNow()), ['confirmed', null])
equal('taken back through Shopware: the table counts it', (await desk('GET', `${base}/tables`)).json.rooms[0].tables[0].upcoming, 1)
equal('taken back through Shopware: the table is taken', seen(await walkInOf({ tableIds: [T1] })), [409, 'SHOPBITE__RESERVATION_TABLE_TAKEN'])
equal('taken back through Shopware: seated and not freed', (({ state, freedAt }) => [state, freedAt])((await step(await upNow(), 'seat')).json), ['seated', null])
clear()

// The table of ReservationStoreTest::states() in the database: one field of a visit to come is old.
const inEveryState = []
for (const [state, field] of ['requested', 'expired', 'declined', 'cancelled', 'confirmed', 'seated', 'no_show'].flatMap((state) => ['cancelled_at', 'hold_until'].map((field) => [state, field]))) {
  const one = (await enter(at(FREE, '12:00'), { tableIds: [T1] })).json
  sql(`UPDATE shopbite_reservation SET cancelled_at = UTC_TIMESTAMP(3), hold_until = UTC_TIMESTAMP(3) + INTERVAL 1 HOUR,
    state_id = (SELECT s.id FROM state_machine_state s INNER JOIN state_machine m ON m.id = s.state_machine_id WHERE m.technical_name = 'shopbite_reservation.state' AND s.technical_name = '${state}') WHERE id = UNHEX('${one.id}');
    UPDATE shopbite_reservation SET ${field} = ${field} - INTERVAL 31 DAY WHERE id = UNHEX('${one.id}');
    DELETE FROM shopbite_reservation_table_assignment`)
  inEveryState.push([one.id, `${state} ${field}`])
}
const ended = ['requested hold_until', 'expired hold_until', 'declined cancelled_at', 'cancelled cancelled_at']
const isShown = await listed(FREE)
equal('an old field hides a visit to come only in its own state', inEveryState.filter(([one]) => !isShown.includes(one)).map(([, name]) => name), ended)
console_('scheduled-task:run-single shopbite.reservation.delete_old')
const isStored = sql(`SELECT LOWER(HEX(id)) FROM shopbite_reservation`).split('\n')
equal('an old field deletes a visit to come only in its own state', inEveryState.filter(([one]) => !isStored.includes(one)).map(([, name]) => name), ended)
clear()

// ---- a repeated cancellation does not wait for the staff
two = (await ask(at(FREE, '12:00'))).json
await cancel_(two.code)
const holder = sqlMeanwhile(`START TRANSACTION; SELECT * FROM shopbite_reservation_settings FOR UPDATE; SELECT SLEEP(4); ROLLBACK;`)
await sleep(1000)
const cancelledAgain = await cancel_(two.code)
check('cancel: once more, without a wait for the lock', cancelledAgain.status === 200 && cancelledAgain.took < 2500, [cancelledAgain.status, cancelledAgain.took])
await holder
clear()

// ---- two guests at once
const day = openDays[0]
results = []
for (let round = 0; round < 24; round += 3) {
  await enter(at(day, clock(round)), { tableIds: [T3] })
  const answers = await Promise.all(Array.from({ length: parallel }, () => ask(at(day, clock(round)), { people: 4 })))
  results.push(`${tally(answers)} ${answers.filter(({ status }) => status === 409).every(({ code, meta }) => code === NOT_AVAILABLE[1] && meta.options.length > 0)}`)
}
equal(`race: ${parallel} guests for the last table, 8 rounds, one is stored each time, the others get other times`, [...new Set(results)], [`${expected} true`])
equal('race: in the database too', sql(`SELECT COUNT(*) FROM shopbite_reservation WHERE is_online = 1`), '8')
clear()
let pair = await Promise.all([ask(at(day, '12:00'), { people: 3, roomId: ROOM }), ask(at(day, '12:00'), { people: 3, roomId: ROOM })])
equal('race: another table of the room is free, both get one', [tally(pair), pair.map(({ json }) => json.tables[0].name).sort()], ['201,201', ['T2', 'T3']])
clear()
results = []
for (let round = 0; round < 24; round += 3) {
  const same = wish(at(day, clock(round)))
  const from = address()
  const answers = await Promise.all(Array.from({ length: 3 }, () => guest('reservation', same, { from })))
  results.push(`${tally(answers)} ${new Set(answers.map(({ json }) => json.code)).size} ${count()}`)
  clear()
}
equal('race: the same request at once is stored once', [...new Set(results)], ['200,200,201 1 1'])
results = []
for (let round = 0; round < 24; round += 3) {
  const one = (await ask(at(day, clock(round)))).json
  const [row] = await requests()
  const [byStaff, byGuest] = await Promise.all([step(row, round % 2 ? 'confirm' : 'decline'), cancel_(one.code)])
  results.push([byGuest.status, ['cancelled', 'declined'].includes(byGuest.json.state), (await status_(one.code)).json.state === byGuest.json.state, byStaff.status === 200 || byStaff.code === 'SHOPBITE__RESERVATION_CHANGED'].join())
  clear()
}
equal('race: the staff answers while the guest cancels, both see one end', [...new Set(results)], ['200,true,true,true'])

// ---- limits
const meanwhileMemory = async (work) => {
  let peak = 0
  let isRunning = true
  const read = () => Number(execSync(MEMORY, { encoding: 'utf8' })) / 1048576
  const atRest = read()
  const watch = (async () => {
    while (isRunning) {
      peak = Math.max(peak, read())
      await sleep(200)
    }
  })()
  const done = await work()
  isRunning = false
  await watch
  return [done, atRest, peak]
}
const slots = openDays.slice(0, 4).flatMap((one) => Array.from({ length: 12 }, (_, index) => at(one, clock(2 * index))))
const flood = async (name, requests_, limit, more = []) => {
  const started = Date.now()
  const [answers, atRest, peak] = await meanwhileMemory(() => Promise.all(requests_.map((send) => send())))
  const statuses = Object.fromEntries([...new Set(answers.map(({ status }) => status))].sort().map((status) => [status, answers.filter((answer) => answer.status === status).length]))
  const slowest = Math.max(...answers.map(({ took }) => took))
  console.log(`     ${name}: ${answers.length} requests in ${Date.now() - started} ms, slowest ${slowest} ms, memory ${Math.round(atRest)} to ${Math.round(peak)} MiB, ${JSON.stringify(statuses)}`)
  equal(`flood, ${name}: stored rows`, count(), limit)
  check(`flood, ${name}: nothing but an answer`, Object.keys(statuses).every((status) => ['200', '201', '404', '409', '429', '503', ...more].includes(status)), statuses)
  check(`flood, ${name}: answered within 30 seconds, below 1 GiB more`, slowest < 30_000 && peak - atRest < 1024, [slowest, atRest, peak])
  return answers
}
const one = address()
let answers = await flood('one client', Array.from({ length: 150 }, (_, index) => () => ask(slots[index % slots.length], {}, { from: one })), 3)
check('flood, one client: is told when to try again', answers.some(({ status, code, headers }) => status === 429 && code === 'SHOPBITE__RESERVATION_TOO_MANY_REQUESTS' && Number(headers.get('retry-after')) > 0), answers.at(-1).json)
clear()
const network = `2001:db8:${randomBytes(2).toString('hex')}:${randomBytes(2).toString('hex')}`
await flood('one IPv6 network', Array.from({ length: 40 }, (_, index) => () => ask(slots[index % slots.length], {}, { from: `${network}::${(index + 1).toString(16)}` })), 3)
clear()
answers = await flood('many clients', Array.from({ length: 200 }, (_, index) => () => ask(slots[index % slots.length])), 20)
equal('flood, many clients: please call', (await options_(FREE, '19:00')).json.reason, 'tooManyRequests')
equal('flood, many clients: the staff can still enter', (await enter(at(FREE, '19:00'))).status, 201)
equal('flood, many clients: the staff sees all of them', (await requests()).length, 20)
clear()
await flood('many clients for one evening', Array.from({ length: 60 }, () => () => ask(at(FREE, '19:00'))), 2)
equal('flood, one evening: a table is left for the staff', (await enter(at(FREE, '19:00'))).status, 201)
clear()
// Anybody can send any number: it neither says anything to a guest nor keeps its owner out.
const number = '+49 30 5550123'
answers = await flood('one telephone number', Array.from({ length: 40 }, (_, index) => () => ask(slots[index], { phone: index % 2 ? number : '030/555-0123' })), 20)
equal('flood, one telephone number: the staff sees how many others have it', [...new Set((await requests()).map(({ request }) => request.sameNumber))], [19])
clear()
await flood('many clients who only look', Array.from({ length: 200 }, (_, index) => () => guest('reservation/options', { people: 2, day: openDays[index % openDays.length], time: '19:00' })), 0)
const reader = address()
await flood('one client who tries codes', Array.from({ length: 150 }, () => () => guest('reservation/status', { code: randomBytes(32).toString('base64url') }, { from: reader })), 0)

// ---- the tables in the account of a customer: the tables in the doc comment of GuestDesk
const mails = []
{
  clear()
  const NO_LOGIN = [403, 'FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN']
  const NOT_FOUND = [404, 'SHOPBITE__RESERVATION_NOT_FOUND']
  const PASSWORD = 'a-password-of-a-test-1'
  const domain = sql(`SELECT url FROM sales_channel_domain WHERE sales_channel_id = UNHEX('${A}') LIMIT 1`)
  const [country, salutation] = sql(`SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = UNHEX('${A}'); SELECT LOWER(HEX(id)) FROM salutation LIMIT 1`).split('\n')
  const shop = (path, body, options = {}) => guest(null, body, { path, ...options })
  const register = async (more = {}) => {
    const email = `guest-${randomBytes(6).toString('hex')}@example.com`
    mails.push(email)
    const answer = await shop('account/register', {
      email, password: PASSWORD, salutationId: salutation, firstName: 'Account', lastName: GUEST, acceptedDataProtection: true, storefrontUrl: domain,
      billingAddress: { street: 'Teststr. 1', zipcode: '12345', city: 'Musterstadt', countryId: country }, ...more,
    })
    if (answer.status !== 200) throw new Error(`register: ${answer.status} ${answer.text}`)
    return { email, id: answer.json.id, token: answer.headers.get('sw-context-token') }
  }
  const login = async ({ email }, channel = A) => (await shop('account/login', { username: email, password: PASSWORD }, { channel })).headers.get('sw-context-token')
  const mine = (token, body = {}, options = {}) => guest('account/reservations', body, { token, ...options })
  const mineOne = (token, one, options = {}) => guest(`account/reservations/${one}`, {}, { token, ...options })
  const mineCancel = (token, one, options = {}) => guest(`account/reservations/${one}/cancel`, {}, { token, ...options })
  const linkOf = (code) => sql(`SELECT IFNULL(LOWER(HEX(customer_id)), 'none') FROM shopbite_reservation WHERE id = UNHEX('${code.length === 32 ? code : idOf(code)}')`)
  const accountOf = (one, json) => ({ id: one, isUpcoming: json.canCancel || json.state === 'confirmed', ...json })
  const [anna, ben] = [await register(), await register()]
  const withoutAccount = await register({ guest: true })

  // The migration again, and again after one that broke off: reservations that are there stay as they are.
  const schema = () => sql('SHOW CREATE TABLE shopbite_reservation')
  const older = (await ask(at(FREE, '08:00'))).json
  const wholeRow = () => sql(`SELECT * FROM shopbite_reservation WHERE id = UNHEX('${idOf(older.code)}')`)
  const [schemaBefore, rowBefore] = [schema(), wholeRow()]
  const migrateAgain = () => {
    sql("DELETE FROM migration WHERE class LIKE '%ReservationCustomer'")
    console_('database:migrate ShopBitePlugin --all')
  }
  migrateAgain()
  equal('migration: a second run changes nothing', [schema(), wholeRow()], [schemaBefore, rowBefore])
  sql('ALTER TABLE shopbite_reservation DROP FOREIGN KEY `fk.shopbite_reservation.customer_id`')
  migrateAgain()
  equal('migration: a run that broke off is finished', [schema(), wholeRow()], [schemaBefore, rowBefore])
  clear()

  // Whose it is
  const byAnna = wish(at(FREE, '12:00'))
  const [asGuest, asAnna] = [await ask(at(FREE, '12:00')), await guest('reservation', byAnna, { token: anna.token })]
  equal('account: the answer to a request is the same', [asAnna.status, Object.keys(asAnna.json), asAnna.json.state], [201, Object.keys(asGuest.json), 'requested'])
  equal('account: the request belongs to who was logged in, one without a login to nobody', [linkOf(asAnna.json.code), linkOf(asGuest.json.code)], [anna.id, 'none'])
  equal('account: nobody by an order without an account', linkOf((await guest('reservation', wish(at(FREE, '14:00')), { token: withoutAccount.token })).json.code), 'none')
  equal('account: nor an entry of the staff', linkOf((await enter(at(FREE, '16:00'))).json.id), 'none')
  equal('account: the body names no customer', seen(await guest('reservation', { ...wish(at(FREE, '18:00')), customerId: ben.id }, { token: anna.token })), [400, 'SHOPBITE__RESERVATION_INVALID'])
  const beforeLogin = wish(at(FREE, '18:00'))
  const asked1 = await guest('reservation', beforeLogin)
  const asked2 = await guest('reservation', beforeLogin, { token: anna.token })
  equal('account: asked for before the login, sent again after it: not taken over', [asked2.status, asked2.json, linkOf(asked2.json.code)], [200, asked1.json, 'none'])
  const annas = idOf(asAnna.json.code)
  check('account: the staff sees nothing of the account', ![anna.id, anna.email].some((secret) => JSON.stringify([asAnna.json]).includes(secret)) && !(JSON.stringify(await requests()).includes(anna.id)) && !(JSON.stringify(await requests()).includes(anna.email)))

  // On another device
  const laptop = await login(anna)
  const inList = await mine(laptop)
  equal('account: the list on another device', [inList.status, inList.json.total, inList.json.upcoming, inList.json.reservations], [200, 1, 1, [accountOf(annas, (await status_(asAnna.json.code)).json)]])
  equal('account: not cached', inList.headers.get('cache-control'), 'no-store, private')
  check('account: no name, no number, no code', ![GUEST, byAnna.phone, asAnna.json.code].some((secret) => inList.text.includes(secret)), inList.json)
  equal('account: one of them', (await mineOne(laptop, annas)).json, inList.json.reservations[0])

  // Not theirs: one answer for all of it
  const nothing = await mineOne(laptop, id())
  equal('foreign: an unknown id', seen(nothing), NOT_FOUND)
  const inB = await login(anna, B)
  await admin('PATCH', `_action/shopbite/reservations/${B}/settings`, { reservations: 'online' })
  const foreign = []
  for (const call of [mineOne, mineCancel]) {
    foreign.push(await call(ben.token, annas), await call(laptop, idOf(asGuest.json.code)), await call(laptop, idOf(asked1.json.code)), await call(laptop, 'x'), await call(laptop, annas.toUpperCase()), await call(laptop, `${annas}%0A`), await call(inB, annas, { channel: B }))
  }
  equal('foreign: of somebody else, without a link, no id, another sales channel: the same answer', [...new Set(foreign.map(({ status, text }) => `${status} ${text}`))], [`404 ${nothing.text}`])
  equal('foreign: the lists are empty', [(await mine(ben.token)).json.total, (await mine(inB, {}, { channel: B })).json], [0, { total: 0, upcoming: 0, page: 1, limit: 20, reservations: [] }])
  equal('foreign: nothing was cancelled', (await status_(asAnna.json.code)).json.state, 'requested')
  await admin('PATCH', `_action/shopbite/reservations/${B}/settings`, { reservations: 'book' })
  equal('no login: refused', [await mine(), await mineOne(undefined, annas), await mineCancel(undefined, annas), await mine('x'.repeat(32)), await mine(withoutAccount.token), await mineCancel(withoutAccount.token, annas)].map(seen), Array(6).fill(NO_LOGIN))
  sql(`UPDATE customer SET bound_sales_channel_id = UNHEX('${A}') WHERE id = UNHEX('${anna.id}')`)
  equal('bound to a sales channel: a login there, none elsewhere', [(await mine(laptop)).status, seen(await mine(inB, {}, { channel: B }))], [200, NO_LOGIN])
  sql(`UPDATE customer SET bound_sales_channel_id = NULL WHERE id = UNHEX('${anna.id}')`)

  // Cancelled there, seen by the staff
  const cancelledThere = await mineCancel(laptop, annas)
  equal('account: cancelled on the other device', [cancelledThere.status, cancelledThere.json], [200, accountOf(annas, (await status_(asAnna.json.code)).json)])
  equal('account: again gives the same', (await mineCancel(laptop, annas)).text, cancelledThere.text)
  const inBook = (await desk('GET', `${base}?day=${FREE}`)).json.reservations.find((one) => one.id === annas)
  equal('account: the staff sees who cancelled', [inBook.state, inBook.request.cancelledBy, inBook.stateChangedBy, history({ id: annas })], ['cancelled', 'guest', null, 1])
  clear()

  // Every state at every time: the list, the page and the cancellation say what the code says.
  const asked3 = (await guest('reservation', wish(at(FREE, '12:00')), { token: laptop })).json
  const walked_ = []
  for (const state of ['requested', 'expired', 'declined', 'cancelled', 'confirmed', 'seated', 'freed', 'no_show']) {
    for (const [when, begins] of [['before', 60], ['during', -30], ['after', -240], ['long before', 3000]]) {
      const copy = id()
      sql(`INSERT INTO shopbite_reservation (id, sales_channel_id, customer_id, state_id, attempt_id, revision, day, starts_at, ends_at, people, name, phone, created_at, is_online, hold_until, cancelled_at, freed_at)
        SELECT UNHEX('${copy}'), r.sales_channel_id, r.customer_id, s.id, UUID(), 1, r.day, UTC_TIMESTAMP(3) + INTERVAL ${begins} MINUTE, UTC_TIMESTAMP(3) + INTERVAL ${begins + 90} MINUTE, 2, r.name, r.phone, r.created_at, 1,
          UTC_TIMESTAMP(3) + INTERVAL ${state === 'requested' ? begins - 30 : -60} MINUTE, UTC_TIMESTAMP(3), ${state === 'freed' ? 'UTC_TIMESTAMP(3)' : 'NULL'}
        FROM shopbite_reservation r JOIN state_machine_state s JOIN state_machine m ON m.id = s.state_machine_id WHERE m.technical_name = 'shopbite_reservation.state' AND s.technical_name = '${state === 'freed' ? 'seated' : state}' AND r.id = UNHEX('${idOf(asked3.code)}')`)
      walked_.push([copy, `${state} ${when}`, begins])
    }
  }
  sql(`DELETE FROM shopbite_reservation WHERE id = UNHEX('${idOf(asked3.code)}')`)
  const pages = []
  for (let page = 1; page <= 4; page++) pages.push((await mine(laptop, { page, limit: 10 })).json)
  const everything = pages.flatMap(({ reservations }) => reservations)
  equal('list: the pages have each of them once', [pages.map(({ total, reservations }) => [total, reservations.length]), new Set(everything.map((one) => one.id)).size], [[[32, 10], [32, 10], [32, 10], [32, 2]], 32])
  const comes = everything.filter(({ isUpcoming }) => isUpcoming)
  const nameOf = (one) => walked_.find(([copy]) => copy === one.id)[1]
  equal('list: what is to come', comes.map(nameOf).sort(), ['confirmed before', 'confirmed during', 'confirmed long before', 'expired before', 'expired long before', 'requested before', 'requested long before', 'seated before', 'seated during', 'seated long before'])
  equal('list: the count, and they are first', [pages[0].upcoming, everything.slice(0, comes.length).every(({ isUpcoming }) => isUpcoming)], [comes.length, true])
  const starts = (list_) => list_.map(({ startsAt }) => Date.parse(startsAt))
  equal('list: to come the next one first, then the latest first', [starts(comes), starts(everything.slice(comes.length))], [starts(comes).sort((a, b) => a - b), starts(everything.slice(comes.length)).sort((a, b) => b - a)])
  equal('list: too much is refused', [seen(await mine(laptop, { limit: 51 })), seen(await mine(laptop, { page: 0 })), (await mine(laptop, { page: 1000 })).json.reservations], [[400, 'SHOPBITE__RESERVATION_INVALID'], [400, 'SHOPBITE__RESERVATION_INVALID'], []])
  const differs = []
  for (const one of everything) {
    const page = (await mineOne(laptop, one.id)).json
    if (JSON.stringify(page) !== JSON.stringify(one)) differs.push([nameOf(one), 'page', page, one])
    const answer = await mineCancel(laptop, one.id)
    const wanted = one.canCancel ? [200, 'cancelled'] : ['cancelled', 'declined'].includes(one.state) ? [200, one.state] : [409, one.state]
    const got = [answer.status, answer.json.state ?? answer.meta.reservation.state]
    if (JSON.stringify(got) !== JSON.stringify(wanted) || history({ id: one.id }) !== (one.canCancel ? 1 : 0)) differs.push([nameOf(one), 'cancel', got, wanted])
  }
  equal('account: every state at every time: its page is the entry of the list, and it is cancelled exactly while canCancel', differs, [])
  clear()

  // Requests online off, and the book off
  const kept_ = (await guest('reservation', wish(at(FREE, '12:00')), { token: laptop })).json
  await manager('PATCH', `${base}/settings`, { reservations: 'off' })
  equal('switched off: the account gets no answer', [await mine(laptop), await mineOne(laptop, idOf(kept_.code)), await mineCancel(laptop, idOf(kept_.code))].map(seen), Array(3).fill([409, 'SHOPBITE__RESERVATIONS_OFF']))
  await manager('PATCH', `${base}/settings`, { reservations: 'book' })
  equal('only the book: the account still shows and cancels', [(await mine(laptop)).json.upcoming, (await mineOne(laptop, idOf(kept_.code))).json.state, (await mineCancel(laptop, idOf(kept_.code))).json.state], [1, 'requested', 'cancelled'])
  await manager('PATCH', `${base}/settings`, { reservations: 'online' })
  clear()

  // Two at once
  results = []
  for (let round = 0; round < 24; round += 3) {
    const one = (await guest('reservation', wish(at(day, clock(round))), { token: laptop })).json
    const [row] = await requests()
    const [byStaff, ...cancels] = await Promise.all([step(row, round % 2 ? 'confirm' : 'decline'), mineCancel(laptop, idOf(one.code)), mineCancel(laptop, idOf(one.code)), cancel_(one.code)])
    const end = (await status_(one.code)).json.state
    results.push([cancels.every(({ status, json }) => status === 200 && json.state === end), ['cancelled', 'declined'].includes(end), byStaff.status === 200 || byStaff.code === 'SHOPBITE__RESERVATION_CHANGED', history({ id: idOf(one.code) }) === (byStaff.status === 200 && end === 'cancelled' ? 2 : 1)].join())
    clear()
  }
  equal('race: the staff answers while the customer cancels twice and the code once, all see one end', [...new Set(results)], ['true,true,true,true'])

  // The book is held, the login ends meanwhile, then the request goes on.
  const whileHeld = async (send, meanwhile_) => {
    const holds_ = sqlMeanwhile('START TRANSACTION; SELECT * FROM shopbite_reservation_settings FOR UPDATE; SELECT SLEEP(3); ROLLBACK;')
    await sleep(700)
    const answer = send()
    await sleep(700)
    await meanwhile_()
    await holds_
    return answer
  }
  const [phoneOfCarl, carl] = await (async () => { const one = await register(); return [one.token, one] })()
  let late_ = await whileHeld(() => guest('reservation', wish(at(FREE, '12:00')), { token: phoneOfCarl }), () => shop('account/logout', {}, { token: phoneOfCarl }))
  equal('logout while the request waits: it goes on with the login it began with', [late_.status, linkOf(late_.json.code)], [201, carl.id])
  equal('logout: the token opens no account', seen(await mine(phoneOfCarl)), NO_LOGIN)
  equal('logout: a request with it belongs to nobody', linkOf((await guest('reservation', wish(at(FREE, '14:00')), { token: phoneOfCarl })).json.code), 'none')
  const again_ = await login(carl)
  equal('login again: the account brings the table back', (await mine(again_)).json.reservations.map((one) => one.id), [idOf(late_.json.code)])

  const deletesAccount = (token) => shop('account/customer', null, { token, method: 'DELETE' })
  const carls = late_.json
  late_ = await whileHeld(() => mineCancel(again_, idOf(carls.code)), () => deletesAccount(again_))
  equal('account deleted while the cancellation waits: 404, nothing is cancelled', [seen(late_), (await status_(carls.code)).json.state, linkOf(carls.code), history({ id: idOf(carls.code) })], [NOT_FOUND, 'requested', 'none', 0])
  equal('account deleted: no customer, the code still opens the table and cancels it', [sql(`SELECT COUNT(*) FROM customer WHERE id = UNHEX('${carl.id}')`), (await cancel_(carls.code)).json.state], ['0', 'cancelled'])
  equal('account deleted: the token opens nothing', seen(await mine(again_)), NO_LOGIN)
  const dora = await register()
  late_ = await whileHeld(() => guest('reservation', wish(at(FREE, '16:00')), { token: dora.token }), () => deletesAccount(dora.token))
  equal('account deleted while the request waits: stored, without a link', [late_.status, late_.json.state, linkOf(late_.json.code)], [201, 'requested', 'none'])

  // The deletion of the account has begun and is not committed.
  const whileDeleted = async (customerId, send) => {
    const deletes = sqlMeanwhile(`START TRANSACTION; DELETE FROM customer WHERE id = UNHEX('${customerId}'); SELECT SLEEP(3); COMMIT;`)
    await sleep(1000)
    const answer = await send()
    await deletes
    return answer
  }
  const emil = await register()
  late_ = await whileDeleted(emil.id, () => guest('reservation', wish(at(FREE, '20:00')), { token: emil.token }))
  equal('account being deleted: the request is stored, without a link', [late_.status, linkOf(late_.json.code)], [201, 'none'])
  const fritz = await register()
  const fritzs = (await guest('reservation', wish(at(FREE, '22:00')), { token: fritz.token })).json
  late_ = await whileDeleted(fritz.id, () => mineCancel(fritz.token, idOf(fritzs.code)))
  const endsAs = (await status_(fritzs.code)).json.state
  check('account being deleted: cancelled, or busy and nothing changed', (late_.status === 200 && endsAs === 'cancelled') || (late_.status === 503 && late_.code === 'SHOPBITE__RESERVATION_BUSY' && endsAs === 'requested'), [late_.status, late_.json, endsAs])
  console.log(`     account being deleted: the cancellation got ${late_.status}`)
  equal('account being deleted: no link, and no account to cancel with', [linkOf(fritzs.code), seen(await mineCancel(fritz.token, idOf(fritzs.code)))], ['none', NO_LOGIN])
  clear()

  // Deleted in the Administration, and the deletion period
  const gerd = await register()
  const gerds = (await guest('reservation', wish(at(FREE, '12:00')), { token: gerd.token })).json
  equal('deletion: the account in the Administration', (await admin('DELETE', `customer/${gerd.id}`)).status, 204)
  equal('deletion: the reservation stays for the staff and the code, without a link', [(await requests()).map((one) => one.id), (await status_(gerds.code)).status, linkOf(gerds.code)], [[idOf(gerds.code)], 200, 'none'])
  const ofAnna = (await guest('reservation', wish(at(FREE, '14:00')), { token: laptop })).json
  sql(`UPDATE shopbite_reservation SET hold_until = hold_until - INTERVAL 40 DAY`)
  equal('deletion: past its period the account does not show it, before the task runs', [(await mine(laptop)).json.total, seen(await mineOne(laptop, idOf(ofAnna.code))), seen(await mineCancel(laptop, idOf(ofAnna.code)))], [0, NOT_FOUND, NOT_FOUND])
  console_('scheduled-task:run-single shopbite.reservation.delete_old')
  equal('deletion: the task takes them along, with a link and without', [count(), sql(`SELECT COUNT(*) FROM customer WHERE id = UNHEX('${anna.id}')`)], [0, '1'])

  // Floods
  const someone = (await guest('reservation', wish(at(FREE, '12:00')), { token: laptop })).json
  answers = await flood('the account without a login', Array.from({ length: 200 }, (_, index) => () => [mine, (token) => mineOne(token, idOf(someone.code)), (token) => mineCancel(token, idOf(someone.code))][index % 3]()), 1, ['403'])
  equal('flood, without a login: all are refused', answers.every(({ status }) => status === 403), true)
  const fromOne = address()
  answers = await flood('the account of one client', Array.from({ length: 150 }, (_, index) => () => index % 2 ? mine(laptop, {}, { from: fromOne }) : mineCancel(laptop, id(), { from: fromOne })), 1)
  equal('flood, the account of one client: as many as the limit', [answers.filter(({ status }) => status !== 429).length, (await status_(someone.code)).json.state], [60, 'requested'])
  clear()

  // ---- messages to guests about their table (Web Push)
  if (!PUSH) console.log('skip messages to guests: PUSH is empty, so there is no stand-in for the push services')
  else {
    const PUSH_OFF = [409, 'SHOPBITE__RESERVATION_PUSH_OFF']
    const TASK = 'shopbite.reservation.push_messages'
    const arrivals = async () => (await (await fetch(PUSH)).json())
    const forget = () => fetch(PUSH, { method: 'DELETE' })
    const until = async (isSo, seconds = 60) => {
      for (const end = Date.now() + seconds * 1000; Date.now() < end; await sleep(100)) {
        const answer = await isSo()
        if (answer) return answer
      }
      return null
    }
    const got = (phone_, count_ = 1, seconds) => until(async () => {
      const own = (await arrivals()).filter(({ endpoint }) => endpoint === phone_.endpoint)
      return own.length >= count_ && own
    }, seconds)
    // A browser: its two keys, and RFC 8291 backwards with nothing but Node.
    const device = (answer = '201', host = 'fcm.googleapis.com') => {
      const keys = createECDH('prime256v1')
      const own = { endpoint: `https://${host}/push/${answer}/${randomBytes(24).toString('base64url')}`, p256dh: keys.generateKeys('base64url'), auth: randomBytes(16).toString('base64url') }
      secrets.push(own.endpoint, own.endpoint.split('/').at(-1), own.p256dh, own.auth)
      return Object.defineProperty(own, 'read', { value: (body) => {
        const bytes = Buffer.from(body, 'base64url')
        const [salt, sender, record] = [bytes.subarray(0, 16), bytes.subarray(21, 86), bytes.subarray(86)]
        const input = hkdfSync('sha256', keys.computeSecret(sender), Buffer.from(own.auth, 'base64url'), Buffer.concat([Buffer.from('WebPush: info\0'), keys.getPublicKey(), sender]), 32)
        const open = createDecipheriv('aes-128-gcm', Buffer.from(hkdfSync('sha256', input, salt, 'Content-Encoding: aes128gcm\0', 16)), Buffer.from(hkdfSync('sha256', input, salt, 'Content-Encoding: nonce\0', 12)))
        open.setAuthTag(record.subarray(-16))
        const plain = Buffer.concat([open.update(record.subarray(0, -16)), open.final()]).toString('latin1').replace(/\0*$/, '')
        return JSON.parse(plain.slice(0, plain.lastIndexOf('\x02')))
      } })
    }
    const secrets = mails
    // The message without the moment of sending, which has to be the one of its arrival.
    const told = (phone_, arrival) => {
      const { sentAt, ...message } = phone_.read(arrival.body)
      return Math.abs(arrival.at - sentAt) < 5000 ? message : { sentAt, ...message }
    }
    const push = async (route, code, own, more = {}, options) => guest(`reservation/push${route}`, { code, endpoint: own.endpoint, ...(route === '/subscribe' ? { p256dh: own.p256dh, auth: own.auth, language: 'de', publicKey } : {}), ...more }, options)
    const pushMine = (route, token, one, own, more = {}) => guest(`account/reservations/${one}/push${route}`, { endpoint: own.endpoint, ...(route === '/subscribe' ? { p256dh: own.p256dh, auth: own.auth, language: 'en', publicKey } : {}), ...more }, { token })
    const config = async (channel = A) => (await guest('config', null, { method: 'GET', channel })).json
    const stored_ = () => sql('SELECT (SELECT COUNT(*) FROM shopbite_reservation_push_subscription), (SELECT COUNT(*) FROM shopbite_reservation_push_message)')
    // Those for another start are not right any more and never sent.
    const plans = (code) => sql(`SELECT m.kind, m.due_at, m.claimed_at IS NOT NULL FROM shopbite_reservation_push_message m JOIN shopbite_reservation_push_subscription p ON p.id = m.subscription_id JOIN shopbite_reservation r ON r.id = p.reservation_id WHERE r.id = UNHEX('${idOf(code)}') AND m.starts_at = r.starts_at ORDER BY m.due_at, m.kind`).split('\n').filter(Boolean).map((row) => row.split('\t'))
    const round = () => console_(`scheduled-task:run-single ${TASK}`)
    const utc = (moment) => new Date(moment).toISOString().slice(0, 19).replace('T', ' ')
    const answered = async (startsAt, own, stepName = 'confirm') => {
      const { code } = (await ask(startsAt)).json
      await push('/subscribe', code, own)
      const done = await step(await of({ code }), stepName)
      return { code, reservation: done.json }
    }
    let publicKey = 'none'

    // Off, as it comes
    const task = () => sql(`SELECT status, run_interval FROM scheduled_task WHERE name = '${TASK}'`)
    // As after an installation: Shopware registers the task as active, its first run ends that.
    sql(`DELETE FROM scheduled_task WHERE name = '${TASK}'`)
    console_('scheduled-task:register')
    equal('push, off: the first run puts the task to rest', await until(() => task() === 'inactive\t300' || (round(), false)), true)
    console_('scheduled-task:register')
    equal('push, off: Shopware leaves it there', task(), 'inactive\t300')
    const phone1 = device()
    const silent = (await ask(at(FREE, '12:00'))).json
    equal('push, off: the setting', (await manager('GET', `${base}/settings`)).json.push, false)
    equal('push, off: the config of the shop is as before', Object.keys(await config()).includes('reservationPush'), false)
    equal('push, off: no route offers it', [await push('', silent.code, phone1), await push('/subscribe', silent.code, phone1), await push('/unsubscribe', silent.code, phone1)].map(seen), [PUSH_OFF, PUSH_OFF, PUSH_OFF])
    await step(await of(silent), 'confirm')
    equal('push, off: nothing is stored, and the task rests', [stored_(), task()], ['0\t0', 'inactive\t300'])
    equal('push: only the management switches it', (await desk('PATCH', `${base}/settings`, { push: true })).status, 403)
    equal('push: on or off', seen(await manager('PATCH', `${base}/settings`, { push: 1 })), [400, 'SHOPBITE__RESERVATION_INVALID'])

    // On
    equal('push, on: the setting', (await manager('PATCH', `${base}/settings`, { push: true })).json.push, true)
    // The scheduler may have it in hand already.
    const runs = () => /^(scheduled|queued|running)\t300$/.test(task())
    equal('push, on: the task runs', runs(), true)
    sql(`DELETE FROM scheduled_task WHERE name = '${TASK}'`)
    await manager('PATCH', `${base}/settings`, { push: true })
    equal('push, on: the task runs, also when its row was missing', runs(), true)
    publicKey = (await config()).reservationPush?.publicKey
    equal('push, on: the config has the public key and nothing else', [Object.keys((await config()).reservationPush), /^[\w-]{87}$/.test(publicKey)], [['publicKey'], true])
    await admin('PATCH', `_action/shopbite/reservations/${B}/settings`, { reservations: 'book', push: true })
    const keyOfB = (await config(B)).reservationPush.publicKey
    check('push, on: another restaurant has another key', keyOfB !== publicKey && keyOfB.length === 87)
    await admin('PATCH', `_action/shopbite/reservations/${B}/settings`, { push: false })
    equal('push, on: the task runs while one restaurant needs it', runs(), true)
    clear()

    // Subscribe, ask, unsubscribe
    const row = (await ask(at(FREE, '12:00'))).json
    const on = await push('/subscribe', row.code, phone1)
    equal('push: subscribed', [on.status, on.json.subscribed, on.json.reservation, on.headers.get('cache-control')], [200, true, (await status_(row.code)).json, 'no-store, private'])
    equal('push: the same again is the same', [(await push('/subscribe', row.code, phone1)).text, stored_()], [on.text, '1\t0'])
    equal('push: this device, and another one', [(await push('', row.code, phone1)).json.subscribed, (await push('', row.code, device())).json.subscribed], [true, false])
    equal('push: the key of another restaurant', (({ status, code, meta }) => [status, code, meta.publicKey])(await push('/subscribe', row.code, phone1, { publicKey: keyOfB })), [409, 'SHOPBITE__RESERVATION_PUSH_KEY_CHANGED', publicKey])
    equal('push: the reference opens nothing', seen(await status_(on.json.reference)), NOT_FOUND)
    for (const endpoint of ['https://example.com/x', 'http://fcm.googleapis.com/x', 'https://fcm.googleapis.com:8080/x', 'https://web:8000/x', 'https://127.0.0.1/x', 'https://fcm.googleapis.com@web/x', 'https://fcm.googleapis.com.example.com/x']) {
      equal(`push: ${endpoint} is refused`, (({ status, code, meta }) => [status, code, meta?.field])(await push('/subscribe', row.code, phone1, { endpoint })), [400, 'SHOPBITE__RESERVATION_INVALID', 'endpoint'])
    }
    equal('push: unsubscribed', [(await push('/unsubscribe', row.code, phone1)).json.subscribed, (await push('/unsubscribe', row.code, phone1)).json.subscribed, stored_()], [false, false, '0\t0'])
    for (let number = 0; number < 6; number++) await push('/subscribe', row.code, device())
    equal('push: five devices at most', stored_(), '5\t0')
    const oneClient = address()
    const many = []
    for (let number = 0; number < 11; number++) many.push((await push('/subscribe', row.code, device(), {}, { from: oneClient })).status)
    equal('push: ten new devices of one client in ten minutes', many, [...Array(10).fill(200), 429])
    clear()
    equal('push: gone with the reservation', stored_(), '0\t0')

    // In the account
    const own = (await guest('reservation', wish(at(FREE, '12:00')), { token: laptop })).json
    const tablet = device('201', 'web.push.apple.com')
    const inAccount = await pushMine('/subscribe', laptop, idOf(own.code), tablet)
    equal('push, account: subscribed', [inAccount.status, inAccount.json.subscribed, inAccount.json.reservation], [200, true, (await mineOne(laptop, idOf(own.code))).json])
    equal('push, account: the code knows the same device', (await push('', own.code, tablet)).json.subscribed, true)
    const strangers = []
    for (const route of ['', '/subscribe', '/unsubscribe']) strangers.push(await pushMine(route, ben.token, idOf(own.code), tablet), await pushMine(route, laptop, 'x', tablet), await push(route, 'x'.repeat(43), tablet))
    equal('push, account: of somebody else, no id, a wrong code', [...new Set(strangers.map(({ status, code }) => `${status} ${code}`))], [NOT_FOUND.join(' ')])
    equal('push, account: no login', [seen(await pushMine('/subscribe', undefined, idOf(own.code), tablet)), stored_()], [NO_LOGIN, '1\t0'])

    // Confirmed: within a minute, by the worker
    await forget()
    const inThen = await of(own)
    const tapped = Date.now()
    const yes = (await step(inThen, 'confirm')).json
    const tookStep = Date.now() - tapped
    const [first_] = await got(tablet) ?? []
    console.log(`     push: confirmed in ${tookStep} ms, with the push service after ${first_?.at - tapped} ms`)
    check('push, confirmed: within a minute of the answer of the staff', first_ && first_.at - tapped < 60_000, first_)
    equal('push, confirmed: what the service worker gets', told(tablet, first_), { version: 1, kind: 'confirmed', state: 'confirmed', date: FREE, time: '12:00', language: 'en', reference: inAccount.json.reference })
    const [, jwt, k] = /^vapid t=([\w.-]+), ?k=([\w-]+)$/.exec(first_.headers.authorization)
    const signer = createPublicKey({ format: 'jwk', key: { kty: 'EC', crv: 'P-256', x: Buffer.from(publicKey, 'base64url').subarray(1, 33).toString('base64url'), y: Buffer.from(publicKey, 'base64url').subarray(33).toString('base64url') } })
    const claims = JSON.parse(Buffer.from(jwt.split('.')[1], 'base64url'))
    equal('push, confirmed: signed by the restaurant for this push service', [k, verify('sha256', jwt.split('.').slice(0, 2).join('.'), { key: signer, dsaEncoding: 'ieee-p1363' }, Buffer.from(jwt.split('.')[2], 'base64url')), claims.aud], [publicKey, true, 'https://web.push.apple.com'])
    const ttl = (Date.parse(at(FREE, '12:00')) - tapped) / 1000
    equal('push, confirmed: the headers', [first_.method, first_.headers['content-encoding'], first_.headers.urgency, /^[\w-]{32}$/.test(first_.headers.topic), Math.abs(Number(first_.headers.ttl) - ttl) < 60], ['POST', 'aes128gcm', 'high', true, true])
    const dayBefore = at(inDays(5), '12:00')
    equal('push, confirmed: both reminders are planned', plans(own.code).slice(-2).map(([kind, due, isOut]) => [kind, due.slice(0, 19), isOut]), [['reminder24', utc(dayBefore), '0'], ['reminder2', utc(Date.parse(at(FREE, '12:00')) - 7200_000), '0']])

    // Moved
    await forget()
    const other_ = (await step(yes, 'move', { startsAt: at(FREE, '14:30') })).json
    equal('push, moved: the new time', told(tablet, (await got(tablet))?.[0]), { version: 1, kind: 'moved', state: 'confirmed', date: FREE, time: '14:30', language: 'en', reference: inAccount.json.reference })
    equal('push, moved: the reminders follow', plans(own.code).filter(([, , isOut]) => isOut === '0').map(([, due]) => due.slice(0, 19)), [utc(at(inDays(5), '14:30')), utc(Date.parse(at(FREE, '12:30')))])

    // The reminders, with their moment brought here
    const due = (code, kind, seconds) => sql(`UPDATE shopbite_reservation_push_message m JOIN shopbite_reservation_push_subscription p ON p.id = m.subscription_id SET m.due_at = UTC_TIMESTAMP(3) - INTERVAL ${seconds} SECOND, m.valid_until = UTC_TIMESTAMP(3) + INTERVAL ${1800 - seconds} SECOND WHERE m.kind = '${kind}' AND p.reservation_id = UNHEX('${idOf(code)}')`)
    await forget()
    round()
    await sleep(3000)
    equal('push, reminders: none before its moment', (await arrivals()).length, 0)
    due(own.code, 'reminder24', 10)
    round()
    round()
    equal('push, reminders: the day before', told(tablet, (await got(tablet))?.[0]), { version: 1, kind: 'reminder24', state: 'confirmed', date: FREE, time: '14:30', language: 'en', reference: inAccount.json.reference })
    due(own.code, 'reminder2', 1801)
    round()
    await sleep(3000)
    equal('push, reminders: once, and not half an hour late', (await arrivals()).length, 1)
    due(own.code, 'reminder2', 10)
    await mineCancel(laptop, idOf(own.code))
    round()
    await sleep(3000)
    equal('push, reminders: none for a cancelled table', [(await arrivals()).length, other_.state], [1, 'confirmed'])
    clear()

    // A phone that is off: what the push service keeps for it
    await forget()
    const asleep = device()
    const waits = async (after) => (await (await fetch(`${PUSH}/waiting?${new URLSearchParams({ endpoint: asleep.endpoint, after })}`)).json()).map(({ body }) => asleep.read(body)).map(({ kind, time }) => `${kind} ${time}`)
    const late = await answered(at(FREE, '12:00'), asleep)
    await got(asleep)
    due(late.code, 'reminder24', 10)
    round()
    await got(asleep, 2)
    equal('push, phone off: a reminder leaves the answer alone, and is gone first', [await waits(0), await waits(1800)], [['confirmed 12:00', 'reminder24 12:00'], ['confirmed 12:00']])
    await step(await of(late), 'move', { startsAt: at(FREE, '16:00') })
    await got(asleep, 3)
    due(late.code, 'reminder2', 10)
    round()
    await got(asleep, 4)
    equal('push, phone off: moved stays, the older answer and the older reminder are replaced', [await waits(0), await waits(1800)], [['moved 16:00', 'reminder2 16:00'], ['moved 16:00']])
    clear()

    // Declined, and nothing else
    await forget()
    const phone2 = device()
    await answered(at(FREE, '12:00'), phone2, 'decline')
    equal('push, declined', (({ kind, state, language }) => [kind, state, language])(phone2.read((await got(phone2))?.[0].body)), ['declined', 'declined', 'de'])
    const phone3 = device('201', 'updates.push.services.mozilla.com')
    const quiet = await answered(at(FREE, '15:00'), phone3)
    await got(phone3)
    await step(await of(quiet), 'change', { people: 1, name: GUEST, note: 'Secret note' })
    await sleep(3000)
    equal('push: another number of people: no message', (await arrivals()).filter(({ endpoint }) => endpoint === phone3.endpoint).length, 1)
    clear()

    // Cancelled by the staff, restored, cancelled by the guest
    await forget()
    const phone5 = device()
    const heard = async (count_) => (await got(phone5, count_))?.map(({ body }) => phone5.read(body)).map(({ kind, state, time }) => `${kind} ${state} ${time}`)
    const off = await answered(at(FREE, '12:00'), phone5)
    await got(phone5)
    const cancelling = Date.now()
    await step(await of(off), 'cancel')
    const tookCancel = Date.now() - cancelling
    equal('push, cancelled: after the confirmation', await heard(2), ['confirmed confirmed 12:00', 'cancelled cancelled 12:00'])
    const [yes_, no_] = await got(phone5, 2)
    console.log(`     push: cancelled in ${tookCancel} ms, with the push service after ${no_.at - cancelling} ms`)
    equal('push, cancelled: the same fields as every answer', Object.keys(phone5.read(no_.body)), Object.keys(phone5.read(yes_.body)))
    equal('push, cancelled: it replaces the answer that waits, and lives until the visit', [no_.headers.topic === yes_.headers.topic, Math.abs(Number(no_.headers.ttl) - (Date.parse(at(FREE, '12:00')) - no_.at) / 1000) < 60], [true, true])
    equal('push, cancelled: a phone that is off gets only the cancellation', (await (await fetch(`${PUSH}/waiting?${new URLSearchParams({ endpoint: phone5.endpoint, after: 0 })}`)).json()).map(({ body }) => phone5.read(body).kind), ['cancelled'])
    await step(await of(off), 'restore')
    equal('push, restored: the table stands again', (await heard(3))?.at(-1), 'confirmed confirmed 12:00')
    await cancel_(off.code)
    await sleep(3000)
    equal('push, cancelled by the guest: no message', (await heard(1)).length, 3)
    await step(await of(off), 'restore')
    equal('push, cancelled by the guest and restored by the staff: they are expected again', (await heard(4))?.at(-1), 'confirmed confirmed 12:00')
    await admin('POST', `_action/state-machine/shopbite_reservation/${idOf(off.code)}/state/cancel`)
    equal('push, cancelled by an administrator with the route of Shopware', (await of(off)).state, 'cancelled')
    await sleep(3000)
    equal('push, cancelled by an administrator with the route of Shopware: no message', (await heard(1)).length, 4)
    clear()

    // What the push service says
    const [gone, busy, moved_, slow, long] = ['410', '429-3-once', '307', 'slow', 'long'].map((answer) => device(answer))
    const all = (await ask(at(FREE, '12:00'))).json
    for (const one of [gone, busy, moved_, slow, long]) await push('/subscribe', all.code, one)
    await forget()
    const before = Date.now()
    await step(await of(all), 'confirm')
    const waited = Date.now() - before
    check('push: the staff does not wait for a push service that says nothing', waited < 3000, waited)
    equal('push, 429: asked again after the time it names', await (async () => {
      const both = await got(busy, 2, 90)
      return both && both[1].at - both[0].at >= 3000
    })(), true)
    await got(long, 1, 60)
    await sleep(12_000)
    const answers_ = (await arrivals()).filter(({ endpoint }) => [gone, moved_, slow, long].some((one) => one.endpoint === endpoint))
    equal('push: every other answer is final, and a redirect is not followed', [answers_.length, (await arrivals()).some(({ endpoint }) => endpoint.endsWith('/redirected'))], [4, false])
    equal('push, 410: the subscription is deleted, the others stay', [(await push('', all.code, gone)).json.subscribed, (await push('', all.code, slow)).json.subscribed, stored_().split('\t')[0]], [false, true, '4'])
    equal('push: who got it and says nothing is not asked again', sql(`SELECT COUNT(*) FROM shopbite_reservation_push_message WHERE kind = 'confirmed' AND claimed_at IS NULL`), '0')
    clear()

    // No such host: nobody has got it
    const nobody = device('201', `${randomBytes(8).toString('hex')}.notify.windows.com`)
    const unheard = (await ask(at(FREE, '12:00'))).json
    await push('/subscribe', unheard.code, nobody)
    await step(await of(unheard), 'confirm')
    const open_ = () => sql(`SELECT attempts, claimed_at IS NULL, due_at > UTC_TIMESTAMP(3) + INTERVAL 30 SECOND FROM shopbite_reservation_push_message WHERE kind = 'confirmed'`)
    equal('push: without a connection it is tried again in a minute', await until(() => open_() === '1\t1\t1', 20), true)
    clear()

    // Several workers at once
    await forget()
    const crowd = []
    for (let hour = 8; hour < 20; hour += 2) crowd.push(device())
    const consumers = Promise.all([1, 2, 3].map(() => new Promise((resolve) => spawn(`${CONSOLE} messenger:consume async --time-limit=15`, { shell: true, stdio: 'ignore' }).on('close', resolve))))
    await sleep(3000)
    for (const [index, one] of crowd.entries()) await answered(at(FREE, clock(8 + 2 * index)), one)
    await Promise.all(crowd.map((one) => got(one)))
    round()
    await consumers
    equal('push: four workers and the task at once: each message once', (await arrivals()).map(({ endpoint }) => endpoint).sort(), crowd.map(({ endpoint }) => endpoint).sort())
    clear()

    // Without the worker's message the task finds it. And what is over goes.
    await forget()
    const phone4 = device()
    const last = await answered(at(FREE, '12:00'), phone4)
    await got(phone4)
    sql(`UPDATE shopbite_reservation_push_message SET claimed_at = NULL, attempts = 0 WHERE kind = 'confirmed'`)
    round()
    equal('push: what the queue has lost is sent by the task', (await got(phone4, 2))?.length, 2)
    sql(`UPDATE shopbite_reservation SET starts_at = starts_at - INTERVAL 8 DAY, ends_at = ends_at - INTERVAL 8 DAY WHERE id = UNHEX('${idOf(last.code)}')`)
    round()
    equal('push: after the visit the subscription is deleted, the reservation stays', [stored_(), count()], ['0\t0', 1])
    clear()

    // Nobody else sees it
    const end = (await ask(at(FREE, '12:00'))).json
    await push('/subscribe', end.code, phone1)
    for (const entity of ['push-subscription', 'push-message']) equal(`push: Shopware does not know shopbite-reservation-${entity}`, (await admin('POST', `search/shopbite-reservation-${entity}`, {})).status, 404)
    check('push: the staff sees nothing of it', !JSON.stringify((await requests())).includes('googleapis') && !JSON.stringify((await manager('GET', `${base}/settings`)).json).includes(publicKey))

    // The migration again, and after one that broke off
    const pushSchema = () => ['push_subscription', 'push_message', 'settings'].map((name) => sql(`SHOW CREATE TABLE shopbite_reservation_${name}`))
    const pushBefore = [pushSchema(), stored_()]
    const pushAgain = () => {
      sql("DELETE FROM migration WHERE class LIKE '%ReservationPush'")
      console_('database:migrate ShopBitePlugin --all')
    }
    pushAgain()
    equal('push, migration: a second run changes nothing', [pushSchema(), stored_()], pushBefore)
    sql('DROP TABLE shopbite_reservation_push_message; DROP TABLE shopbite_reservation_push_subscription')
    pushAgain()
    equal('push, migration: a run that broke off is finished', [pushSchema(), stored_()], [pushBefore[0], '0\t0'])

    // Off again
    await push('/subscribe', end.code, phone1)
    await manager('PATCH', `${base}/settings`, { push: false })
    equal('push, off again: every device is forgotten', [stored_(), Object.keys(await config()).includes('reservationPush')], ['0\t0', false])
    equal('push, off again: the task rests', await until(() => task() === 'inactive\t300', 20), true)
    await forget()
    await step(await of(end), 'confirm')
    await sleep(3000)
    equal('push, off again: nothing is sent', (await arrivals()).length, 0)
    clear()
  }
}

// ---- the deletion takes them all along
const asked_ = []
for (const [index, name] of ['decline', 'expire', 'cancel'].entries()) {
  const row = (await ask(at(FREE, clock(8 + 3 * index)))).json
  asked_.push(row)
  if (name === 'decline') await step(await of(row), 'decline')
  if (name === 'cancel') await cancel_(row.code)
}
sql(`UPDATE shopbite_reservation SET cancelled_at = cancelled_at - INTERVAL 31 DAY, hold_until = hold_until - INTERVAL 40 DAY`)
equal('deletion: the code opens nothing any more, before the task runs', [...new Set((await Promise.all(asked_.map(({ code }) => status_(code)))).map(({ status }) => status))], [404])
console_('scheduled-task:run-single shopbite.reservation.delete_old')
equal('deletion: declined, expired and cancelled requests are gone', [count(), ...asked_.map(({ code }) => history({ id: idOf(code) }))], [0, 0, 0, 0])

// A failed command still gives what it printed.
const written = (() => {
  try {
    return execSync(LOGS, { encoding: 'utf8', maxBuffer: 1 << 30 })
  } catch (error) {
    return String(error.stdout ?? '')
  }
})()
if (written.trim() === '') console.log('skip logs: LOGS printed nothing, so there was nothing to search')
else {
  // With the area code, in any writing: eight digits alone also turn up in a time or a duration.
  const numbers = new Set(phones)
  const found = [...written.matchAll(/30(?:%20|\D{0,3})(?=(\d{8}))/g)].map(([, digits]) => digits).filter((digits) => numbers.has(digits))
  found.push(...[GUEST, PHONE, '555-0123', 'Secret note', ...codes, ...mails].filter((secret) => written.includes(secret)))
  equal('logs: no name, no number, no code, no mail address', found, [])
}
await manager('PATCH', `${base}/settings`, { reservations: 'book' })

console.log(failed === 0 ? '\nall ok' : `\n${failed} failed`)
console.log(`Guest data of this run, for a look into the logs: "${GUEST}" "${PHONE}"`)
process.exit(failed === 0 ? 0 : 1)
