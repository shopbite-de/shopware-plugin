# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

Shopware 6.7 plugin (`ShopBite\ShopBitePlugin`, PHP 8.4) that adds the food-delivery domain to Shopware and exposes it through custom Store API routes. Its only consumer is the headless Nuxt storefront in `../storefront/`; there is no Twig storefront code here. Part of the ShopBite monorepo — see the root `../CLAUDE.md` for how the services fit together.

## Commands

```bash
composer install
make test            # PHPUnit (tests/ — pure unit tests, no DB or kernel boot)
make test-administration # node --test (tests/Administration/, Node 22.15+, no npm install)
make cs-fix          # php-cs-fixer, PSR-12 + strict_types + alpha-sorted imports
make cs-check        # dry-run with diff (what CI runs)
make psalm           # Psalm level 3, findUnusedCode=true, with baseline
make psalm-baseline  # regenerate psalm-baseline.xml (only for known unavoidable issues)
make check           # cs-check + psalm + both tests — run before committing
```

Single test file or method:

```bash
vendor/bin/phpunit tests/Unit/Core/Content/Holiday/SalesChannel/HolidayRouteTest.php
vendor/bin/phpunit --filter testLoad
```

CI (`.github/workflows/ci.yml`) runs `make cs-check`, `make psalm`, `make test`, `make test-administration` against Shopware 6.7.5.1 and 6.7.17.1 on PHP 8.4. Keep code compatible with both. Each job resolves all dependencies anew for its Shopware version, so dev-tool constraints in `composer.json` must leave room for versions that accept the Symfony of 6.7.5.1 (newer php-cs-fixer releases require Symfony 7.4).

Psalm 7 also runs on a PHP 8.5 host (Psalm 6 reported a bogus `InvalidAttribute` for every `#[\Override]` there). Without a local PHP, run the checks in the dev container:

```bash
docker compose exec -w /var/www/html/custom/static-plugins/ShopBitePlugin web php vendor/bin/psalm --no-cache
```

### Local Shopware for manual testing

`compose.yaml` builds a full Shopware dev stack (`web` on http://localhost:8000, MariaDB on 33061, OpenSearch, Mailpit) and mounts this repo at `custom/static-plugins/ShopBitePlugin` inside the container.

```bash
docker compose up -d
make init            # system:install + composer require the plugin + plugin:install --activate
make activate-plugin # reinstall/reactivate after changing migrations or custom fields
```

The plugin name for `bin/console plugin:*` commands is `ShopBitePlugin`.

## Dependency updates (Renovate)

`renovate.json`, checked with `npx --package renovate -- renovate-config-validator --strict`:

- `constraints.php` is the PHP that Renovate runs `composer update` with, equal to `php-version` in `.github/workflows/ci.yml`. Raise both together. Without it Renovate takes the newest PHP that `^8.4` allows, and once the locked `shopware/core` does not support that PHP, every lock file update fails ("your php version (8.6.1) does not satisfy that requirement"). Renovate must not raise it itself, so a rule disables that.
- The ranges in `require` are the compatibility promise: with `in-range-only` Renovate changes only `composer.lock` and never proposes a version outside them, so raise or widen them by hand. The exception is a security fix that exists only outside the range. `require-dev` is not bumped either, because CI needs older dev tools for Shopware 6.7.5.1 (see Commands).
- `shopware/core` gets no update PR and no security alert: Renovate cannot read its four-part versions. It moves only with the weekly `lockFileMaintenance`, like all transitive packages.
- Renovate checks the release age of direct dependencies only; what Composer resolves itself can be younger than three days. Maintenance PRs therefore open as drafts.
- CI resolves all dependencies anew and never installs `composer.lock`, so green checks say nothing about a lock file change: run `composer install && make check` on the branch.

## Architecture

### Feature-module layout

`src/` is organised by domain feature, not by Shopware layer. Each feature that has a Store API route follows the same shape (BusinessHour, Holiday, MultiChannelGroup, Config; Wishlist bundles several actions in one route):

```
src/<Feature>/
├── <Feature>Definition.php          # DAL EntityDefinition (ENTITY_NAME = 'shopbite_<feature>')
├── <Feature>Entity.php
├── <Feature>Collection.php
└── SalesChannel/
    ├── Abstract<Feature>Route.php   # abstract readonly, getDecorated() + load()
    ├── <Feature>Route.php           # final readonly, #[Route] attributes, throws DecorationPatternException
    ├── <Feature>RouteResponse.php   # extends StoreApiResponse<Struct>
    └── <Feature>Struct.php          # final Struct with public readonly props — this is the JSON shape
```

Routes are Shopware's standard abstract/concrete decoration pattern. All are scoped `_routeScope: ['store-api']` under `/store-api/shopbite/...` and filter by `$context->getSalesChannelId()`, so every entity that is per-shop carries a `sales_channel_id` FK.

### Registration checklist for a new feature

Nothing is autowired. Adding an entity or route touches all of these:

1. `src/Migration/Migration<timestamp>Create...Table.php` — raw SQL, `BINARY(16)` ids, `DATETIME(3)` timestamps, `fk.<table>.<column>` constraint naming. Removals go into `update()` too: installing and updating a plugin never runs `updateDestructive()`.
2. `src/Resources/config/services.xml` — tag the definition with `shopware.entity.definition`, the route with `controller.service_arguments`, inject `<entity_name>.repository`.
3. `src/Resources/config/routes.xml` — add an `<import resource="../../<Feature>/**/*Route.php" type="attribute"/>` line; routes in an unlisted directory are silently not registered.
4. `src/Extension/SalesChannel/SalesChannelExtension.php` — if the sales channel should expose the association (`shopbiteBusinessHours`, `shopbiteHolidays`).
5. `src/Resources/Schema/StoreApi/shopbite.json` — OpenAPI schema for the Store API docs; keep it in sync with the Struct.
6. Admin module under `src/Resources/app/administration/src/module/shopbite-<feature>/` and an import in `main.js` (see below).
7. A `tests/Unit/.../<Feature>RouteTest.php`.

### Wishlist (`src/Wishlist/`)

Entity `shopbite_wishlist_item` (customer, sales channel, product + version, denormalised `product_number`, JSON `configuration` `{"without": [...], "extras": [...]}`), because the core wishlist only stores product ids. `WishlistRoute` has four `_loginRequired` Store API actions, all scoped to the logged-in customer and the current sales channel:

- `POST /store-api/shopbite/wishlist` → `{"elements": Item[]}`, newest first
- `POST /store-api/shopbite/wishlist/add` (`productId`, `without?`, `extras?`) → Item; returns the existing entry when product and normalised configuration match
- `DELETE /store-api/shopbite/wishlist/{id}` → 204, 404 for foreign/unknown ids
- `POST /store-api/shopbite/wishlist/merge` (`items[]`, max 100 processed) → full list; invalid items and unknown products are skipped

`WishlistConfiguration` normalises `without`/`extras` (trim, drop empty, unique, sort) and is the only place that compares configurations. Products are loaded through `sales_channel.product.repository`, so inactive or invisible products count as unknown. Errors are `WishlistException` (`SHOPBITE__WISHLIST_*`).

### Main variant (`src/Product/`)

`MainVariantProductDetailRoute` decorates Shopware's `ProductDetailRoute` and adds the extension `shopbiteMainVariant` (`{"id": <variant id>|null}`) to the product of `/store-api/product/{id}` when it is a variant or a parent with variants; no extension otherwise. `ProductExtension` declares it as a runtime field of `product`: the Store API silently drops an entity extension that is not an `ApiAware` field, which unit tests do not show. The id comes from the parent's `variantListingConfig`, which variants inherit in the DAL. A configuration written on the variant itself stops the inheritance (even null: Shopware stores `{"displayParent":null}`), and the entity does not show whose it is. So when the configuration of a variant names no main variant, the parent's is read from `product.repository`, one more query (also when it was inherited from a parent without a main variant); a dish without any configuration, or whose configuration names one, costs none. Not supported: a variant whose own configuration names a main variant (only API clients write that). Asked for such a variant, Shopware usually answers with the variant it names, and the id then comes from the configuration of that answered variant: normally the inherited one, so the parent's main variant, or null when the parent names none. The own id is reported only when the variant carrying it is itself the product of the answer: it names itself, it is the variant Shopware picks for the parent, or Shopware 6.7.5.1 ignores the named variant because `displayParent` is true. When it is not the product of the answer, one `searchIds` checks that it is a variant of the same parent, active, visible in the sales channel (`VISIBILITY_LINK`) and not hidden as sold out, the conditions of the core route; otherwise the id is `null`. A decorator, not a `product.loaded` subscriber, so listings cost nothing. No cache tag of its own: the core route tags the answer with the parent, which Shopware invalidates on writes to the parent or a variant (collected, applied by the scheduled task `shopware.invalidate_cache` every five minutes; Shopware caches this route only with the feature flag `CACHE_REWORK`). A request with `includes.product` must list `shopbiteMainVariant`.

**Currently in progress:** `src/Voucher/` (Voucher + Redemption definitions) and its migration exist but are not yet registered in `services.xml` or wired to a route or admin module.

### Checkout extensions (`src/Checkout/Cart/`)

- `ContainerLineItemFactory` — registers a `container` line item type (`shopware.cart.line_item.factory`). The storefront posts a parent line item with `children` (product line items) to model a dish with extras/toppings as one cart item. The factory takes only the structure from the request: product children (Uuid `referencedId`, int quantity, at most 30, each counted as often as the dish), quantity, an explicit `payload.without` (≤ 20 names ≤ 100 chars) and the label, cleaned (`DishText::clean()`: Cc/Cf characters and line separators) and capped, as a hint only (the storefront writes left-out ingredients as `-<ingredient>` into it). A label-only update drops a stored `without`, so the new label counts. The dish's `referencedId` is its product (first child).
- `Dish/DishLineItemCollector` — collector at priority 4900, right after Shopware's product collector (5000), which labels the children. The main products come from that collector's data or, when it did not load them in this calculation (updates of an already calculated cart, recalculation), from `sales_channel.product.repository` with `properties.group`. Ingredients to leave out: `payload.without`, or without that key (storefront request, carts stored before) `DishText::withoutFromLabel()`, which cuts off product name and extras and matches only the product's "Hauptzutaten" option names as a whole (names may contain " - "). Sets the label `<product> +<extra> ... -<ingredient> ...` (the format `../order-printer` prints) and replaces the payload with `productNumber` and `without`. A dish gets **no** `shopbite_receipt_print_type` (also none from the request), so the printer prints its label as before. Removes dishes whose product child is gone (sold out or deleted, Shopware's message names the product); a dish whose extra is gone stays, with a label without it.
- `Dish/DishQuantityProcessor` — decorates Shopware's `ProductCartProcessor`, whose collector checks stock, minimum/maximum purchase and purchase steps of every child on its own and throws for a child that is not stackable (children are not; HTTP 400). The children are stackable only while it runs, so stored carts work and nothing changes in the API or the order. Then dish and children get one quantity that all limits allow, chosen as Shopware does for one product: the highest up to the wanted one, else the lowest above it (a minimum purchase of an extra raises the dish). The product counts first: an extra that fits no quantity of the dish is taken out like a sold out one. Messages are Shopware's own per product (`product-stock-reached`, `min-order-quantity`, `purchase-steps-quantity`, `product-out-of-stock`), which the storefront maps; when only the limits of several children together lead to the quantity, `purchase-steps-quantity` names it for the product. Changed children are marked modified so that a graduated price is read again. Skipped with Shopware's `skipProductStockValidation` (edited orders). A message about the quantity of a part that is taken out is taken back, unless another line item has it too. Several line items with the same product are each lowered on their own, never for their sum. The sum is checked by Shopware's `ProductLineItemValidator`, for children as for plain lines: above the stock it blocks the order with `product-stock-reached` of level error on every calculation until the guest lowers a quantity.
- `Dish/DishMergeSubscriber` — a sold out extra leaves its dish with a message, but the line item keeps its id. Adding the same configuration again only raises the quantity of that line item, so the subscriber (`BeforeLineItemAddedEvent`) puts the missing extra back: the calculation keeps it or takes it out with a new message. A merge above `MAX_CHILDREN` is a 400 like a dish with too many children.
- `ReceiptPrintTypeProcessor` — collector + processor at priority 4500 (runs before Shopware's product processor). It loads products for cart line items and copies the `shopbite_receipt_print_type` custom field into the line item payload, so it survives into the order for `../order-printer/`.
- `Ordering/OrderingWindowValidator` — cart validator (`shopware.cart.validator`) that adds the blocking, non-persistent `OrderingClosedError` (id = message key `shopbite-ordering-paused|holiday|closed`) for Store API carts with line items: ordering paused (`RestaurantSettings` `orderingOpen`: switched off or timed pause), or `OrderingWindow` says closed. `OrderingWindow` mirrors the storefront's delivery time selection (`useDeliveryTime`/`useBusinessHours`): holiday = today's date (shop time zone) within a holiday's start/end dates; otherwise open while an interval of today ends at or after now + the lead time (delivery time) of the selected shipping method (`ShippingMethodLeadTimes::leadTimeMinutes()`, default 30) − 5 minutes grace, so orders before opening for later today pass. Intervals with closing <= opening run past midnight (the storefront does not support them). Time zone: the sales channel's `businessTimeZone` (6.7.13+, read via `getVars()` for 6.7.5), else Europe/Berlin. Admin API sources and the admin order proxy (`allowProductPriceOverwrites` permission) are not checked. An order attempt fails with `CHECKOUT__CART_INVALID` naming the key (HTTP 400, see `RefusedOrderPersister`); the cart's `errors` carry it too.
- `Order/RefusedOrderPersister` — decorates Shopware's `OrderPersister`, the only place that throws `CartException::invalidCart()` (HTTP 500, logged as critical) and knows the calculated cart's errors. When every blocking error is the plugin's own (`OrderingClosedError`; add a new blocking error of the plugin there), it throws `OrderRefusedException` instead: same code, detail and parameters, HTTP 400, logged as notice (`#[WithLogLevel]`). A foreign blocking error, alone or next to an own one, keeps Shopware's exception. Keep the 400: storefront 3.1 takes any other status of the order request for an unanswered order ("status unknown").
- `Promotion/`: discounts count configured dishes. Two reasons why Shopware leaves them out: containers are priced (processor priority 3800) after the promotions (4900), and `CartScopeDiscountPackager` takes only products. `DishPromotionProcessor` decorates `PromotionProcessor`: while promotions are calculated, one line item per configured dish stands in for it (the main product's payload, the container's id and quantity, the full price with extras, tax rules in proportion because a container's own rules each claim 100 %); it is removed again before Shopware adds the real container. So for discounts on the cart the conditions of a promotion see each dish once and never an extra; conditions on a price see the price with extras. Discounts on the shipping costs are left to Shopware: `PromotionDeliveryProcessor` (-5100) runs on the final cart, where conditions see the containers and their extras (conditions on the goods see each dish once, see `Rule/`). `DishCartScopeDiscountPackager` lets discounts of the scope cart in percent and by an amount take the stand-ins (type `container` without children), usage limits ("cheapest item") included; to restrictions they are products, in the packager and, through `DishPackageRules`, in Shopware's second check on single units. Left out on purpose: fixed prices (total and per item; they would give the extras away), sets and set groups. An order stored before this keeps its discount when the Administration recalculates it (pinned promotion whose `composition` names no configured dish). Tests in `tests/Unit/Checkout/Cart/Promotion/` run Shopware's real promotion services with and without the decorators; keep the order of the processors there equal to Shopware's.
- `Rule/`: conditions that add goods up (`cartGoodsPrice`, `cartGoodsCount`, `cartLineItemGoodsTotal`) count a configured dish once. Shopware sums `filterGoodsFlat()`, which returns the container and its children, all `good`; two dishes with the same extra even failed with `CHECKOUT__CART_LINE_ITEM_NOT_STACKABLE` (HTTP 400), because the child ids of extras are product ids and the flat list is merged by id. `DishGoodsRuleSubscriber` (`rule.loaded`, after Shopware unserialized the payload) puts `DishGoodsRule` around these conditions; it shows them the cart with one item per dish (`Dish/DishStandIn`, shared with `DishPromotionProcessor`; a container without its product counts as itself). Filters therefore see the product of the dish, never an extra. Do not change `good` instead: without it on the container or on the children, the `LineItem*Rule` conditions, which walk the same list, or filters lose the dish or its extras, and it is stored in the order. Do not replace the rule services either: the class would be stored in `rule.payload`, where a container of the old version writes the old class back after `plugin:update`. The other flat sums are right (`cartWeight`, `cartTotalPurchasePrice`: a container has neither weight nor purchase price) and so is `cartPositionPrice` (after vouchers).
- `Delivery/MinuteAwareDeliveryBuilder` — decorates Shopware's `DeliveryBuilder` to add a `minute` delivery time unit. Core's `DeliveryDate::createFromDeliveryTime` is a static `match` that throws on unknown units, so the decorator swaps minute-based delivery times (shipping method + line items) for the next full hour during the core call and restores the originals afterwards (line items, and the shipping method on the built deliveries). Lead times rely on it, since they are minute delivery times. The matching admin side is `Resources/app/administration/src/override/sw-settings-delivery-time-detail/`, which adds the unit to the select and its snippets.

### Custom fields (`src/Service/CustomFieldsInstaller.php`)

Custom field sets are defined as constant arrays with **hard-coded UUIDs** and upserted on install/update; relations to `product`/`category` are added on activate. New custom fields must get a fixed UUID (so reinstalls are idempotent) and a public constant if PHP code reads them. Plugin config (`Resources/config/config.xml`) is read via `SystemConfigService` with keys `ShopBitePlugin.config.<name>` and exposed through `ShopBiteConfigRoute`.

### Order printer ACL role (`src/Service/OrderPrinterRoleInstaller.php`)

Creates/updates the `acl_role` `order-printer` (looked up by name) on install and update, and deletes it on uninstall without `keepUserData()`. `PRIVILEGES` must stay sorted and match exactly what `../order-printer/src/Infra/Shopware/Api/` requests: every association or filter path in a search needs `<entity>:read` (`AclCriteriaValidator`). If you change it, update the tables in the README, `../order-printer/docs/dokploy-deployment.md` and the docs on shopbite.de.

### Backoffice staff (`src/Service/StaffRoleInstaller.php`, `src/Staff/`)

Two ACL roles with **fixed ids** (`ShopBite Management`, `ShopBite Personal`) for the ShopBite backoffice (`../backoffice/`), created/updated on install and update, deleted on uninstall without `keepUserData()`. The backoffice logs in with the person's own user, so these privileges are its whole permission model; it derives what to show from them (`../backoffice/server/utils/profile.ts`, Management = `product:update`). When the backoffice requests a new entity or association, add the privilege here and in `../backoffice/docs/notes/*-privileges.json`; keep both lists sorted.

`StaffDirectory` holds the account logic behind `shopbite:staff:create|update|list` (Symfony commands in `src/Staff/Command/`, registered with the `console.command` tag). Branch binding is the user custom field `shopbite_sales_channel_ids` (set `shopbite_user_set` in `CustomFieldsInstaller`); staff without a branch are refused, management without one sees all. `BranchBinding` reads the field for the Admin API user of a request (null = not restricted: admins, integrations, other sources, field missing or empty; set but unreadable = `[]`, no branch). `Order/OrderFamily` lists the order entities with the path to the order's sales channel and their parent foreign key. For bound users: `SettingsRoute` answers 403 for other channels and filters the list; `OrderBranchFilterSubscriber` (`EntitySearchedEvent`, `BeforeEntityAggregationEvent`, not in system scope) filters root searches on the order family and refuses (403 `SHOPBITE__BRANCH_ACCESS_DENIED`) criteria in which `OrderPathGuard` finds a path into the order family from another entity (paths normalised like `EntityDefinitionQueryHelper`: `extensions` segments dropped, leading entity name stripped) (associations are read without events, so they cannot be filtered); `OrderBranchWriteSubscriber` (`EntityWriteEvent`) resolves every order-family write command to its order's sales channel (`OrderSalesChannelResolver`, plain DBAL; rows inserted in the same write are resolved from its commands); `OrderBranchRouteSubscriber` (`kernel.controller` at `KERNEL_CONTROLLER_EVENT_SCOPE_VALIDATE_POST`, after the context is resolved at -10) checks the order, delivery, transaction or document named in `/api/` route parameters (state transitions run in system scope). The backoffice cannot create users itself (needs a `user-verified` token), that is why this lives in the CLI.

### Restaurant settings (`src/Settings/`)

`SettingsRoute` (Admin API, `GET/PATCH /api/_action/shopbite/settings/{salesChannelId}`) reads and writes what a restaurant changes during service: `orderingOpen` and `orderingPausedUntil` (see Pausing below) and the lead times of the channel's shipping methods (read `shippingMethods: [{id, name, fulfillment, leadTimeMinutes, leadTimeMinutesSet, editable}]`, `editable` = the user may change it, PATCH `leadTimes: {<shippingMethodId>: minutes}` assigns a minute delivery time, see Delivery and pickup below). Guarded by `_acl` with the plugin's own privileges `shopbite_settings:read|update`, which both staff roles carry instead of `system_config:*` (that would allow writing the whole system configuration, passkey settings included). `RestaurantSettings::changesFrom()` accepts only `orderingOpen`, `orderingPausedUntil` and `leadTimes`; add new everyday settings there. Lead times of methods not assigned to the channel are a 400; a bound user gets 403 unless every channel of the method is one of their branches (the delivery time belongs to the method and applies to all its channels). The PATCH writes the lead times in one DBAL transaction and the ordering settings after its commit: `SystemConfigService` clears its cache during the write, so inside a transaction a concurrent read caches the old value again and it stays. Never write system config inside `transactional()`. `GET /api/_action/shopbite/settings` returns all sales channels at once. The read also carries `menuCategoryId` (plugin config `menuCategoryId`, per sales channel, else the channel's navigation category, `RestaurantSettings::menuCategoryId()`), which `/store-api/shopbite/config` returns too, so storefront and backoffice use the same menu root (plugin#35); it is set only in the plugin configuration.

Pausing: `RestaurantSettings::read()` is the only place that decides whether ordering is open (switch `isCheckoutEnabled` on, unset counts as on, and no `orderingPausedUntil` in the future); `OrderingWindowValidator`, `ShopBiteConfigRoute` (`isCheckoutEnabled` there is this effective value) and `SettingsRoute` all use it, never the switch alone. A timed pause just stops counting at its end (injected clock, no write, no scheduled task). Its time is stored as `ShopBitePlugin.ordering.pausedUntil`, outside `ShopBitePlugin.config.`, because the administration's configuration page loads and saves everything below that prefix and would write back an ended pause, and per sales channel only (a global value set through the Admin API would be inherited and is not cleared by reopening); hence `ShopBitePlugin::uninstall()` deletes it itself. Invariant: the route stores a time only while the switch is on (409 otherwise), every write of the switch removes the time, and a time together with `orderingOpen` is a 400, so no request reopens a pause without an end or leaves a shop closed after reopening.

### Delivery and pickup (`src/Fulfillment/`)

Fulfillment is the shipping method custom field `shopbite_fulfillment` (`delivery`|`pickup`, set `shopbite_shipping_method_set`); the lead time is the method's Shopware delivery time (`shipping_method.deliveryTime`, Admin: Versandarten → Lieferzeit). `ShippingMethodFulfillment` is the only place that interprets them: lead time = the delivery time's `max` in minutes (unit `minute` from this plugin, hour ×60, day ×1440, week/month/year accordingly), clamped to 1..1440; no delivery time or an unknown unit = 30, `leadTimeMinutesSet` false; without a valid fulfillment a method is `delivery`. No name guessing and no global fallback at runtime (the former setting `defaultDeliveryTime`, `deliveryTime`/`deliveryMinutes` in the APIs and the unreleased custom field `shopbite_lead_time_minutes` are gone). The delivery time must be loaded: lists add the `deliveryTime` association; `OrderingWindowValidator` takes the method of the cart's delivery (loaded with its delivery time), else `ShippingMethodLeadTimes::leadTimeMinutes()` loads it by `deliveryTimeId` for the sales channel context's method, which comes without associations. `ShippingMethodLeadTimes` lists the active methods of a channel for `/store-api/shopbite/config` (`shippingMethods: [{id, fulfillment, leadTimeMinutes}]`) and the settings route, and writes lead times in a system context (staff need no `shipping_method:update`): for X minutes it assigns an existing delivery time with unit minute and min = max = X (oldest first) or creates one named "X Minuten" (German locales) / "X minutes" (all other languages); it never updates a delivery time, since other methods or products may share it. Migrations: `Migration1795564800ShippingMethodFulfillment` fills an empty or invalid fulfillment from the names (`/abhol|pickup|selbst/i`) into every translation; `Migration1795651200ShippingMethodDeliveryTime` creates `shopbite_shipping_method_delivery_time` and gives every method that is assigned to a sales channel and has no minute delivery time one from the removed custom field's value (if a translation holds one) or the former `defaultDeliveryTime` (explicit channel values of the method's channels when they agree, else global, else 30; fresh install: Standard/Express get "30 Minuten"), then deletes the custom field, strips its key from the translations and deletes the old setting; both are idempotent. `MinuteDeliveryTimes` (plain DBAL) is shared by migration, settings write and lifecycle: locales, oldest exact minute delivery times, create, and the table that remembers each moved method's previous delivery time. Core throws for the unit minute without the plugin, so the migration only plans the conversion (table rows, no method change) while the plugin is inactive (`plugin.active`; install runs migrations before activate) and `activate()` assigns the planned or remembered minute delivery times to methods still on their previous one. `ShopBitePlugin::deactivate()` first stores each moved method's current minute delivery time (also one set in the Admin), then restores the previous one (two statements), and throws `MinuteDeliveryTimesException` (nothing changed, Shopware re-activates) while another shipping method without a remembered one or a product still uses minutes. Uninstall: Shopware deactivates, then calls `removeMigrations()` (without keepUserData) before `uninstall()`, so the plugin overrides `removeMigrations()` to run the same check first; `uninstall()` checks again (keepUserData) and drops the table without keepUserData. The storefront caches the config route 60 s; the backoffice purges it after settings saves.

### Allergens and additives (`src/FoodLabel/`, `src/Service/FoodLabelInstaller.php`)

`FoodLabelCatalogue` is the fixed list (key → code, name) of the 14 LMIV allergens (cereals and nuts by name) and the 12 additives, identical to `../backoffice/shared/utils/labels.ts` — change both together. `FoodLabelInstaller` upserts the property groups `Allergene` and `Zusatzstoffe` on install/update: found by fixed id, else adopted by name (the backoffice may have created them first), options matched by name keep their id and only get `position` and the custom field `shopbite_code`. Never removed on uninstall (products reference the options). Product custom field `shopbite_allergens_checked` = the dish's lists are complete; the storefront must not show "no allergens" without it.

### Passkeys (`src/Passkey/`)

WebAuthn login for the backoffice. `PasskeyService` builds creation/request options (user verification and resident key required, attestation `none`, ES256/RS256), keeps them for five minutes in `cache.object` (one-time) and verifies with `web-auth/webauthn-lib` 5 (`CeremonyStepManagerFactory::setAllowedOrigins()` from the plugin config `passkeyRpId`/`passkeyOrigins`). The verified `CredentialRecord` is stored as JSON in `shopbite_passkey` (plain DBAL in `PasskeyStore`, deliberately no DAL entity so the generic Admin API does not expose it); the user handle is the Shopware user id. `PasskeyGrant` (`grant_type=shopbite_passkey`, parameter `credential`) is enabled by `PasskeyGrantSubscriber` on kernel.request priority 127, right after Shopware's `ApiAuthenticationListener::setupOAuth()` (128). It calls `finalizeScopes()` with `'password'`: Shopware's `ScopeRepository` grants `write` only to the password grant, any other grant type would get read-only tokens. `PasskeyRoute` (Admin API, own passkeys only, `login-options` with `auth_required: false`). `PasskeyRoute` `register-options`/`register` require the token scope `user-verified` (`PlatformRequest::ATTRIBUTE_OAUTH_SCOPES`, else `ApiException::invalidScopeAccessToken`); `PasskeyGrant::finalizeScopesForPasskey()` drops that scope from passkey tokens. `PasskeyService::take()` locks only challenges that exist in the cache (login challenges must be 32 bytes) and re-checks inside a `lock.factory` lock while reading and deleting, so a challenge is used once even under concurrent requests; a challenge another request holds or a failing lock store counts as gone (uniform "Passkey login failed"). The lock is only shared across hosts if Shopware's lock store is (e.g. Redis via `LOCK_DSN`); the default `flock` store covers one host. `PasskeyRevocationSubscriber` (`user.written`) deletes a user's passkeys on an update that writes `password` or sets `active` to false. `shopbite:staff:passkeys <username> [--revoke=<id>|--revoke-all]` lists or removes passkeys. Shopware runs as FrankenPHP worker: after changing plugin code in a running container, restart it.

### Receipt print request (`CustomFieldsInstaller`, set `shopbite_order_set`)

Order custom fields `shopbite_print_requested_at` (set by "Jetzt drucken" in the backoffice) and `shopbite_printed_at` (set by `../order-printer` after every print), both `datetime`, ISO UTC. The order printer reprints orders whose request is newer than the last print; nothing else in the plugin reads them.

### Administration (`src/Resources/app/administration/`)

Plain Shopware admin modules (`Shopware.Module.register`, list + detail pages, de-DE/en-GB snippets), all nested under the `shopbite.main.index` navigation parent. The compiled bundle in `src/Resources/public/administration/` **is committed**; after changing admin JS, rebuild it with Shopware's admin build (`make build-administration` / `make watch-admin` in `../shopware/`, or `bin/build-administration.sh` inside this repo's `web` container) and commit the output, with `GENERATE_SOURCEMAPS=true` for the source map.

Holidays are whole days: the form's datepickers are `dateType="date"` in UTC, `shopbite-holiday/holiday-days.js` turns the picked day into an instant on that day in the sales channel's time zone (noon UTC, as the backoffice writes it), and list and form show the days as `OrderingWindow` counts them, never in the user's profile time zone. Older rows carry any time of day; the order check still reads them by their date in the sales channel's time zone.

A holiday whose last day is before its first day would close nothing. The form refuses it, and `HolidayPeriodValidator` (`PreWriteValidationEvent`) refuses it for every DAL write: it merges all commands of a write per holiday with the stored row, so partial updates and `/_action/sync` are covered, and compares days as `OrderingWindow` does (error `SHOPBITE__HOLIDAY_ENDS_BEFORE_START`, pointer `.../end`). Rows stored in the wrong order before stay as they are and can be read, corrected and deleted.

The forms for opening hours and holidays share `src/mixin/entry-form.js`. The edit page saves the loaded entity itself (only the changed fields, one day or period of one sales channel); the create page writes one entry per selected sales channel (opening hours: and day). Rules it keeps:

- Save with `repository.sync()`, never `save()`: `save()` resolves when the connection is lost or the answer has no `errors` (an HTML 502), so nothing is stored and it looks like a success. `sync()` rejects then, sends one request and stores all rows or none. New entries keep their ids until the form is opened again, so a second try after a lost answer writes the same rows.
- `visit` counts the addresses the form was opened for (the router keeps the component between two entries). An answer for an earlier visit changes nothing on the page; only a failed save is still reported.
- `isLoading` disables Save until the entry, or on the create page the sales channels, are loaded.
- An address without an entry, or a failed load, leads to the list with a message.

Opening hours are text (`HH:MM`, `24:00` as closing time). Shopware's time picker shows `24:00` as `00:00` and reports `00:00` when it closes without a change, so the form keeps a stored `24:00` then (both mean the end of the day).

## Documentation (mandatory with every change)

The official user-facing docs on shopbite.de exist in German and English. **Every change here that affects them needs a docs update in both languages**; name it in your report when you cannot make it yourself:

- https://shopbite.de/docs/shopware — this plugin: installation, plugin configuration, business hours, holidays, checkout.
- https://shopbite.de/docs/receipt-printer — the order/receipt printer. Update it whenever a change here affects what the printer receives (e.g. the `shopbite_receipt_print_type` custom field, line item payload, container line items).

## Code conventions

- `declare(strict_types=1)`, `final readonly` classes wherever possible, `#[\Override]` on every overridden method (Psalm and cs-fixer enforce parts of this).
- PHP 8.4 idioms are used freely: `new Foo()->method()` without wrapping parentheses, typed class constants (`public const string`).
- Runtime type coercion uses `azjezz/psl` (`Psl\Type\bool()->coerce(...)`, `instance_of(...)`) instead of manual casts or assertions.
- Psalm 7 runs with `findUnusedCode=true` and graph-based dead-code detection: code only used by unused code counts as unused too. Entry points only reached via DI, routing, the migration collection or the serializer (routes, commands, subscribers, definitions, migrations, response structs) are marked `@psalm-api` in the class docblock, as the existing routes do; methods only reached that way get `@psalm-suppress PossiblyUnusedMethod`. Prefer these over growing `psalm-baseline.xml`.
- Repository types are documented as generics in docblocks (`EntityRepository<HolidayCollection>`) so Psalm can type `getEntities()`.

## Tests

Work test-first (red, green, refactor): for a bug, first write a test that reproduces it and fails on the current code, then fix it; for new behaviour, write the tests that describe it before the implementation. The test lands in the same commit as the change it covers. Changes with nothing to assert (content, copy, styling, dependency bumps) skip this; say so in the commit message.

`phpunit.xml` sets `KERNEL_CLASS` but nothing boots the kernel; all tests are isolated unit tests that mock `EntityRepository`, `SalesChannelContext`, and `EntitySearchResult` and assert on the `Criteria` passed to `search()`. Follow that style — no database fixtures. Tests use PHPUnit 12 attributes (`#[CoversClass]`) and run in random order. `tests/Administration/` drives administration components with Node's test runner, a stubbed `Shopware` global and no browser (`administration.mjs`, shared by the test files, has a stub of the Admin API whose `save` and `sync` fail like Shopware's).
