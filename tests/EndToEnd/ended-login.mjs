// A login that ends while Shopware changes the context of the same token must stay ended (#123), against
// a running Shopware with the plugin and a real database: `make test-ended-login`.
//
// A change is held inside Shopware by a write lock on `sales_channel_payment_method`: PATCH /store-api/context
// with a `paymentMethodId` reads that table when it checks the change, after it read the context and before it
// saves it. No other request here reads it.
//
// Only for a throwaway shop: it creates customers and a product and switches
// `core.loginRegistration.invalidateSessionOnLogOut`.
//
//   SHOPWARE_URL    http://localhost:8000
//   ADMIN_USER      admin
//   ADMIN_PASSWORD  shopware
//   SQL             docker compose exec -T database mariadb -uroot -proot -N shopware
//   ROUNDS          40 (the login ends and changes at the same moment)
//   LOOPS           60 (the login ends while six clients change the context all the time)
//   HASHING         400 (milliseconds that a password change takes at most; the changes are spread over them)
import { execSync, spawn } from 'node:child_process'
import { randomBytes, randomUUID } from 'node:crypto'

const URL = process.env.SHOPWARE_URL ?? 'http://localhost:8000'
const SQL = process.env.SQL ?? 'docker compose exec -T database mariadb -uroot -proot -N shopware'
const ROUNDS = Number(process.env.ROUNDS ?? 40)
const LOOPS = Number(process.env.LOOPS ?? 60)

let failed = 0
const check = (name, ok, seen) => {
  if (!ok) failed++
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${ok ? '' : ': ' + JSON.stringify(seen)}`)
}
const equal = (name, seen, expected) => check(name, JSON.stringify(seen) === JSON.stringify(expected), { seen, expected })
const sql = (query) => execSync(SQL, { input: query, encoding: 'utf8' }).trim()
const sleep = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds))
const id = () => randomUUID().replaceAll('-', '')

const [channel, accessKey] = sql("SELECT LOWER(HEX(id)), access_key FROM sales_channel WHERE active = 1 ORDER BY created_at LIMIT 1").split('\t')
const [paymentMethodId, countryId, salutationId, taxId] = sql(`SELECT LOWER(HEX(payment_method_id)) FROM sales_channel WHERE id = UNHEX('${channel}');
  SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = UNHEX('${channel}');
  SELECT LOWER(HEX(id)) FROM salutation LIMIT 1; SELECT LOWER(HEX(id)) FROM tax LIMIT 1;`).split('\n')
const domain = sql(`SELECT url FROM sales_channel_domain WHERE sales_channel_id = UNHEX('${channel}') LIMIT 1`)
const methods = sql(`SELECT LOWER(HEX(shipping_method_id)) FROM sales_channel_shipping_method WHERE sales_channel_id = UNHEX('${channel}')`).split('\n')

const store = async (method, path, token, body) => {
  const response = await fetch(`${URL}/store-api/${path}`, {
    method,
    headers: { 'sw-access-key': accessKey, 'content-type': 'application/json', accept: 'application/json', ...(token ? { 'sw-context-token': token } : {}) },
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  const text = await response.text()
  let json = null
  try {
    json = JSON.parse(text)
  } catch {}
  return { status: response.status, token: response.headers.get('sw-context-token'), json }
}
const bearer = (await (await fetch(`${URL}/api/oauth/token`, {
  method: 'POST',
  headers: { 'content-type': 'application/json' },
  body: JSON.stringify({ grant_type: 'password', client_id: 'administration', scopes: 'write', username: process.env.ADMIN_USER ?? 'admin', password: process.env.ADMIN_PASSWORD ?? 'shopware' }),
})).json()).access_token
const admin = async (path, body) => {
  const response = await fetch(`${URL}/api/${path}`, { method: 'POST', headers: { authorization: `Bearer ${bearer}`, 'content-type': 'application/json' }, body: JSON.stringify(body) })
  if (!response.ok) throw new Error(`${path}: ${response.status} ${await response.text()}`)
}
const endContextAtLogout = (on) => admin('_action/system-config', { 'core.loginRegistration.invalidateSessionOnLogOut': on })

const productId = id()
await admin('product', {
  id: productId, name: 'Ended login', productNumber: `ended-login-${randomBytes(4).toString('hex')}`, stock: 1000, taxId,
  price: [{ currencyId: 'b7d2554b0ce847cd82f3ac9bd1c0dfca', gross: 5, net: 4, linked: true }],
  visibilities: [{ salesChannelId: channel, visibility: 30 }],
})

const PASSWORD = 'first-password-1'
const newToken = async () => (await store('GET', 'context')).token
const account = (more = {}) => ({
  email: `ended-login-${randomBytes(6).toString('hex')}@example.com`, password: PASSWORD, salutationId, firstName: 'Ended', lastName: 'Login',
  acceptedDataProtection: true, storefrontUrl: domain, billingAddress: { street: 'Teststr. 1', zipcode: '12345', city: 'Musterstadt', countryId }, ...more,
})
const register = async (more, token) => {
  const data = account(more)
  const answer = await store('POST', 'account/register', token ?? await newToken(), data)
  if (answer.status !== 200) throw new Error(`register: ${answer.status} ${JSON.stringify(answer.json)}`)
  return { email: data.email, id: answer.json.id, token: answer.token }
}
const login = async (email, password, token) => (await store('POST', 'account/login', token ?? await newToken(), { username: email, password })).token
const add = (token) => store('POST', 'checkout/cart/line-item', token, { items: [{ type: 'product', referencedId: productId, quantity: 1 }] })
const goods = async (token) => (await store('GET', 'checkout/cart', token)).json.lineItems.length

// Who the shop takes a token for, and every login its database holds for it.
const who = async (token) => (await store('GET', 'context', token)).json.customer?.id ?? null
const row = (token) => {
  const answer = sql(`SELECT IFNULL(LOWER(HEX(customer_id)), 'null'), payload FROM sales_channel_api_context WHERE token = '${token}'`)
  if (answer === '') return null
  const [customer, payload] = answer.split('\t')
  return { customer: customer === 'null' ? null : customer, payload: JSON.parse(payload) }
}
const loginOf = (token) => {
  const stored = row(token)
  return stored?.customer ?? stored?.payload.customerId ?? null
}

// Sends the changes, waits until all of them stand still inside Shopware, runs `during`, lets them go on.
const held = async (changes, during = () => {}) => {
  const locker = spawn(SQL, { shell: true, stdio: ['pipe', 'ignore', 'inherit'] })
  locker.stdin.write('LOCK TABLES sales_channel_payment_method WRITE;\n')
  await sleep(700)
  const answers = Promise.all(changes.map(([token, body]) => store('PATCH', 'context', token, { paymentMethodId, ...body })))
  const standing = () => Number(sql("SELECT COUNT(*) FROM information_schema.processlist WHERE state LIKE 'Waiting for table%'"))
  const giveUp = Date.now() + 10_000
  while (standing() < changes.length && Date.now() < giveUp) await sleep(50)
  const waiting = standing()
  let result
  try {
    result = await Promise.race([during(), sleep(30_000).then(() => { throw new Error('a request beside the held change stands still too') })])
  } finally {
    locker.stdin.end('UNLOCK TABLES;\n')
  }
  const statuses = (await answers).map(({ status }) => status)
  if (waiting !== changes.length) check('the changes were held', false, waiting)
  return { statuses, result }
}

// ---- the login ends during a change
const ended = async (name, guest, end) => {
  const { statuses, result } = await held([[guest.token, { shippingMethodId: methods[1] }]], end)
  equal(`${name}: the change is answered`, statuses, [200])
  equal(`${name}: the login stays ended`, [await who(guest.token), loginOf(guest.token)], [null, null])
  equal(`${name}: the visitor goes on with the changed context`, [row(guest.token)?.payload.shippingMethodId, (await store('PATCH', 'context', guest.token, { shippingMethodId: methods[0] })).status, (await add(guest.token)).status], [methods[1], 200, 200])
  equal(`${name}: still ended after the next change`, [await who(guest.token), loginOf(guest.token)], [null, null])
  return result
}
const expect200 = async (request) => {
  const answer = await request
  if (answer.status >= 300) throw new Error(`${answer.status} ${JSON.stringify(answer.json)}`)
  return answer
}

await endContextAtLogout(false)
let guest = await register()
await add(guest.token)
await ended('logout', guest, () => expect200(store('POST', 'account/logout', guest.token, {})))
const again = await login(guest.email, PASSWORD)
equal('logout: the next login finds the cart', [await who(again), await goods(again)], [guest.id, 1])

guest = await register()
const both = await held([[guest.token, { shippingMethodId: methods[1] }], [guest.token, { shippingMethodId: methods[0] }]], () => expect200(store('POST', 'account/logout', guest.token, {})))
equal('logout during two changes: both are answered, the login stays ended', [both.statuses, await who(guest.token), loginOf(guest.token)], [[200, 200], null, null])

await endContextAtLogout(true)
guest = await register()
await ended('logout that deletes the context', guest, () => expect200(store('POST', 'account/logout', guest.token, {})))
await endContextAtLogout(false)

guest = await register({ guest: true, password: undefined })
await ended('logout of a guest account', guest, () => expect200(store('POST', 'account/logout', guest.token, {})))

guest = await register()
await ended('password change', guest, () => expect200(store('POST', 'account/change-password', guest.token, { password: PASSWORD, newPassword: 'second-password-2', newPasswordConfirm: 'second-password-2' })))

guest = await register()
const fresh = await ended('password change and new login', guest, async () => {
  await expect200(store('POST', 'account/change-password', guest.token, { password: PASSWORD, newPassword: 'second-password-2', newPasswordConfirm: 'second-password-2' }))
  return login(guest.email, 'second-password-2')
})
equal('password change and new login: the new login stays', await who(fresh), guest.id)

guest = await register()
// Shopware limits these mails, also over several runs.
let mail
while ((mail = await store('POST', 'account/recovery-password', undefined, { email: guest.email, storefrontUrl: domain })).status === 429) {
  await sleep(1000 * (mail.json.errors[0].meta.parameters.seconds + 1))
}
await expect200(mail)
const hash = sql(`SELECT hash FROM customer_recovery WHERE customer_id = UNHEX('${guest.id}')`)
await ended('reset by e-mail', guest, () => expect200(store('POST', 'account/recovery-password-confirm', undefined, { hash, newPassword: 'third-password-3', newPasswordConfirm: 'third-password-3' })))

guest = await register()
await ended('deleted account', guest, () => expect200(store('DELETE', 'account/customer', guest.token)))

// ---- ordinary changes
guest = await register()
const addressId = (await expect200(store('POST', 'account/address', guest.token, { salutationId, firstName: 'Second', lastName: 'Address', street: 'Teststr. 2', zipcode: '12345', city: 'Musterstadt', countryId }))).json.id
let answer = await held([[guest.token, { shippingMethodId: methods[1] }], [guest.token, { shippingAddressId: addressId }]], () => add(guest.token))
let stored = row(guest.token)
equal('login: method, address and cart at once are all saved', [answer.statuses, answer.result.status, await who(guest.token), stored.customer, stored.payload.shippingMethodId, stored.payload.shippingAddressId, await goods(guest.token)], [[200, 200], 200, guest.id, guest.id, methods[1], addressId, 1])

sql(`UPDATE sales_channel_api_context SET customer_id = NULL WHERE token = '${guest.token}'`)
await store('PATCH', 'context', guest.token, { shippingMethodId: methods[0] })
equal('login that only the payload names: it stays', [await who(guest.token), row(guest.token).customer], [guest.id, guest.id])

await held([[guest.token, {}]], () => sql(`UPDATE sales_channel_api_context SET updated_at = '2020-01-01' WHERE token = '${guest.token}'`))
equal('lifetime that runs out during the change: the login goes on', await who(guest.token), guest.id)

// Shopware 6.7.17.1 keeps the customer of an expired token, 6.7.5.1 does not: the plugin changes neither.
sql(`UPDATE sales_channel_api_context SET updated_at = '2020-01-01' WHERE token = '${guest.token}'`)
const kept = await who(guest.token)
const renewed = await store('PATCH', 'context', guest.token, { shippingMethodId: methods[0] })
equal(`change with an expired token: a new one, ${kept ? 'with' : 'without'} the login as Shopware reads it`, [renewed.status, renewed.token === guest.token, await who(renewed.token), row(renewed.token).payload.shippingMethodId], [200, false, kept, methods[0]])

guest = await register()
sql(`UPDATE sales_channel_api_context SET updated_at = '2020-01-01' WHERE token = '${guest.token}'`)
const twice = await Promise.all(methods.map((method) => store('PATCH', 'context', guest.token, { shippingMethodId: method })))
equal('two changes with one expired token: one new token has the login, if Shopware keeps it', [twice.map(({ status }) => status), (await Promise.all(twice.map(({ token }) => who(token)))).filter(Boolean)], [[200, 200], kept ? [guest.id] : []])

let visitor = await newToken()
equal('new visitor: no context yet', row(visitor), null)
await store('PATCH', 'context', visitor, { shippingMethodId: methods[1] })
stored = row(visitor)
equal('new visitor: the first change creates it', [stored?.customer, stored?.payload.shippingMethodId], [null, methods[1]])
visitor = await newToken()
answer = await held([[visitor, { shippingMethodId: methods[1] }], [visitor, { countryId }]], () => add(visitor))
stored = row(visitor)
equal('new visitor: two first changes and the cart at once', [answer.statuses, stored?.customer, await goods(visitor)], [[200, 200], null, 1])

for (const [name, enter] of [
  ['registration', (token) => register({}, token).then((entered) => entered.token)],
  ['guest account', (token) => register({ guest: true, password: undefined }, token).then((entered) => entered.token)],
  ['login', async (token) => login((await register()).email, PASSWORD, token)],
]) {
  visitor = await newToken()
  await add(visitor)
  answer = await held([[visitor, { shippingMethodId: methods[1] }]], () => enter(visitor))
  equal(`${name} during a change: it stays, with the cart`, [answer.statuses, await who(answer.result) !== null, await goods(answer.result), await who(visitor)], [[200], true, 1, null])
}

// ---- nothing is held: both at the same moment
for (const [name, path, body, head] of [
  ['logout', 'account/logout', {}, 0],
  // Checks and hashes passwords first, so the change starts later.
  ['password change', 'account/change-password', { password: PASSWORD, newPassword: 'second-password-2', newPasswordConfirm: 'second-password-2' }, Number(process.env.HASHING ?? 400)],
]) {
  const outcomes = { revived: 0, refused: [] }
  for (let round = 0; round < ROUNDS; round++) {
    guest = await register()
    const [end, ...changes] = await Promise.all([
      sleep(round % 20).then(() => store('POST', path, guest.token, body)),
      ...[0, 1].map((nth) => sleep((head / ROUNDS) * round).then(() => store('PATCH', 'context', guest.token, { paymentMethodId, shippingMethodId: methods[nth] }))),
    ])
    for (const { status } of [end, ...changes]) if (status !== 200) outcomes.refused.push([round, end.status, ...changes.map((change) => change.status)])
    if (loginOf(guest.token) !== null) outcomes.revived++
  }
  equal(`${name} and two changes at the same moment, ${ROUNDS} rounds`, outcomes, { revived: 0, refused: [] })
}

// Changes in a loop until the login has ended. Before 6.7.14.0 Shopware saves with a REPLACE, which locks in
// another order than the end of a login: these rounds meet the deadlocks.
for (const [name, end] of [
  ['reset by e-mail', (guest) => {
    const hash = randomBytes(16).toString('hex')
    // Without the mail, which Shopware limits.
    sql(`INSERT INTO customer_recovery (id, hash, customer_id, created_at) VALUES (UNHEX('${id()}'), '${hash}', UNHEX('${guest.id}'), NOW(3))`)
    return store('POST', 'account/recovery-password-confirm', undefined, { hash, newPassword: 'third-password-3', newPasswordConfirm: 'third-password-3' })
  }],
  ['logout', (guest) => store('POST', 'account/logout', guest.token, {})],
  ['deleted account', (guest) => store('DELETE', 'account/customer', guest.token)],
]) {
  const outcomes = { revived: 0, failed: {} }
  let declined = 0
  const fail = (what) => { outcomes.failed[what] = (outcomes.failed[what] ?? 0) + 1 }
  for (let round = 0; round < LOOPS; round++) {
    guest = await register()
    let over = false
    const clients = Promise.all([0, 1, 2, 3, 4, 5].map(async (nth) => {
      while (!over) {
        const { status } = await store('PATCH', 'context', guest.token, { shippingMethodId: methods[nth % methods.length] })
        // Shopware 6.7.3.1 reads a customer that is half deleted (HTTP 500), without the plugin too.
        if (status !== 200 && name !== 'deleted account') fail(`change ${status}`)
      }
    }))
    const { status } = await end(guest)
    over = true
    await clients
    // MariaDB can refuse the deletion of a customer that is read meanwhile (1020, HTTP 400), without the
    // plugin too: then the account is still there, and so is its login.
    if (name === 'deleted account' && status === 400) declined++
    else if (status >= 300) fail(`end ${status}`)
    else if (loginOf(guest.token) !== null) outcomes.revived++
  }
  equal(`${name} while six clients change the context, ${LOOPS} rounds${declined ? ` (${declined} deletions declined)` : ''}`, outcomes, { revived: 0, failed: {} })
}

guest = await register()
const many = []
for (let round = 0; round < 10; round++) many.push(...await Promise.all(methods.concat(methods).map((method) => store('PATCH', 'context', guest.token, { shippingMethodId: method }))))
equal('many changes of one login at once: all are answered, the login stays', [[...new Set(many.map(({ status }) => status))], await who(guest.token)], [[200], guest.id])

console.log(failed === 0 ? '\nall ok' : `\n${failed} failed`)
process.exit(failed === 0 ? 0 : 1)
