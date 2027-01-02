# ShopBite Shopware 6 Plugin

This plugin is a core component of the [ShopBite](https://github.com/shopbite-de) ecosystem. It provides essential backend functionality and API endpoints to power the ShopBite Nuxt storefront, enabling seamless integration between Shopware 6 and a modern headless frontend.

## Overview

The ShopBite plugin extends Shopware 6 with specialized features tailored for the ShopBite ecosystem. It focuses on providing advanced configuration, business hours management, and checkout enhancements required for a high-performance headless storefront.

## Key Features

- **Business Hours Management**: Define and manage business hours for your store, exposed via Store API.
- **Holiday Management**: Configure store holidays and special closing days.
- **Storefront Configuration**: Custom API endpoints to provide frontend-specific settings to the Nuxt storefront.
- **Contact & Location**: Address, telephone and Google Business Profile link per sales channel, maintained in the plugin configuration and exposed via `/store-api/shopbite/config`.
- **Wishlist for configured dishes**: Logged-in customers save a product together with deselected ingredients and extras (`/store-api/shopbite/wishlist`, `/add`, `/merge`, `DELETE /{id}`), scoped per customer and sales channel.
- **Checkout Enhancements**:
    - Dish line items (`type: container`): the product as first child, extras as further product children. The plugin validates the structure (product children with product ids, at most 30) and sets label and product number from the products; the ingredients to leave out come from `payload.without` (at most 20 names of up to 100 characters) or the `-<ingredient>` parts of the label, and only options of the product's property group "Hauptzutaten" are kept. Dishes carry no receipt print type, so the printer prints their label.
    - Limits of a dish or an extra (clearance stock, minimum and maximum purchase, purchase steps) count for the whole dish: dish and extras always have the same quantity. It is lowered to what every part allows, or raised to a minimum purchase, and the cart carries Shopware's message with the adjusted quantity. A sold-out extra is taken out of the dish, a sold-out dish out of the cart, each with Shopware's message. When several dishes share a part and together need more than its stock, their quantities are not lowered: Shopware blocks the order with a message until the guest lowers one, as for plain products.
    - Minimum order value: Shopware's rule conditions on the goods count a configured dish once, see [Minimum order value](#minimum-order-value).
    - Receipt print type processing for specialized fulfillment workflows.
    - Ordering window: a cart validator blocks Store API orders while ordering is paused for the sales channel (switched off with `isCheckoutEnabled`, or a timed pause is running, see [Backoffice roles and accounts](#backoffice-roles-and-accounts)), on holidays and when no opening interval of today ends after now plus the lead time of the cart's shipping method (orders for later today are allowed, intervals past midnight count). Time zone: the sales channel's business time zone (Shopware 6.7.13+), else Europe/Berlin. Cart error keys: `shopbite-ordering-paused`, `shopbite-ordering-holiday`, `shopbite-ordering-closed`. An order that only these errors refuse is answered by `/store-api/checkout/order` with HTTP 400, code `CHECKOUT__CART_INVALID` and the keys in `detail` and `meta.parameters.errors`, and is logged as a notice. When a cart error of Shopware or another plugin blocks the order too, the answer is Shopware's own: same code, HTTP 500, logged as critical.
- **Orders for later days**: off by default; with it on, a guest orders up to 14 days ahead, also while the restaurant is closed, see [Orders for later days](#orders-for-later-days).
- **Table reservations**: off by default; rooms, tables and a reservation book for the staff in the backoffice, table requests by guests, and messages to their devices, see [Table reservations](#table-reservations).
- **Delivery and pickup**: each shipping method carries its fulfillment (custom field) and lead time (its Shopware delivery time), see [Delivery and pickup](#delivery-and-pickup).
- **Main variant**: `/store-api/product/{id}` names the main variant set for a product with variants in `extensions.shopbiteMainVariant` (`{"id": "<variant id>"}`, or `{"id": null}` when none is set or available), because Shopware answers with an arbitrary cheapest variant without saying so.
- **Headless Optimized**: Designed from the ground up to work with the ShopBite Nuxt storefront and the Shopware Store API.

## Integration

This plugin is specifically designed to work within the [ShopBite ecosystem](https://github.com/shopbite-de). While it runs on Shopware 6, its primary purpose is to serve as the backend provider for the **ShopBite Nuxt storefront**.

For the best experience, it is recommended to use this plugin in combination with the other tools and templates provided by the ShopBite project.

## Installation

1. Install the plugin via composer:
   ```bash
   composer require shopbite-de/shopware-plugin
   ```
2. Install and activate the plugin via the Shopware administration or CLI:
   ```bash
   bin/console plugin:install --activate ShopBite
   ```
3. Refresh the administration to see the ShopBite modules.

## Order Printer role

Install and update create the ACL role `order-printer` for the [ShopBite Order Printer](https://github.com/shopbite-de/order-printer), with only the privileges its Admin API calls need:

| Privilege | Used for |
| --- | --- |
| `order:read`, `state_machine_state:read` | `POST /api/search/order` (open orders) |
| `order_delivery:read`, `order_line_item:read`, `order_address:read`, `shipping_method:read` | `POST /api/search/order-delivery` (receipt contents) |
| `order:update` | `POST /api/_action/order/{id}/state/process` (mark *in progress*) |

To connect a printer: *Settings › System › Integrations › Add integration*, select the role `order-printer`, and copy the access key ID and secret access key into the printer's `SHOPWARE_CLIENT_ID` / `SHOPWARE_CLIENT_SECRET`. The secret is only shown once.

Re-running install or update leaves an up-to-date role untouched and resets changed privileges, so don't edit the role by hand. Uninstalling with *keep user data* keeps the role, because integrations reference it.

## Backoffice roles and accounts

Install and update also create two ACL roles with fixed ids for the [ShopBite backoffice](https://github.com/shopbite-de/backoffice), where restaurant staff log in with their own Shopware user:

| Role | May |
| --- | --- |
| `ShopBite Management` | menu, prices, variants, extras and extras groups, sections, SEO, opening hours, orders, table reservations with rooms, tables and settings (76 privileges) |
| `ShopBite Personal` | today's orders, done/cancel, pausing online orders, lead times, opening hours read only, table reservations (19 privileges) |

Ordering on/off and the lead times go through `GET/PATCH /api/_action/shopbite/settings/{salesChannelId}`, guarded by the plugin privileges `shopbite_settings:read` and `shopbite_settings:update`. Neither role has `system_config:*` rights. `GET /api/_action/shopbite/settings` lists all sales channels (`{"channels": {"<id>": <read>}}`). A read returns:

```json
{
  "orderingOpen": false,
  "orderingPausedUntil": "2026-11-16T21:00:00+00:00",
  "menuCategoryId": "<id>",
  "preorderDays": 0,
  "shippingMethods": [
    {"id": "<id>", "name": "Lieferung", "fulfillment": "delivery", "leadTimeMinutes": 45, "leadTimeMinutesSet": true, "editable": true},
    {"id": "<id>", "name": "Abholung", "fulfillment": "pickup", "leadTimeMinutes": 20, "leadTimeMinutesSet": true, "editable": false}
  ]
}
```

`orderingOpen` says whether the shop takes orders now: the switch `isCheckoutEnabled` (channel value with the global value as fallback) is on and no timed pause is running. `/store-api/shopbite/config` returns the same value as `isCheckoutEnabled`. `orderingPausedUntil` is the end of a running timed pause in UTC, else null (also once the time has passed, and while the switch is off, because that pause has no end). `menuCategoryId` is the menu root from the plugin configuration (per sales channel, else its navigation category, also returned by `/store-api/shopbite/config`), `shippingMethods` lists the channel's active shipping methods (see [Delivery and pickup](#delivery-and-pickup); `leadTimeMinutesSet: false` = the method has no delivery time of a known unit and the default of 30 minutes applies; `editable` = the requesting user may change the lead time, i.e. not bound to branches or every sales channel of the method is one of their branches). `PATCH` accepts `{"orderingOpen"?: bool, "orderingPausedUntil"?: string|null, "preorderDays"?: int, "leadTimes"?: {"<shippingMethodId>": minutes}}` (minutes 1 to 1440, only shipping methods assigned to this sales channel, `preorderDays` a whole number from 0 to 14, see [Orders for later days](#orders-for-later-days), else 400) and answers with the new read; lead times are written first, in one transaction, ordering only after they are saved, so a refused or failed lead time leaves ordering untouched. A lead time is the delivery time of the shipping method (see [Delivery and pickup](#delivery-and-pickup) for how it is assigned), so it changes for **every** sales channel that uses the method.

Ordering can be paused in two ways, always for one sales channel:

| `PATCH` | Effect |
| --- | --- |
| `{"orderingOpen": false}` | paused until somebody reopens; replaces a timed pause |
| `{"orderingPausedUntil": "2026-11-16T22:00:00+01:00"}` | paused until that time, then open again by itself: nothing is written or scheduled at the end |
| `{"orderingOpen": true}` | reopens at once and removes the stored time |
| `{"orderingPausedUntil": null}` | removes the stored time; a pause without an end stays |

The time is ISO 8601 with an offset, in the future and at most 36 hours ahead (enough for a night whose last opening interval closes the next morning; use a holiday for longer closures), else 400. A time together with `orderingOpen` is a 400 as well, and a time while ordering is switched off is a 409, so a timed pause never ends one that staff started without an end. The client computes the time from the opening hours. The time is not a field of the plugin configuration: *Enable Checkout* there stays on during a timed pause, and only the settings route ends the pause early.

Accounts are managed on the command line (`--help` on each command):

```bash
bin/console shopbite:staff:create owner --role=management --name="Anna Rossi"
bin/console shopbite:staff:create counter --role=personal --branch=<salesChannelId> --generate-password
bin/console shopbite:staff:update counter --branch=<salesChannelId> | --role=... | --generate-password | --deactivate
bin/console shopbite:staff:list
```

Staff need at least one branch; management without a branch sees all. Branches are stored in the user custom field `shopbite_sales_channel_ids` (custom field set `shopbite_user_set`). The plugin enforces the binding in the Admin API: the restaurant settings route (`/api/_action/shopbite/settings`) answers 403 for other sales channels and lists only the user's own, searches on orders and their parts (line items, deliveries, transactions, customers, addresses, documents, ...) return only orders of the user's branches, requests that would reach orders through another entity (e.g. a sales channel's or a product's orders, also as filter, sorting or aggregation) are refused with 403, and writes and order action routes (state transitions, ...) on orders of other branches are refused as well. A bound user may change the lead time of a shipping method only when every sales channel it is assigned to is one of their branches (else 403). Admins, integrations and users without a branch are not restricted; a branch field that is set but unreadable allows no branch. Like the order printer role, the staff roles are reset on update and removed on uninstall without *keep user data*.

## Delivery and pickup

A shop has a shipping method for delivery and one for pickup. Two things matter for each (*Settings > Shipping* in the administration, German *Einstellungen > Versand > Versandarten*):

| What | Where | Without a value |
| --- | --- | --- |
| Fulfillment | custom field `shopbite_fulfillment` (set `shopbite_shipping_method_set`), select `delivery` \| `pickup` | `delivery` |
| Lead time: minutes until delivered or ready for pickup | the shipping method's Shopware **delivery time** (*Lieferzeit*) | 30 minutes |

The lead time is the **maximum** of the delivery time converted to minutes (unit minute ×1, hour ×60, day ×1440, week, month and year accordingly) and clamped to 1 to 1440 minutes, so "0-1 hour" is 60 and Shopware's default "1-3 days" is 1440. A delivery time of an unknown unit counts as 30 minutes. Shopware has no minute unit; the plugin adds it to the delivery time form in the administration (*Settings > Delivery times*, unit *Minute*) and to the cart's delivery date calculation, which rounds minutes up to full hours internally (core only knows hours to years) while the cart keeps reporting the configured minutes. Nothing else is read: the name of a method does not matter at runtime.

When the backoffice sets a lead time of X minutes (settings route below), the method gets a delivery time with unit minute and min = max = X: an existing one if there is one, else a new one named "X Minuten" in German languages and "X minutes" in all others. Existing delivery times are never changed, because other shipping methods (or products) may use them; a delivery time shared by two methods stays as it is when the lead time of one of them changes.

Install and update (from older versions) migrate the shipping methods once:

- Fulfillment, only where it is empty or invalid: pickup when the technical name or a name contains "abhol", "pickup" or "selbst", else delivery; written into every translation of the method.
- Lead time: every method that is assigned to a sales channel (active or not) and whose delivery time is not minute based (Shopware's "1-3 days", a "0-1 hour", ...) gets a minute delivery time with the value of the former plugin setting *Default Delivery Time* (the values set on the method's sales channels when they agree, else the global value, else 30). On a fresh install that means Shopware's *Standard* and *Express* get "30 Minuten". While the plugin is inactive (install runs the migrations before activation, or an update of an inactive plugin), the methods are not changed yet: the plan is remembered and activating the plugin assigns it. Methods in no sales channel and methods that already have a minute delivery time stay as they are. The former setting is deleted. A value of the custom field `shopbite_lead_time_minutes` of an unreleased development version wins over the setting; the field and its values are removed.

Shopware itself does not know the unit minute: without the plugin, every cart with such a delivery time fails ("Not supported unit minute"). So whenever the plugin moves a shipping method to a minute delivery time (migration or settings route), it remembers the method's previous delivery time (table `shopbite_shipping_method_delivery_time`):

- **Deactivate** (also before uninstall) puts the previous delivery time back on every such method that is still on a minute delivery time, and remembers that minute delivery time (also one chosen in the administration since) for the next activation. It is **refused**, without changing anything, while another shipping method (one the plugin did not move, e.g. set to minutes by hand) or a product still uses a delivery time in minutes; the message names them. Give them a delivery time with unit hour, day, week, month or year and try again.
- **Activate** gives the methods that are still on the restored delivery time their minute delivery time again.
- **Uninstall** is refused the same way, before anything is removed (also for a plugin that is already inactive). Without *keep user data* it drops the table; a later install migrates again.

`/store-api/shopbite/config` returns the active shipping methods of the sales channel:

```json
"shippingMethods": [
  {"id": "<id>", "fulfillment": "delivery", "leadTimeMinutes": 45},
  {"id": "<id>", "fulfillment": "pickup", "leadTimeMinutes": 20}
]
```

The storefront shows the earliest time per method from it, and the ordering window (see Key Features) checks the lead time of the shipping method selected in the cart. The backoffice changes the lead times through the settings route (see [Backoffice roles and accounts](#backoffice-roles-and-accounts)). The storefront caches the config route for 60 seconds and the backoffice purges it after saving settings, so changes show up within a minute at most.

## Orders for later days

*Orders for later days (days ahead)* (German *Vorbestellungen (Tage im Voraus)*) in the plugin configuration, `preorderDays` in the settings route: how many days ahead a guest may order, 0 to 14, per sales channel. 0 is the default and means today only. `/store-api/shopbite/config` returns it as `preorderDays`.

The client sends the wished moment with the order, ISO 8601 with an offset:

```http
POST /store-api/checkout/order
{"shopbiteWishedAt": "2026-11-20T18:30:00+01:00", "customerComment": "..."}
```

Without the field (or with `null`) nothing changes: the order is for today and checked against now. With it the plugin checks the wished moment instead of now, so an order for a later day goes through while the restaurant is closed. It has to lie in the opening hours of its day and not on a holiday: today from opening time on, but no sooner than now plus the lead time of the cart's shipping method, on a later day from opening time plus that lead time. The hours after midnight belong to the day whose service they end, also when they are entered as a row of their own (18:00 to 24:00, and 00:00 to 02:00 of the next day): a holiday closes that whole night. Pausing ordering stops orders for later days too. A moment of today is checked as well and then leaves the order as it is without the field.

A refused moment is answered like a closed restaurant: HTTP 400, code `CHECKOUT__CART_INVALID`, one of these keys in `detail` and `meta.parameters.errors`:

| Key | The wished moment |
| --- | --- |
| `shopbite-ordering-wish-unreadable` | is not ISO 8601 with an offset (a list, a number, an empty text, ...) |
| `shopbite-ordering-wish-past` | is over |
| `shopbite-ordering-wish-too-soon` | is today, but before now plus the lead time (5 minutes of grace) |
| `shopbite-ordering-wish-too-far` | is on a day beyond `preorderDays`, with 0 on any later day |
| `shopbite-ordering-wish-holiday` | is on a holiday |
| `shopbite-ordering-wish-closed` | is outside the opening hours of its day, or on a later day before opening plus lead time |
| `shopbite-ordering-paused` | any: ordering is paused |

The field counts only for the request that carries it: the cart keeps nothing of it, and `/store-api/checkout/cart` goes on naming what is true now (`shopbite-ordering-closed`).

An order for a later day gets two custom fields (set `shopbite_order_set`, date and time, UTC), and the shipping dates of its deliveries are the wished day:

| Custom field | Value |
| --- | --- |
| `shopbite_wished_at` | the wished moment |
| `shopbite_print_at` | when the receipt is to be printed: 06:00 (time zone of the shop) on the day the service opens, so on Friday for 00:30 in Friday's 18:00–02:00. Lead time plus 60 minutes before the wished moment if that is earlier (breakfast, open at night). Never before the order is placed |

Only the plugin writes them on orders of the Store API; values from a request are dropped. An order of today has neither.

## Table reservations

The reservation book of a restaurant: rooms, tables and reservations that the staff enters, kept in the [ShopBite backoffice](https://github.com/shopbite-de/backoffice). It is off by default and switched on per sales channel with the setting `reservations`. With `book` guests see nothing of it; with `online` they can also ask for a table in the shop, see [Table requests by guests](#table-requests-by-guests). No mail is sent; guests can have [messages on their device](#messages-to-guests).

The plugin decides, the client only shows: which table is free, which one fits best, what is within the opening hours and which step is possible.

After an update of the plugin run `bin/console plugin:update ShopBitePlugin` as soon as the new code is in place: until then the new columns are missing, and the staff's list of a day answers 500. The version that brings the [tables in the account](#in-the-account-of-a-customer) needs its migration before the first visitor: without the column `customer_id` requests of logged-in customers, the routes of the account and every change of the state of a reservation (the staff confirms, a guest cancels) answer 500. Shopware's deployment helper runs the migration before the new code gets visitors when it runs before the web server starts.

### Routes

Admin API, all below `/api/_action/shopbite/reservations/{salesChannelId}`. Ids are 32 hexadecimal characters in lower case.

| Route | Privilege | |
| --- | --- | --- |
| `GET /settings` | `shopbite_reservation_desk:read` | setting, length of a visit, deletion |
| `PATCH /settings` | `shopbite_reservation_setup:update` | change them |
| `GET /tables` | `shopbite_reservation_desk:read` | rooms and tables |
| `PUT /tables` | `shopbite_reservation_setup:update` | replace them |
| `GET ?day=YYYY-MM-DD` | `shopbite_reservation_desk:read` | the reservations of a day |
| `GET /requests` | `shopbite_reservation_desk:read` | what guests have asked for online and still wait for, whatever the day |
| `GET /free-tables` | `shopbite_reservation_desk:read` | the free tables for a visit, the best one first |
| `GET /free-times` | `shopbite_reservation_desk:read` | the times of a day with the tables that are free, for one number of people |
| `POST /` (without the slash) | `shopbite_reservation_desk:update` | a new entry |
| `POST /walk-in` | `shopbite_reservation_desk:update` | guests without a reservation sit down now |
| `POST /{id}/confirm`, `/decline`, `/cancel`, `/seat`, `/no-show`, `/free`, `/move`, `/change`, `/restore`, `/resume` | `shopbite_reservation_desk:update` | a step of an entry |

`ShopBite Personal` has the two `shopbite_reservation_desk` privileges, `ShopBite Management` also `shopbite_reservation_setup:update`. Neither role has a privilege on the entity `shopbite_reservation`, so Shopware's search, sync and state machine routes answer 403. Search and sync refuse it to administrators and integrations too. A user bound to branches gets 403 for every other sales channel.

A plugin without this feature answers 404 without a `code` of the plugin. Ask `GET /settings` to find out whether the feature is there and switched on, and its `features` for what came later: version 1.18.0 has no such field and answers `/free-times`, `/walk-in`, `/restore` and `/resume` with that 404.

Moments in a request are ISO 8601 **with an offset** (else 400); seconds are cut off. Answers give them in the time zone of the restaurant (business time zone of the sales channel, Shopware 6.7.13+, else Europe/Berlin), e.g. `2027-01-02T19:00:00+01:00`. Bodies are JSON; an unknown field is a 400.

### Settings

`GET /settings` works while the feature is off, too:

```json
{
  "reservations": "book",
  "features": ["freeTimes", "walkIn", "restore", "resume", "requests", "push", "pushCancelled"],
  "durations": [
    {"upToPeople": 2, "minutes": 90},
    {"upToPeople": 4, "minutes": 120},
    {"upToPeople": 8, "minutes": 150},
    {"upToPeople": null, "minutes": 180}
  ],
  "deleteAfterDays": 30,
  "minimumNoticeMinutes": 120,
  "daysAhead": 60,
  "lastArrivalMinutes": 60,
  "largestOnlineGroup": 9,
  "holdMinutes": 120,
  "push": false,
  "deletion": {"lastRunAt": "2026-12-29T03:00:12+01:00", "overdue": false}
}
```

- `reservations`: `off` (default), `book` (the staff keeps the book) or `online` (guests can ask for a table, too). For the staff `online` is like `book`. More values may follow; treat an unknown one as `book`.
- `features`: what this version can do beyond the first one (1.18.0): `freeTimes`, `walkIn`, the steps `restore` and `resume`, and `requests`: the value `online`, the five settings for it, `GET /requests` and the steps `confirm` and `decline`; `push`: the setting of this name; `pushCancelled`: with it on, a guest also gets a message when the staff cancels their table (without this name, in 1.22.0, they get none and have to be called). Only while `reservations` is not `off`. More names may follow, ignore unknown ones.
- `durations`: how long a visit takes by number of people, 1 to 10 steps with ascending `upToPeople`, the last one with `null` for everybody else; 15 to 720 minutes. A change counts for new entries, and for a reservation whose number of people is changed afterwards. The values above are the default.
- With `book` this answer has, compared with version 1.19.0, only `requests`, `push` and `pushCancelled` in `features`, the five settings for guests and `push` in addition. With `off` it is as before.
- `deleteAfterDays`: 1 to 365, default 30. See [Deletion](#deletion).
- What guests can ask for online, only in the answer while `reservations` is not `off`:

| Setting | Default | From, to | |
| --- | --- | --- | --- |
| `minimumNoticeMinutes` | 120 | 60, 10080 | how long before the visit at the latest |
| `daysAhead` | 60 | 1, 365 | for how many days after today |
| `lastArrivalMinutes` | 60 | 0, 720 | how long before closing guests arrive at the latest |
| `largestOnlineGroup` | 9 | 1, 500 | the largest group; the largest table is the limit as well |
| `holdMinutes` | 120 | 15, 1440 | how long a request holds its table, counted in opening time only. It ends 30 minutes before the visit at the latest, see [When nobody answers](#when-nobody-answers) |

- `push`: `true` or `false` (default), whether guests can have messages about their table on their device, see [Messages to guests](#messages-to-guests). Only in the answer while `reservations` is not `off`. Switched off, here or with `reservations: off`, every device is forgotten; switched on again, the guests have to subscribe again.

- `deletion.lastRunAt`: when the deletion last ran for this sales channel, `null` when it never did. `deletion.overdue`: it has not run for two days, so Shopware's scheduled tasks do not work. Show a warning then.

`PATCH /settings` takes any of `reservations`, `durations`, `deleteAfterDays`, `push` and the five for guests, and answers with the new settings. Switching off keeps tables and reservations; they are still deleted when their time has come. Going back from `online` to `book` keeps the requests: the staff can still answer them, and the guests can still see and cancel them. Only new ones are off.

With `off` every other route below answers 409 `SHOPBITE__RESERVATIONS_OFF`.

### Rooms and tables

`GET /tables`, in the order of the restaurant:

```json
{
  "revision": 4,
  "rooms": [
    {
      "id": "0b1c0e3f6a5b4f0e8f0d1c2b3a495867",
      "name": "Main room",
      "active": true,
      "tables": [
        {"id": "7f0f3c1d2e4b4a5c9d8e7f6a5b4c3d2e", "name": "T1", "minPeople": 1, "maxPeople": 2, "active": true, "upcoming": 3},
        {"id": "1a2b3c4d5e6f4a7b8c9d0e1f2a3b4c5d", "name": "T2", "minPeople": 2, "maxPeople": 4, "active": false, "upcoming": 0}
      ]
    }
  ]
}
```

`upcoming` is the number of reservations to come (confirmed, or seated and not over yet) and of requests that hold it.

`PUT /tables` takes the same body without `upcoming` and replaces everything: the order of the lists is the order of the restaurant, and a room or table that is missing is deleted. The client makes the ids of new rooms and tables, so the same request sent twice changes nothing twice. `revision` is the one last read (`0` when there is nothing yet). The answer is the new `GET /tables`.

- A table with reservations to come cannot be deleted: 409 `SHOPBITE__RESERVATION_TABLE_IN_USE`, `meta.tables` names them, and nothing is changed. Switch it off instead (`active: false`): it gets no new reservations and keeps those it has. A room that is switched off switches off its tables.
- Somebody else changed the tables meanwhile: 409 `SHOPBITE__RESERVATION_TABLES_CHANGED`, `meta.present` is the present `GET /tables`.
- At most 30 rooms and 300 tables, names of 1 to 64 characters, 1 to 500 people, `minPeople` not above `maxPeople`.

### A reservation

Every answer about a reservation has this shape:

```json
{
  "id": "5d1f0c9b8a7e4d6c9b8a7f6e5d4c3b2a",
  "revision": 1,
  "state": "confirmed",
  "day": "2027-01-02",
  "startsAt": "2027-01-02T19:00:00+01:00",
  "endsAt": "2027-01-02T21:00:00+01:00",
  "freedAt": null,
  "people": 4,
  "name": "Anna Muster",
  "phone": "+49 123 456789",
  "note": "Window, if possible",
  "tables": [{"id": "1a2b3c4d5e6f4a7b8c9d0e1f2a3b4c5d", "name": "T2", "roomId": "0b1c0e3f6a5b4f0e8f0d1c2b3a495867", "roomName": "Main room"}],
  "createdAt": "2026-12-29T17:20:03+01:00",
  "stateChangedAt": null,
  "stateChangedBy": null,
  "steps": ["cancel", "seat", "move", "change"]
}
```

- `state`: `confirmed`, `seated`, `no_show` or `cancelled`, for a request of a guest also `requested`, `declined` or `expired`. More states may follow.
- `day`: the day whose service the visit belongs to. 00:30 in Friday's 18:00–02:00 is Friday's.
- `endsAt`: planned end, start plus the length of the visit.
- `freedAt`: when the staff freed the table, only with `seated`.
- `name`: empty for guests without a reservation who gave none.
- `phone`, `note`: `null` when not given. `tables` can be empty for a past, cancelled or missed reservation whose table was deleted.
- `stateChangedAt`, `stateChangedBy`: the last change of the state and the name of the user who made it, from Shopware's state machine history; `null` before the first change, and the name also for an integration. `free` and `resume` keep the state, so they do not change these; the history has a row for them too.
- `steps`: the steps that are possible now by state and time; tables and opening hours are checked with the step itself. Show buttons only for these.

A reservation that a guest asked for online has one more field, others do not have it:

```json
"request": {"holdUntil": "2027-01-02T18:30:00+01:00", "cancelledBy": null, "sameNumber": 0}
```

`holdUntil` is the end of the hold time while it is `requested` or `expired`, else `null`. `cancelledBy` is `guest` or `staff` once it is `cancelled`. `sameNumber` is how many **other** entries of [the requests](#requests) have the same telephone number, `null` when it is neither `requested` nor `expired`. Anybody can send any number, so more than 0 is a hint to call back, not a reason to refuse. Numbers are compared in full with their country code; one that starts with a single 0 counts as German (`030 1234567` is `+49 30 1234567`).

### Requests

`GET /requests` answers `{"timeZone": "Europe/Berlin", "truncated": false, "reservations": [...]}` with the reservations that are `requested`, and those that are `expired` while their visit has not begun, because the staff can still say yes. First the `requested` ones, the one whose hold time ends next at the top, then the `expired` ones, the next visit at the top. At most 100; `truncated` is `true` when there are more. Only `expired` ones can be missing, because a restaurant has at most 20 `requested` ones at a time. The other states are in the list of their day.

### The reservations of a day

`GET ?day=2027-01-02`, with `&until=2027-01-10` for several days (at most 62, years 2000 to 2999, e.g. to list what a new holiday affects):

```json
{
  "timeZone": "Europe/Berlin",
  "days": [
    {
      "day": "2027-01-02",
      "holiday": false,
      "services": [{"opensAt": "2027-01-02T17:00:00+01:00", "closesAt": "2027-01-02T22:00:00+01:00"}]
    }
  ],
  "reservations": []
}
```

`reservations` holds all states, sorted by start. `services` are the opening hours of the day, also on a holiday, when no entry is possible. A night entered as two rows (17:30 to 24:00, and 00:00 to 02:00 of the next day) is one service of the day it began, as if it were one row. A holiday or new opening hours entered later cancel nothing: the reservations of that day stay in the list.

### Free tables

`GET /free-tables?people=4&startsAt=2027-01-02T19:00:00%2B01:00` for a new entry. For an entry that is to be moved add `reservationId`: its own tables count as free then, also when they are switched off, and `people` and `startsAt` may be left out. To seat it add `step=seat` too: guests who sit down take the table from this moment on, so it must be free from now to the planned end (the same goes for moving seated guests, without `step`). For a `change` add `step=change`: with another number in `people` than the reservation has, the visit is as long as that number takes; without `step=change` it keeps its length.

```json
{
  "day": "2027-01-02",
  "startsAt": "2027-01-02T19:00:00+01:00",
  "endsAt": "2027-01-02T21:00:00+01:00",
  "suggestedTableIds": ["1a2b3c4d5e6f4a7b8c9d0e1f2a3b4c5d"],
  "freeTables": [
    {"id": "1a2b3c4d5e6f4a7b8c9d0e1f2a3b4c5d", "name": "T2", "roomId": "0b1c0e3f6a5b4f0e8f0d1c2b3a495867", "roomName": "Main room", "minPeople": 2, "maxPeople": 4, "fits": true, "stillSeated": null},
    {"id": "7f0f3c1d2e4b4a5c9d8e7f6a5b4c3d2e", "name": "T1", "roomId": "0b1c0e3f6a5b4f0e8f0d1c2b3a495867", "roomName": "Main room", "minPeople": 1, "maxPeople": 2, "fits": false, "stillSeated": "5d1f0c9b8a7e4d6c9b8a7f6e5d4c3b2a"}
  ]
}
```

`suggestedTableIds` is the smallest free table that fits: `people` lies between `minPeople` and `maxPeople`, fewest empty seats, then the order of the restaurant; one with `stillSeated` comes after all others that fit. When no free table is large enough, it names several of one room, if they are enough together: the fewest tables, the largest first and the last one as small as possible, then the fewest empty seats, then the order of the restaurant; again without `stillSeated` if possible. Whether they can be put together is up to the staff. It is empty when nothing fits. `freeTables` has the fitting ones first, the best at the top, then the others for a group that needs several. `fits` speaks of the single table. The answer reserves nothing.

`stillSeated` is the id of a reservation whose guests are past their planned end and not freed yet, else `null`. It is set when the visit begins less than three hours after that planned end. The table counts as free, because a forgotten `free` must not lose it for the night: show the mark and let the staff look.

A time that an entry would be refused for is refused here with the same error. With `reservationId` and the time the reservation has, a `confirmed` or `seated` one is answered with 200 also after its planned end: what counts then is which tables are free at this moment.

### Free times

`GET /free-times?day=2027-01-02&people=5` answers for a whole day what an entry without `tableIds` would get. For a change of an existing one add `reservationId`; `people` may be left out then.

```json
{
  "timeZone": "Europe/Berlin",
  "day": "2027-01-02",
  "holiday": false,
  "services": [{"opensAt": "2027-01-02T17:00:00+01:00", "closesAt": "2027-01-02T22:00:00+01:00"}],
  "people": 5,
  "times": [
    {"startsAt": "2027-01-02T19:00:00+01:00", "endsAt": "2027-01-02T21:30:00+01:00", "free": true, "suggestedTableIds": ["1a2b3c4d5e6f4a7b8c9d0e1f2a3b4c5d"], "stillSeated": false},
    {"startsAt": "2027-01-02T19:15:00+01:00", "endsAt": "2027-01-02T21:45:00+01:00", "free": false, "suggestedTableIds": [], "stillSeated": false}
  ]
}
```

- `day`, `holiday` and `services` as in [the reservations of a day](#the-reservations-of-a-day).
- `times`: each opening and every quarter hour of the clock until before closing, in order. A time after midnight is in the list of the day whose service it belongs to. When the clock is set back, 02:00 to 02:45 come twice with different offsets.
- A time that an entry would be refused for whatever the tables is missing: on a holiday, when the visit would be over by now, more than 366 days ahead. A time that has passed is there while the visit would still last.
- `free`: an entry without `tableIds` is accepted and gets `suggestedTableIds`. With `false` it is refused with 409 `SHOPBITE__RESERVATION_NO_TABLE`; the staff can still name free tables that do not fit, see `GET /free-tables`.
- `stillSeated`: at one of the suggested tables guests may still sit past their planned end.
- The answer reserves nothing.

With `reservationId` it speaks of the step `change` with this `startsAt` and `people`. Each time has one more field, `keepsTables`: the change is accepted without `tableIds`, the reservation keeps its tables. `free` is then `keepsTables` or a suggestion; without `keepsTables` send the suggestion as `tableIds`. The start it has is always in the list of its day. Seated guests have only that one, and a reservation that cannot be changed has none.

### A new entry

`POST`:

```json
{
  "attemptId": "b1f7c1de-3f0c-4a55-9b57-0f8f0f1f2a3b",
  "people": 4,
  "startsAt": "2027-01-02T19:00:00+01:00",
  "name": "Anna Muster",
  "phone": "+49 123 456789",
  "note": "Window, if possible",
  "tableIds": ["1a2b3c4d5e6f4a7b8c9d0e1f2a3b4c5d"]
}
```

| Field | |
| --- | --- |
| `attemptId` | 8 to 64 characters `A-Z a-z 0-9 _ -`, made once per entry form and sent again with every retry |
| `people` | 1 to 500 |
| `startsAt` | within the opening hours (up to a minute before closing) and not on a holiday, at most 366 days ahead. A time that has passed is accepted while the visit would still last, for guests who are already there |
| `name` | 1 to 100 characters |
| `phone` | optional, up to 40 characters |
| `note` | optional, up to 200 characters. Do not ask for health data such as allergies |
| `tableIds` | optional, 1 to 20. Without it the entry gets the suggested table. The tables must be free and active; whether they are large enough is up to the staff |

201 with the reservation. The same `attemptId` again stores nothing and answers 200 with the stored reservation **as it is now**, whatever else the body says; so make a new `attemptId` for another entry, and when the staff changes the form after an unanswered request, compare the answer with it.

### Guests without a reservation

`POST /walk-in` seats them at once:

```json
{"attemptId": "b1f7c1de-3f0c-4a55-9b57-0f8f0f1f2a3b", "people": 2, "tableIds": ["7f0f3c1d2e4b4a5c9d8e7f6a5b4c3d2e"], "name": "Anna Muster", "until": "2027-01-02T20:00:00+01:00"}
```

`attemptId`, `people` and `tableIds` as for an entry; both share the attempts. `name` is optional. `until` is an optional planned end, for a table that is reserved again soon: after now, at most 720 minutes ahead, and the start of the next reservation is possible. Without it the visit is as long as the settings say. The tables must be free from now to the planned end.

201 with the reservation, `seated` and with `startsAt` now, to the minute. The same `attemptId` again answers 200 with the stored one as it is now, also after `until`. Now has to be within the opening hours, as for an entry; the errors are the same, and a request that arrives after `until` is a 400 `SHOPBITE__RESERVATION_OVER`.

From then on it is a reservation like any other. Another number of people in a `change` sets the planned end by the settings, whatever `until` was. Seated by mistake: `no-show`, then `cancel`.

### Steps

`POST /{id}/<step>` with the `revision` of the reservation the staff saw; the answer is 200 with the reservation:

| Step | Body | |
| --- | --- | --- |
| `confirm` | `{"revision": 1, "tableIds"?: [...]}` | yes to a request, `tableIds` for other tables than it holds |
| `decline` | `{"revision": 1}` | no to a request |
| `cancel` | `{"revision": 1}` | |
| `seat` | `{"revision": 1, "tableIds"?: [...]}` | the guests are here, `tableIds` when they sit elsewhere. The tables must be free from now on, so somebody who comes early can meet a 409 |
| `no-show` | `{"revision": 1}` | from the start of the visit on. On a seated reservation it takes back a wrong tap on `seat` |
| `free` | `{"revision": 2}` | the guests have left, the table is free from now on |
| `move` | `{"revision": 1, "startsAt"?: "...", "tableIds"?: [...]}` | at least one of both. Without `tableIds` the tables stay, and it is refused when one is taken at the new time. Seated guests can change the table at any time, also after the planned end. The length of the visit stays |
| `change` | `{"revision": 1, "people"?: 5, "name"?: "...", "phone"?: "...", "note"?: "...", "startsAt"?: "...", "tableIds"?: [...]}` | at least one of them; what is left out stays. Limits of the texts as for a new entry; `null` or an empty text removes `phone` or `note`. See [Changing a reservation](#changing-a-reservation) |
| `restore` | `{"revision": 2, "tableIds"?: [...]}` | takes back `cancel` |
| `resume` | `{"revision": 3, "tableIds"?: [...]}` | takes back `free`: the same guests have the table again |

A request of a guest. Every other step is 409 for these three states, and `confirm` and `decline` are 409 for all states of the next table, except that `confirm` of what is `confirmed` gives the same:

| Step | `requested` | `expired` | `declined` |
| --- | --- | --- | --- |
| `confirm` | `confirmed`. Its tables are held already; others have to be free | the late yes: `confirmed`, if tables are free and the visit has not begun | 409 |
| `decline` | `declined` | `declined`, until the visit begins | same |
| `move`, `change` | as for `confirmed`; it stays `requested` | 409 | 409 |

The end of the hold time changes no `revision`: an answer that arrives a second late is carried out as a late one, if it can be. A `requested` reservation that is moved to an earlier time holds its table until 30 minutes before the new start at the latest (until the new start, if the restaurant is open for less than 30 minutes until then, or if that moment has passed). Moved to a start that has passed, it is `expired` at once: confirm it first, then move it.

| Step | `confirmed` | `seated` | `seated`, freed | `no_show` | `cancelled` |
| --- | --- | --- | --- | --- | --- |
| `cancel` | `cancelled` | 409 | 409 | 409 | same |
| `seat` | `seated`, if the tables are free | same at the same tables or without `tableIds`, else 409 (use `move`) | same at the same tables or without `tableIds`, else 409 | `seated`, if the tables are free; after the planned end 400 `SHOPBITE__RESERVATION_OVER` | 409 |
| `no-show` | `no_show`, before the start 409 | `confirmed` again | 409 | same | 409 |
| `free` | 409 | freed | same | 409 | 409 |
| `move` | time and tables | tables only, a new time is 409 | 409 | 409 | 409 |
| `change` | people, name, phone, note, time and tables | the same without the time, a new time is 409 | 409 | 409 | 409 |
| `restore` | 409 | 409 | 409 | 409 | `confirmed`, if the tables are free; after the planned end 400 `SHOPBITE__RESERVATION_OVER` |
| `resume` | 409 | same at the same tables or without `tableIds`, else 409 | not freed any more, if the tables are free from now on; after the day of the visit 400 `SHOPBITE__RESERVATION_OVER` | 409 | 409 |

A step that has already happened answers 200 with the present reservation and changes nothing, so repeat it after a lost answer with the same body. When the reservation has changed since `revision` in another way, the step is refused with 409 `SHOPBITE__RESERVATION_CHANGED` and `meta.reservation`, the present one: show it and let the staff decide again.

A `confirmed` or `requested` reservation takes its tables from its start to its planned end, a `seated` one from the moment the guests sat down to its planned end or until it is freed. One that starts when another ends is possible. After the planned end nothing is taken any more, also when the guests stay: see `stillSeated`. A wrong tap on `seat` days ahead takes the table until it is taken back with `no-show`.

What a reservation has it keeps: its own tables count as available to it when they are switched off.

`restore` and `resume` give back the tables it had, or those in `tableIds`. When others have one now, the answer is 409 `SHOPBITE__RESERVATION_TABLE_TAKEN` with the free tables; send the step again with some of them. The same goes when the tables it has left, because one was deleted, have fewer seats than its people; `meta.tableIds` is empty then. So a group that was squeezed in on purpose comes back only with its tables named in `tableIds`, which are not checked for seats. For `resume` a table is also taken while others stay there past their planned end (`stillSeated`); it is not among the free ones of that answer. The day of the visit ends at midnight, or with the planned end of a visit that runs past it. Everything else of the reservation is as it was.

#### Changing a reservation

`change` does everything in one step or nothing: one more person and an hour later is `{"revision": 1, "people": 5, "startsAt": "2027-01-02T20:00:00+01:00"}`. A form can send people, texts and time each time: what is the same as before counts as left out. Send `tableIds` only when the staff has chosen the tables, because naming them skips the check of the seats below. The state and its history stay as they are.

- **Length**: another number of people sets the planned end anew, start plus the length that the settings now give for that number. This is also so for seated guests: their visit still counts from `startsAt`, not from when they sat down. With fewer people the visit can become shorter, for guests who have been there for long even over (`stillSeated`). Without another number the length stays, also when the settings have changed since.
- **Tables** stay without `tableIds`. More people than before need as many seats: when the largest numbers of people of the tables add up to less, the answer is 409 `SHOPBITE__RESERVATION_NO_TABLE`. The staff may squeeze them in: tables named in `tableIds`, also the present ones, are not checked for seats. Fewer people keep their tables, also below the smallest number; `free-tables` with `step=change` names a better one.
- The tables must be free when the reservation needs more than it has: a new time, other tables or a later end. If the longer visit meets the next one, the answer is 409 `SHOPBITE__RESERVATION_TABLE_TAKEN`. Name, phone, note, and fewer people at the same time and tables, are not refused, unless their visit gets longer.
- Both refusals name the free tables for the changed visit. Send the request again with some of them in `tableIds`.

### Errors

`{"errors": [{"status": "409", "code": "...", "detail": "...", "meta": {...}}]}`. `detail` is English and for developers; it never contains guest data.

| Status | Code | When, `meta` |
| --- | --- | --- |
| 400 | `SHOPBITE__RESERVATION_INVALID` | a field is missing, unknown or not allowed; `meta.field` |
| 400 | `SHOPBITE__RESERVATION_CLOSED` | the start is outside the opening hours |
| 400 | `SHOPBITE__RESERVATION_HOLIDAY` | the start is on a holiday |
| 400 | `SHOPBITE__RESERVATION_OVER` | the visit would be over already; `meta.reservation` with a step |
| 400 | `SHOPBITE__RESERVATION_TOO_FAR` | the start is more than 366 days ahead |
| 403 | `SHOPBITE__BRANCH_ACCESS_DENIED` | the sales channel is not one of the user's branches |
| 403 | `FRAMEWORK__MISSING_PRIVILEGE_ERROR` | the user lacks the privilege (Shopware) |
| 404 | `SHOPBITE__SALES_CHANNEL_NOT_FOUND` | |
| 404 | `SHOPBITE__RESERVATION_NOT_FOUND` | unknown, of another sales channel, or past its deletion period |
| 409 | `SHOPBITE__RESERVATIONS_OFF` | the setting is `off` |
| 409 | `SHOPBITE__RESERVATION_TABLE_TAKEN` | a named table is taken, switched off (and not the reservation's own) or gone; `meta.tableIds` (these; empty when `restore` or `resume` find too few seats at the tables that are left), `meta.suggestedTableIds`, `meta.freeTables` |
| 409 | `SHOPBITE__RESERVATION_NO_TABLE` | no free table fits, nor several of one room together; `meta.suggestedTableIds` (empty), `meta.freeTables`. With `change`: the present tables have too few seats for more people; `meta.suggestedTableIds` (the free table that fits, or several together, if there are any), `meta.freeTables` |
| 409 | `SHOPBITE__RESERVATION_CHANGED` | changed since the `revision`; `meta.reservation` |
| 409 | `SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE` | not in this state; `meta.reservation` |
| 409 | `SHOPBITE__RESERVATION_NOT_STARTED` | `no-show` before the start; `meta.reservation` |
| 409 | `SHOPBITE__RESERVATION_TABLE_IN_USE` | a table with reservations to come would be deleted; `meta.tables` (`id`, `name`, `upcoming`) |
| 409 | `SHOPBITE__RESERVATION_TABLES_CHANGED` | the tables changed since the `revision`; `meta.present` |
| 409 | `SHOPBITE__RESERVATION_NOT_AVAILABLE` | guests only: this cannot be asked for online; `meta` is an answer of [the options](#options) |
| 409 | `SHOPBITE__RESERVATION_PUSH_OFF`, `SHOPBITE__RESERVATION_PUSH_KEY_CHANGED` | guests only: see [Messages to guests](#messages-to-guests) |
| 429 | `SHOPBITE__RESERVATION_TOO_MANY_REQUESTS` | guests only: over the [limits](#limits) of one client; header `Retry-After` and `meta.retryAfter`, seconds |
| 503 | `SHOPBITE__RESERVATION_BUSY` | other requests held the book for more than five seconds; nothing is stored, send the same request again |

### Table requests by guests

With `reservations: online` guests ask for a table in the shop, without a login. Who is logged in can do the same, and finds the table in the account as well, see [In the account of a customer](#in-the-account-of-a-customer). It is a request: the plugin holds a table for it, and it counts once the staff confirms it. Nothing is confirmed on its own.

Store API, all `POST` with a JSON body, all answers with `Cache-Control: no-store, private`:

| Route | |
| --- | --- |
| `/store-api/shopbite/reservation/options` | what is free near a wished time |
| `/store-api/shopbite/reservation` | ask for a table |
| `/store-api/shopbite/reservation/status` | what has become of it |
| `/store-api/shopbite/reservation/cancel` | the guest does not come |

| Setting | `options`, a new request | `status`, `cancel`, a stored request sent again, and the account |
| --- | --- | --- |
| `online` | yes | yes |
| `book` | 409 `SHOPBITE__RESERVATIONS_OFF` | yes |
| `off` | 409 `SHOPBITE__RESERVATIONS_OFF` | 409 `SHOPBITE__RESERVATIONS_OFF` |

So a restaurant that is overrun goes back to `book`, and whoever has asked already still sees the answer and can cancel. Whether guests can ask is in `GET /store-api/shopbite/config`: `"reservations": {"largestGroup": 6, "daysAhead": 60}`. The field is there only while they can; without it show no form, but keep the page for the status. It is missing also while there is no table that is switched on.

#### Options

`{"people": 2, "day": "2027-01-02", "time": "19:00"}`, day and time as on the clock in the restaurant. 00:30 for a day that is open past midnight is in the night that follows, also when the hours after midnight are a row of their own. It is in the morning of the day itself only when that day opens at 00:00 and the evening before does not run into it (closed, or open around the clock).

```json
{
  "timeZone": "Europe/Berlin",
  "people": 2,
  "wished": "taken",
  "options": [
    {
      "day": "2027-01-02",
      "startsAt": "2027-01-02T19:30:00+01:00",
      "endsAt": "2027-01-02T21:00:00+01:00",
      "room": {"id": "0b1c0e3f6a5b4f0e8f0d1c2b3a495867", "name": "Main room"},
      "table": {"name": "T1"}
    }
  ],
  "reason": null
}
```

- `wished`: `free`, `taken`, `tooSoon` (less than the minimum notice, or past), `tooFar`, `holiday`, `closed` (also after the last arrival) or `between` (guests come at an opening or a quarter hour of the clock). `null` when it was not looked at.
- `options`: the wished time alone when it is `free`. Else up to four, the nearest first and at least 30 minutes apart: within two hours of the wished time, else of that day, else the same time (within two hours) on the next three open days.
- `reason`, exactly when `options` is empty: `groupTooLarge`, `nothingFree` or `tooManyRequests` (20 are unanswered). For all of them: please call. Treat an unknown one the same.
- Each option names the table that is planned. Only single tables are offered; several together, and a separate room, are up to the staff.
- The answer reserves nothing.

#### A request

```json
{
  "attemptId": "Zk3f0aQ9_sX-81mPq7TrVb",
  "people": 2,
  "startsAt": "2027-01-02T19:30:00+01:00",
  "roomId": "0b1c0e3f6a5b4f0e8f0d1c2b3a495867",
  "name": "Anna Muster",
  "phone": "+49 30 1234567",
  "note": "Window, if possible"
}
```

| Field | |
| --- | --- |
| `attemptId` | 20 to 64 characters `A-Z a-z 0-9 _ -`, **random** (e.g. a UUID): whoever has it gets the code of the reservation. Made once per form and sent again with every retry |
| `people` | as in the options |
| `startsAt` | as in the option |
| `roomId` | optional, `room.id` of the option. If the table is gone, another one of this room at the same time is taken |
| `name` | 1 to 100 characters, at least one of them visible |
| `phone` | up to 40 characters: digits, spaces and `+ ( ) / . -`, at least 7 digits |
| `note` | optional, up to 200 characters. Do not ask for health data such as allergies |

201 with the status of the reservation (below) and its `code`. Show the table of this answer, it can be another one than in the option. The same `attemptId` again stores nothing and answers 200 with the stored one as it is now, whatever else the body says.

When it cannot be had (any more) the answer is 409 `SHOPBITE__RESERVATION_NOT_AVAILABLE`, and `meta` is a new answer of the options.

The code is the only key to the reservation. It is derived from the id and the secret of the shop (`APP_SECRET`) and not stored. Never put it into an address that reaches a server or a log. A new `APP_SECRET` makes all codes invalid.

#### Status and cancellation

Both take `{"code": "..."}` and answer 200:

```json
{
  "state": "requested",
  "timeZone": "Europe/Berlin",
  "day": "2027-01-02",
  "startsAt": "2027-01-02T19:30:00+01:00",
  "endsAt": "2027-01-02T21:00:00+01:00",
  "people": 2,
  "tables": [{"name": "T1", "roomName": "Main room"}],
  "holdUntil": "2027-01-02T17:42:10+01:00",
  "canCancel": true
}
```

| `state` | |
| --- | --- |
| `requested` | the staff has not answered yet; the table is held until `holdUntil` |
| `confirmed` | the table is reserved, also while the guests sit there |
| `declined` | |
| `expired` | nobody has answered in time, the table is not held any more. The staff can still confirm it |
| `cancelled` | by the guest or the staff |
| `over` | the visit is over, or the guests did not come |

`tables` is empty for all but the first two. The staff can change day, time, people and table, so show what the answer says. It never contains name, number or note.

`cancel` is possible until the visit begins, while `canCancel` is `true`; later it is 409 `SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE` with the status in `meta.reservation`. Again after a lost answer it gives the same. An unknown code, a wrong one, one of another sales channel and that of a deleted reservation all get the same 404 `SHOPBITE__RESERVATION_NOT_FOUND`.

#### In the account of a customer

A request that is sent with the context token of a logged-in customer belongs to that customer. Nothing in the body says so, and the answer is the same as without a login. The routes need a login with an account (`sw-context-token`), and are `POST` with a JSON body, `Cache-Control: no-store, private`:

| Route | |
| --- | --- |
| `/store-api/shopbite/account/reservations` | their tables in this sales channel, in pages |
| `/store-api/shopbite/account/reservations/{id}` | one of them |
| `/store-api/shopbite/account/reservations/{id}/cancel` | they do not come |

The list takes `{"page": 1, "limit": 20}`, both optional, `page` up to 1000 and `limit` up to 50:

```json
{
  "total": 1,
  "upcoming": 1,
  "page": 1,
  "limit": 20,
  "reservations": [
    {
      "id": "01a2d234934e76c8814ec8b7249bba30",
      "isUpcoming": true,
      "state": "requested",
      "timeZone": "Europe/Berlin",
      "day": "2027-01-02",
      "startsAt": "2027-01-02T19:30:00+01:00",
      "endsAt": "2027-01-02T21:00:00+01:00",
      "people": 2,
      "tables": [{"name": "T1", "roomName": "Main room"}],
      "holdUntil": "2027-01-02T17:42:10+01:00",
      "canCancel": true
    }
  ]
}
```

- `total` and `upcoming` count all pages. Upcoming ones come first, the next visit at the top; then the others, the latest visit at the top.
- `isUpcoming`: the customer can still cancel it, or the visit goes on. So `requested`, `confirmed`, and `expired` until the visit would have begun; never `cancelled`, `declined` or `over`, also when the day is still to come.
- An entry is the [status](#status-and-cancellation) with `id` and `isUpcoming`, also as the answer of the two other routes. It has no name, number, note or `code`. Like there, `tables` is empty for all but `requested` and `confirmed`.
- `cancel` follows the rules of the code, and the staff sees it the same way.
- The code of such a request goes on working without a login.

| Answer | |
| --- | --- |
| 403 `FRAMEWORK__ROUTING_CUSTOMER_NOT_LOGGED_IN` | nobody is logged in, or a customer without an account (ordered as a guest) |
| 404 `SHOPBITE__RESERVATION_NOT_FOUND` | not theirs, of another sales channel, deleted, unknown, or no id: always the same |
| 404 with the code `0` | an older plugin that does not have these routes |
| 409 `SHOPBITE__RESERVATIONS_OFF` | the setting is `off`. With `book` all three still answer |
| 400, 409, 429, 503 otherwise | as for the routes with the code; `meta.reservation` of a refused cancellation is an entry |

A shop shows the overview while guests can ask online (`reservations` in the config) or `upcoming` is not 0, and hides it on the 404 of an older plugin and on the 409.

Whose table it is:

- It is the login at the start of the request. Logged out or logged in as somebody else meanwhile: the request goes on with the login it began with.
- None: asked for before the login (also when the same attempt is sent again after it), asked for as a customer without an account, entered by the staff. Nothing is ever matched by name or number.
- A customer who is bound to a sales channel is logged in there only. Every sales channel shows its own tables.
- The account is deleted, by the customer or in the Administration: the link is gone at once, the reservation stays for the staff and the code until its [deletion](#deletion). A request that is under way is stored without the link; a cancellation that waits gets 404 and changes nothing. On MariaDB the deletion itself can fail (error 1020) when one of the customer's reservations changes at the same moment: account and link stay, and deleting again works. This comes from the foreign key (`ON DELETE SET NULL`) and was seen with plain SQL only.
- The staff does not see whether a request came from an account.

#### Limits

| What | Limit | Over it |
| --- | --- | --- |
| calls of the four routes, those of the account and those for messages by one client | 60 a minute | 429 |
| requests by one client that could get a table | 3 in 10 minutes, 10 a day | 429 |
| devices by one client that subscribe to messages | 10 in 10 minutes | 429 |
| unanswered requests of a restaurant | 20 | 409, reason `tooManyRequests` |
| tables held by unanswered requests at one time | half of the active ones, rounded up | 409, the time is `taken` |

So requests in masses, from however many clients, leave half of the tables to the staff and to guests who call. Requests that are declined, expired or cancelled do not count. The telephone number is no limit: no answer to a guest depends on it, and the staff sees `sameNumber`.

The first three are limits of Shopware's rate limiter, `shopbite_reservation_ask`, `shopbite_reservation_send`, `shopbite_reservation_send_daily` and `shopbite_reservation_push`. A shop changes them in its own `config/packages/shopware.yaml` below `shopware.api.rate_limiter`.

A client is an IPv4 address or the first 64 bits of an IPv6 address. **When a storefront calls the Store API from its server, that is the address of the storefront for all guests**, unless the storefront sends the guest's address in `X-Forwarded-For` and Shopware trusts it (Symfony's `framework.trusted_proxies`; Shopware's template does not set it). Check this before you switch on `online`: otherwise all guests together have the limits of one. Several application servers need a shared `LOCK_DSN` and cache for these limits; the limits of the restaurant and the tables hold in any case.

#### When nobody answers

The end of the hold time is stored with the request and compared on every read, so the table is free from that moment on, also when the scheduled tasks stand still. `shopbite.reservation.expire_requests` only writes the state down, once an hour.

A request holds its table for `holdMinutes` of opening time (holidays do not count), but until 30 minutes before the visit at the latest. **If the restaurant is open for less than 30 minutes between the request and that moment, it holds the table until the visit begins.** So no request expires before anybody could see it. With `holdMinutes` 120 and an opening at 17:00:

| Asked for | The visit | The table is held until |
| --- | --- | --- |
| at night | 20:00 | 19:00 |
| at night | 18:15 | 17:45 |
| at night | 17:45 | 17:45, the start |
| at 17:00 | 19:00 | 18:30 |

### Messages to guests

A guest who wants it gets messages about one table on their device, also while the page is closed (Web Push): the restaurant has confirmed or declined it, moved it to another day or time, or cancelled it, and a reminder 24 hours and 2 hours before. Nothing else. It is off by default and switched on per restaurant with [`push`](#settings). The plugin sends the messages itself, through Shopware's queue, to the push service of the browser.

It needs a message worker and the scheduled tasks that run all the time, like every shop. With the worker running a guest hears of an answer within seconds, and of a reminder at most five minutes after its moment (the interval of the task `shopbite.reservation.push_messages`). While no restaurant of the shop has the messages on, that task is inactive: Shopware registers it as active with an installation or an update, and its first run ends that with a few short queries. The setting switches it on again, also when its row is missing. A step of the staff never waits for a push service and never fails because of one. The server needs https to the hosts below; without them everything else works as before.

#### Is it there

`GET /store-api/shopbite/config` has `"reservationPush": {"publicKey": "B..."}` exactly while messages are on, also with `reservations: book` for those who asked before. Without the field (off, or an older plugin) offer nothing and call none of these routes: an older plugin answers 404 with the code `0`.

The backoffice shows the switch when `features` of [the settings](#settings) has `push`.

#### Routes

Store API, all `POST` with a JSON body, all answers with `Cache-Control: no-store, private`. What opens the table is the same as for its status and its cancellation: the code, or the login and the id.

| With the code | In the account | |
| --- | --- | --- |
| `/store-api/shopbite/reservation/push` | `/store-api/shopbite/account/reservations/{id}/push` | does this device get messages |
| `/store-api/shopbite/reservation/push/subscribe` | `.../{id}/push/subscribe` | it wants them |
| `/store-api/shopbite/reservation/push/unsubscribe` | `.../{id}/push/unsubscribe` | it does not any more |

| Field | For | |
| --- | --- | --- |
| `code` | all, not in the account | the code of the reservation |
| `endpoint` | all | `subscription.endpoint` |
| `p256dh`, `auth` | subscribe | `subscription.toJSON().keys`, base64url |
| `language` | subscribe | `de` or `en`, the language of the page |
| `publicKey` | subscribe | the key the browser has subscribed with: `publicKey` of the config |

All three answer 200:

```json
{"subscribed": true, "reference": "FpI1QUiipj7fRwIWAHhnKdGSnQiVWdym", "reservation": {"state": "requested", "...": "..."}}
```

- `reservation` is the [status](#status-and-cancellation), in the account the entry of the list. Show it: the staff may have answered a moment ago, and then no message about that comes.
- `reference` names the table in its messages. Keep it next to the code. It opens nothing, and no route takes it.
- A device can subscribe while the guest can cancel the table (`canCancel`). To ask and to unsubscribe is possible in every state.
- The same device again is the same, also with another language or other keys.

| Answer | |
| --- | --- |
| 400 `SHOPBITE__RESERVATION_INVALID` | `meta.field`; `endpoint` also for a browser whose push service is not in the list below |
| 403, 404, 429, 503 | as for the status and the cancellation |
| 409 `SHOPBITE__RESERVATIONS_OFF`, `SHOPBITE__RESERVATION_PUSH_OFF` | there are no messages (any more). The plugin has forgotten every device |
| 409 `SHOPBITE__RESERVATION_PUSH_KEY_CHANGED` | the restaurant has another key now, `meta.publicKey`: `unsubscribe()` in the browser, `subscribe()` with this one, send it again |
| 409 `SHOPBITE__RESERVATION_STEP_NOT_POSSIBLE` | cancelled, declined, over or begun; `meta.reservation` |

#### What the service worker gets

The `push` event has this JSON, and no text: the service worker of the storefront writes it, because that is where the languages and the tone of the shop are.

```json
{"version": 1, "kind": "moved", "state": "confirmed", "date": "2027-01-09", "time": "19:30", "language": "de", "reference": "FpI1QUiipj7fRwIWAHhnKdGSnQiVWdym", "sentAt": 1799436600000}
```

| `kind` | |
| --- | --- |
| `confirmed`, `declined` | the answer of the restaurant. `confirmed` can come again after `cancelled`: the table stands after all |
| `moved` | another day or time. `state` is `confirmed`, or `requested` when the answer is still to come. Say that too: it can be the first the guest hears |
| `cancelled` | the restaurant has cancelled the table: nobody expects the guest any more. `state` is `cancelled`, `date` and `time` are those of the visit that is off |
| `reminder24`, `reminder2` | the visit is at this time on the next day; in two hours |

- `date` and `time` are those on the clock of the restaurant. Show them as they are, and convert no time zone. 00:30 has the date of the calendar, not `day` of the status, which is the evening before.
- More kinds may follow. Of an unknown `kind` or `version` take nothing but `language` and `reference`, no day and no time, and show a general text that leads to the page: "There is news about your table". Showing nothing is not possible: browsers then show a text of their own or end the subscription.
- There is no name, no number and no code in it. The message is encrypted for the browser, but a notification can be read on a locked screen and is kept by the browser, and the code is the key to the table. **To open the page** the service worker takes the page of the tables in `language`; the storefront knows from `reference` which one it is, because it has kept the code on its side.
- `sentAt` is the moment of sending in milliseconds since 1970.
- **What replaces what.** Show an answer (every kind but the reminders) with the `tag` `<reference>`, a reminder with `<reference>-reminder`. So a newer answer replaces the older one, and a reminder never covers that the table was moved. Close the open reminder when an answer comes: it may have the old time. A phone that was off can get them in the wrong order: when the open answer has a later `sentAt` than the message that arrives, show that answer again and not the message.
- The push service does the same for a phone that is off: it keeps the last answer until the visit begins, and the last reminder for half an hour.

For the storefront:

- Ask for the permission only after a tap.
- The browser has one subscription for all tables of the shop. Before you call `unsubscribe()` of the browser, make sure that no other table needs it; for one table our route is enough.
- When you end a subscription in the browser, unsubscribe its tables with our route too. Most push services say that the old address is gone, and the plugin then deletes it with the next message. Mozilla does not for Firefox on Android: the old address stays until the visit is over, as one of the five devices, and messages to it reach nobody.
- Compare `subscription.options.applicationServerKey` with `publicKey` and subscribe anew when they differ. Each restaurant (sales channel) has its own key.
- `pushsubscriptionchange`, and a visit with an endpoint that is not subscribed any more: send the new one for each table.
- Unsubscribe the tables of an account at its logout, if others use the device. The plugin cannot know of it.

#### When a message is sent

| What happens | Messages |
| --- | --- |
| the staff confirms, also late | `confirmed`, and the reminders that are to come: confirmed less than 24 hours ahead only the second one, less than 2 hours ahead none |
| the staff declines | `declined` |
| the staff changes day or time (`move`, `change`) | `moved`, and the reminders for the new time. Those for the old one are never sent |
| the staff cancels a confirmed table | `cancelled` |
| the guest cancels, or an administrator with Shopware's own route | none |
| another table, name, number or number of people | none |
| cancelled, declined, expired, seated, no-show | no reminder |
| the staff restores a cancelled one | the reminders that are to come, and what this device does not know yet: `confirmed` when it has got `cancelled`, when the guest had cancelled, or when it has never got `confirmed`; `moved` when it knows only an older time; else nothing |
| a device subscribes again, with another language or other keys | as before, also a reminder that is due at this moment |
| somebody subscribes after the answer | the reminders that are to come |

- **24 hours** before is the same time of the clock on the day before, also when the clocks change in between; **2 hours** before are two real hours.
- **Cancelled and restored**: a `cancelled` that is not out yet is taken back with the restore, and the guest hears nothing of either. Once it is out `confirmed` follows, each time. Cancelled again before that `confirmed` is out, the guest knows already and gets nothing more.
- A request that waits for its answer (`requested`, `expired`) cannot be cancelled by the staff, only declined: that is `declined`.
- Each message is sent once. When the worker stands still, an answer is sent later as long as it is right and the visit has not begun; a reminder is dropped half an hour after its moment. When a worker dies between taking a message and sending it, that message is lost: rather none than two.
- Right before it is sent the reservation is read again, and a message that is not true any more is dropped.
- A message is tried again when the push service asks for it (429, or 503 with `Retry-After`), and when there was no connection to it at all (after 1, 5, 15 and 60 minutes): five attempts in all, and not past the time at which the message is right. After every other failure (500, 502, 503 without `Retry-After`, no answer) it is not: the push service may have taken it.
- An administrator who changes the state with Shopware's own route instead of the book sends no message. A reminder still looks at the new state.

#### Push services and limits

Only these, over https on port 443, other endpoints are refused:

| Browser | Host |
| --- | --- |
| Chrome, Edge on Android, Opera, Samsung Internet | `fcm.googleapis.com` |
| Firefox | `updates.push.services.mozilla.com` |
| Safari, on the iPhone only for a page on the home screen | `*.push.apple.com` |
| Edge on Windows | `*.notify.windows.com` |

An unbranded Chromium, like the one of Playwright, subscribes at a test host of Google (`jmt17.google.com`) and is refused; test with Chrome or Firefox.

The plugin follows no redirect, connects to no internal address, waits 10 seconds at most and reads no answer but its status. The server has to reach these hosts directly: a proxy (`https_proxy`) with an internal address counts as an internal address and is refused. No address of a device is logged. When a message is not accepted the log has the host, the status and the sales channel: as an error when the push service refuses it for good (400, 401, 403, 413), because then no message reaches this device until somebody looks into it, else as a warning.

Every message has the same length, 1126 bytes, so nobody on the way can tell one kind from another. The push services take more: 4096 bytes (Google, Apple) and 5000 (Microsoft). Mozilla takes less for Firefox on Android, which it reaches through Google: [2744 bytes](https://mozilla-services.github.io/autopush-rs/http.html), and answers 413 above its limit.

The push service replaces an answer that waits for a phone that is off by the one that reaches it last. With two or more workers an older answer that is slow on its way can overtake a newer one, and the phone then gets only the older. `sentAt` tells the service worker which one is newer when it has both. One worker sends one after the other.

Five devices per reservation; a sixth one replaces the one whose subscription is the oldest. To send the same subscription again does not make it newer, another language or other keys do. One client can add 10 devices in 10 minutes (`shopbite_reservation_push`), and every call counts for `shopbite_reservation_ask`, see [Limits](#limits).

#### The key

Each restaurant signs its messages with a key pair (VAPID, RFC 8292). The plugin derives it from `APP_SECRET` and the id of the sales channel, so there is nothing to set up, and the private key is stored nowhere: not in the database, so in no Admin API, export or backup.

The public key is public, so somebody can try secrets against it offline, as with the code of a reservation: a short `APP_SECRET` somebody made up can be found that way, the random one of Shopware's installer (`bin/console system:generate-app-secret`) cannot. A copy of the shop with the same `APP_SECRET`, e.g. for staging, has the same key.

A new `APP_SECRET` makes a new key. Older subscriptions are useless then: nothing is sent to them, they count as not subscribed and are deleted with their first message. The codes of the reservations become invalid at the same moment, so guests without an account have lost the page of their table anyway.

#### What is stored, and for how long

For each device and reservation: the address at the push service, the two public keys of the subscription, the language, and which message was sent when. It is deleted when the guest switches it off, when the push service says that the device is gone, when the visit is over (of a cancelled table too, because the staff can restore it; of a declined one a quarter of an hour after the message), when the restaurant switches the messages or the reservations off, and with the reservation. When a customer deletes the account the table stays, and so do its messages.

The **privacy policy** of a shop that switches it on has to say: that a guest can have messages on the device and ends them on the page of the table or in the browser; what is stored (above) and that it goes after the visit; that the messages go through the push service of the browser, Google, Mozilla, Apple or Microsoft, also outside the EU, which sees the address of the device, the time and that this shop sends, but not the content, which is encrypted; that the message itself has the day and the time of the table; and the legal basis, which is the consent the guest gives with the tap. This is no legal advice.

### Deletion

The scheduled task `shopbite.reservation.delete_old` deletes reservations once a day: `deleteAfterDays` days after the planned end of the visit, a cancelled or declined one that many days after that, and an expired one that many days after its hold time, if that is earlier. It deletes the whole reservation, its tables and its state history. From that moment on no route shows it any more, also when the task has not run. The task needs Shopware's scheduled tasks and message workers (`bin/console scheduled-task:list` shows it, `scheduled-task:register` or setting `reservations` adds it when an update of the plugin did not), and runs with `reservations: off` too. **Nothing is deleted while the plugin is deactivated, or after an uninstall that keeps the user data**: guest data then stays in the database until the plugin is active again or uninstalled without *keep user data*. Backups of the database are outside its reach.

Uninstalling without *keep user data* removes all tables, reservations and their state machine.

## Minimum order value

A minimum order value or a free delivery limit is a rule on the shipping method, with Shopware's condition **Subtotal of goods (excl. discounts/fees)** (German *Zwischensumme der Warenpositionen (ohne Rabatte/Zuschläge)*, `cartGoodsPrice`). Shopware adds up a dish line item and its children, so a dish with an extra or a removed ingredient would count twice. With the plugin every dish counts once:

| Condition | A dish line item counts as |
| --- | --- |
| Subtotal of goods, `cartGoodsPrice` | its full price, extras included |
| Number of distinct products, `cartGoodsCount` | 1, whatever its extras and its quantity |
| Total product quantity (units), `cartLineItemGoodsTotal` | its quantity, extras not counted |

A filter on these conditions (e.g. a category) looks at the product of the dish: when it matches, the dish counts with its full price. A filter that only an extra matches does not count the dish, as for vouchers. Conditions about a product in the cart (product, category, property, manufacturer, tag) are Shopware's own and find the dish and its extras.

Vouchers do not lower the subtotal of goods. Use **Cart sum of items (excl. shipping)** (`cartPositionPrice`) for a limit on what remains after vouchers; it counts dishes correctly without the plugin, too.

## Allergens and additives

Install and update create the property groups **Allergene** (the 14 allergens of the EU food information regulation, cereals and nuts by name, codes A-R) and **Zusatzstoffe** (additives that German menus have to mark, codes 1-12). The code of each option is stored in its custom field `shopbite_code`, the product custom field `shopbite_allergens_checked` marks a dish whose lists are complete. A group of the same name that already exists is adopted: matching options keep their id and only get code and position, nothing is duplicated. The groups stay on uninstall because dishes reference them. The catalogue (`src/FoodLabel/FoodLabelCatalogue.php`) is the same as in the backoffice, where the restaurant ticks them per dish.

## Passkeys for the backoffice

People log in to the backoffice with fingerprint or Face ID instead of a password (WebAuthn, `web-auth/webauthn-lib`). The plugin stores the passkeys (table `shopbite_passkey`, linked to the Shopware user) and adds the OAuth grant `shopbite_passkey` to `/api/oauth/token`, which answers like a password login. Routes for the logged-in user: `GET /api/_action/shopbite/passkey`, `POST …/register-options`, `POST …/register`, `DELETE …/{id}`; open: `POST …/login-options`.

Switch it on in the plugin configuration (card "Backoffice passkeys"): **relying party id** = host of the backoffice (e.g. `backoffice.mein-restaurant.de`), **origins** = its URL(s). Without both, the grant and the routes are off. Passkeys only work on that host; a deactivated user cannot log in with a passkey either.

Registering a passkey (`register-options`, `register`) needs an access token with the scope `user-verified`, i.e. a fresh password login (`grant_type=password` with `scope=write user-verified`), as Shopware asks before changes to the own user. Tokens from the passkey grant never carry that scope. A user's passkeys are removed when their password changes or they are deactivated (Administration, Admin API, password recovery, `shopbite:staff:update`). Each login or registration challenge is used once, also under concurrent requests; with several Shopware hosts this needs a shared lock store (`LOCK_DSN`, e.g. Redis).

```bash
bin/console shopbite:staff:passkeys counter                     # list
bin/console shopbite:staff:passkeys counter --revoke=<passkeyId> # remove one
bin/console shopbite:staff:passkeys counter --revoke-all
```

## "Jetzt drucken"

Order custom fields `shopbite_print_requested_at` and `shopbite_printed_at` (set `shopbite_order_set`): the backoffice sets the first, the [order printer](https://github.com/shopbite-de/order-printer) prints the receipt again and sets the second after every print.

## Requirements

- Shopware 6.7.3.1 or a later 6.7 release
- PHP 8.4 or higher

## License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.
