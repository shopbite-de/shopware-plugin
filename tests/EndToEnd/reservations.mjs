// Table reservations against a running Shopware with the plugin and a real database: the routes, two
// requests at once, the rights of the staff roles and the deletion. `make test-reservations`.
//
// Only for a throwaway shop: it replaces the opening hours, holidays, tables and reservations of the
// first two sales channels and creates staff accounts.
//
//   SHOPWARE_URL    http://localhost:8000
//   ADMIN_USER      admin
//   ADMIN_PASSWORD  shopware
//   CONSOLE         docker compose exec -T web php bin/console
//   SQL             docker compose exec -T database mariadb -uroot -proot -N shopware
import { execSync, spawn } from 'node:child_process'
import { randomBytes, randomUUID } from 'node:crypto'

const URL = process.env.SHOPWARE_URL ?? 'http://localhost:8000'
const CONSOLE = process.env.CONSOLE ?? 'docker compose exec -T web php bin/console'
const SQL = process.env.SQL ?? 'docker compose exec -T database mariadb -uroot -proot -N shopware'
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
const client = (bearer) => async (method, path, body) => {
  const response = await fetch(`${URL}/api/${path}`, {
    method,
    headers: { authorization: `Bearer ${bearer}`, accept: 'application/json', 'content-type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  const text = await response.text()
  // A fatal error of PHP is HTML: a failed check, not the end of the run.
  let json = null
  try {
    json = JSON.parse(text)
  } catch {}
  return { status: response.status, json, code: json?.errors?.[0]?.code, meta: json?.errors?.[0]?.meta }
}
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

const admin = client(await token(process.env.ADMIN_USER ?? 'admin', process.env.ADMIN_PASSWORD ?? 'shopware'))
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
  return client(await token(username, /Password: (\S+)/.exec(out)[1]))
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
equal('settings: switched on', (({ reservations, features }) => [reservations, features])((await manager('PATCH', `${base}/settings`, { reservations: 'book' })).json), ['book', ['freeTimes', 'walkIn', 'restore', 'resume']])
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
  UPDATE shopbite_reservation_settings SET created_at = created_at - INTERVAL 3 DAY`)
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

console.log(failed === 0 ? '\nall ok' : `\n${failed} failed`)
console.log(`Guest data of this run, for a look into the logs: "${GUEST}" "${PHONE}"`)
process.exit(failed === 0 ? 0 : 1)
