# PrestaShop storefront tracking baseline · DEC-5928

One order can produce multiple raw checkout events. Compare browser and server
deliveries separately, then reconcile by organization and order reference.
These December 2026 observations describe existing behavior. They do not
establish that a particular merchant runs any of the versions below.

## Where an action goes

The module paths below refer to 1.7.3. The external behavior is a source review
of [dialog-ecom at c2d4a843b6](https://github.com/askdialog/dialog-ecom/tree/c2d4a843b6/frontend)
and [the tracker at b6e10c5](https://github.com/askdialog/dialog-components/tree/b6e10c5/packages/tracker).
A module archive alone cannot pin the CDN assets, merchant GTM triggers or consent banner.

| Trigger | Destination and identity | Consent boundary |
| --- | --- | --- |
| Page load or combination change | `dialog-layer.js` queues `config` on `dialogLayer` with public API key, assistant settings and optional product, combination and Search options. The Dialog loader (`cdn.askdialog.com/assets/dialog.js`) bridges to `dialogDataLayer` and requests tracker initialization with source `gtm`. | The module queues no consent or commerce command. A `gtm` source alone cannot prove the merchant installed GTM. |
| Page views and Dialog events | The storefront tracker sends to `/storefront-events/collect` with `_dialog_visitor_id`, `_dialog_session_id`, window and page view IDs. First initialization decides the page view source. | The widget can report analytics consent from the CMP, an explicit declaration or persisted opt-in. The tracker needs a grant and readable identity. GTM can also report consent and relay GA4 actions if installed. |
| Add through the module helper | `askDialogAddToCart` posts product, combination, quantity and token to the shop cart URL, then emits `updateCart` on AJAX success. This is a cart UI notification. | No analytics call from that helper. A configured browser data layer observer can independently capture a GA4 add as PostHog `user_added_to_cart`. |
| Cart quantity update in PHP | `actionCartUpdateQuantityBefore` calls PostHog `user_added_to_cart` once per valid positive `up` with product, optional combination, increment and currency. It runs before final cart success. | Both PHP commerce hooks use the independent identity rules below. A removal has no corresponding negative add. |
| Confirmation render in PHP | `displayOrderConfirmation` sends PostHog `user_submitted_checkout` with `order_reference`, amount, currency and items. Each render can send again. It also exposes the reference and total to the browser. | PHP can run even when the widget never initializes. |
| Confirmation in the widget | `capturePrestashopOrderConfirmation` sends PostHog `user_submitted_checkout` with that reference, browser identity and available Search attribution. The widget uses localStorage and `eu.posthog.com`. | Runs after analytics opt-in. The last reference suppresses consecutive repeats when storage works. The widget's GA4 purchase observer skips this confirmation when it finds the reference. |
| Cart identity link | The widget posts `userId`, level and token to the module identity controller. The shop cookie holds `askdialog_visitor` and `askdialog_consent`. The current cart and later `actionCartSave` writes can link the visitor. | Levels `a` or `am` are checked for this link. The PHP PostHog hooks do not consult this link or the browser's consent decision. |

PHP posts to `eu.i.posthog.com`. It reads `distinct_id` and optional
`$sesid[1]` from the legacy `ph_<project>_posthog` cookie. Fallback order is
customer, cart, PHP session, then a generated anonymous ID. A localStorage
entry cannot supply this cookie. Missing cookie data can split one journey
across distinct IDs. Neither the browser's opt-out nor the absence of a cookie
proves that a PHP send was suppressed. Merchant-specific filtering is unknown.

## Revisions compared

The rows marked **archive** match the published or rollback ZIP byte-for-byte
for the three PHP files and the local JS used in this replay. **Source** rows
are Git snapshots only. No live module inventory, historical CDN execution,
delivery rates or production revenue were verified.

| Module | Git revision | Evidence | Browser setup | PHP route |
| --- | --- | --- | --- | --- |
| 1.1.5 | 791a4f7 | archive | legacy | /capture/ |
| 1.2.0 | 27b9a51 | archive | legacy | /capture/ |
| 1.3.0 | 37a3b96 | source | legacy | /capture/ |
| 1.5.0 | 3cdf609 | archive | Dialog loader | /capture/ |
| 1.5.1 | b95c1d6 | archive | Dialog loader | /batch/ |
| 1.6.0 | afd6f2e | archive | + cart identity | /batch/ |
| 1.7.0 | f0d463c | archive | + optional Search | /batch/ |
| 1.7.1 | 3ff6d69 | archive | + optional Search | /batch/ |
| 1.7.2 | 6c242c1 | source | + optional Search | /batch/ |
| 1.7.3 | 1f8d97f | source | + optional Search | /batch/ |

Legacy builds reference Shopify extension and CloudFront scripts. The
`/capture/` builds send each event individually. The `/batch/` builds
buffer events until PHP request shutdown. Count events inside requests.

## Offline replay

Run from the repo root with Node and a local PHP 8.1 Docker image. The PHP
fixture uses the real hooks and PostHog service, with a stub shop and HTTP
transport. One CLI process groups the synthetic actions into a single request.
The empty autoloader satisfies 1.1.5. The JS fixture runs only the module's
local config and cart scripts with a simulated DOM and AJAX response.

```sh
set -eu
sample=$(mktemp -d)
for rev in 791a4f7 27b9a51 37a3b96 3cdf609 b95c1d6 afd6f2e f0d463c 3ff6d69 6c242c1 1f8d97f; do
  echo "$rev"
  mkdir -p "$sample/$rev/vendor"
  git archive "$rev" askdialog.php src/Helper/ContextHelper.php src/Service/PostHogService.php views/js |
    tar xf - -C "$sample/$rev"
  touch "$sample/$rev/vendor/autoload.php"
  (cd "$sample/$rev" && node "$OLDPWD/tests/qa/prestashop-tracking.cjs")
done
docker run --rm --network none --read-only --cap-drop ALL \
  -v "$sample:/qa:ro" -v "$PWD/tests/qa:/fixtures:ro" -w /qa php:8.1-cli-alpine sh -ec '
  for file in */askdialog.php; do
    (cd "$(dirname "$file")"
     echo "$file"
     php /fixtures/prestashop-tracking.php
     php /fixtures/prestashop-tracking.php --cookie
     php /fixtures/prestashop-tracking.php --cookie --rebuild)
  done'
```

All ten rows gave the following normalized results. The only transport
difference in the PHP output is the route listed above.

- JS emitted three cart POSTs (11, 11, 22, one unit each), each followed by
  `updateCart`. Loader versions also queued two configs for product 11 as its
  combination changed from 2 to 3. No remote script was run.
- PHP received those three increments, a decrease of 11 by one, and two
  renders of the same two-line order QA-1. It emitted three adds
  (`11x1, 11x1, 22x1`) and two checkouts for **one** order. Without a cookie
  the adds used `cart_17`, the checkouts `customer_42`, both without a session.
  With the synthetic cookie all five used `visitor` and `session`.
- With `--rebuild`, replaying the two remaining lines through extra positive
  hooks produced five adds (`11x1, 11x1, 22x1, 11x1, 22x1`) and the same two
  checkouts. A single hook did not enumerate the cart. This is one mechanism
  that could explain [repeated contents](https://linear.app/dialog/issue/DAT-3479).
  Which checkouts actually replay these hooks remains unverified.

[Lake checkout logic](https://github.com/askdialog/dialog-analytics/blob/fc65074/models/intermediate/int_checkout_products.sql)
ranks repeated references within an organization and processing window.
[Identity mapping](https://github.com/askdialog/dialog-analytics/blob/fc65074/models/intermediate/int_distinct_id_mapping.sql)
uses a session ID to classify browser checkouts. A PHP payload with a cookie
session can also meet that condition. Inspect actual rows before attributing
revenue or inferring missing orders from raw send counts.

## Shared loader replay · DEC-6072

Run from the module root, with local browser bundles. Install jsdom in a
temporary folder or reuse a folder with jsdom available. The shop, UI mounts
and collector are simulated. No live page or external script is loaded.

```sh
sample=$(mktemp -d)
npm install --prefix "$sample" --ignore-scripts jsdom@30.1.3
cp tests/qa/prestashop-loader.mjs "$sample/"
node "$sample/prestashop-loader.mjs" /path/to/dialog.js /path/to/tracker.js
```

On 30 December 2026 the four pairings of dialog-ecom loaders `7ba84bccdf` and
`0b0c7ba9ca` with dialog-components tracker `b6e10c5` and tracker 0.6.2 passed.
The module ran before and after the loader, with Search enabled and disabled.
Combination 2 changed twice in succession to 3 then 4. A replacement slot
supplied 5 without an event ID, then 0 cleared the selection. One block
remained mounted in the current slot. The assistant kept French, Canada and
the shop's EUR to CAD rate. Search suggestions received the PrestaShop cart
adapter once when enabled. No browser consent was supplied in this check.

The cart replay supplies the browser inputs explicitly. Without an analytics
decision, or with a GTM denial, the collector received no envelopes. With an
explicit grant it received one page view and two widget `dialog_add_to_cart`
interactions. Only the run with two GTM confirmations produced two additional
`add_to_cart` envelopes with distinct IDs. A failed add (HTTP success with
`hasError`), a decrease and a UI refresh contributed none. The module queued
only config commands. The same counts held when the Tracking only template
(`469d9c1`) generated the GTM commands in a separate offline replay.

### PHP comparison

For the same ten revisions plus `2db0329`, replace the three PHP calls
in the offline replay with this loop. Each run has an independent PHP
shutdown to flush the batch.

```sh
for cookie in "" --cookie; do
  for rebuild in "" --rebuild; do
    php /fixtures/prestashop-tracking.php $cookie $rebuild
    php /fixtures/prestashop-tracking.php $cookie $rebuild --no-confirmation
  done
done
```

All 88 runs matched the original paths, identities and event sequences.
Skipping the confirmation render yielded zero checkouts, even with a cookie.
Two renders still yielded two raw checkouts for QA-1. Replaying a rebuild
still increased the add count from three to five. These repeats predate the
shared loader. An add can still reach PHP before a later shop rejection.
The offline replay cannot establish which hooks fire on a merchant's shop.
