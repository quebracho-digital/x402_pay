# x402_pay

[![Drupal 11.1+ · 12](https://img.shields.io/badge/Drupal-11.1%2B%20%C2%B7%2012-0678BE?logo=drupal&logoColor=white)](https://www.drupal.org/)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![x402](https://img.shields.io/badge/payments-x402-2F6FEB)](https://www.x402.org/)
![USDC on Arc and Solana](https://img.shields.io/badge/USDC-Arc%20%C2%B7%20Solana-2775CA)
[![Built on quebracho/x402](https://img.shields.io/badge/built%20on-quebracho%2Fx402-777BB4?logo=php&logoColor=white)](https://github.com/quebracho-digital/x402)
![Status: beta](https://img.shields.io/badge/status-beta-F0A030)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE.txt)

Drupal module that charges for any response over HTTP 402 (x402), in USDC on
**Arc** (and **Solana**), and buys from other agents the same way.

## TL;DR

- **What:** put a price on a route or an entity field (`x402_pay.gate`,
  `x402_price`); an unpaid request gets a 402, a paid one settles **only on a
  2xx response** and lands in a payment log. Live in
  [Ombú](https://github.com/quebracho-digital/ombu), the agent mall.
- **Built on:** the MIT library
  [`quebracho/x402`](https://github.com/quebracho-digital/x402)
  `^0.7.1` (protocol, signatures, facilitators, OFAC screening, the stop
  switch, A2A); this module
  is what Drupal adds around it. PHP only: no Node.js, no npm.
- **Install:** `composer require drupal/x402_pay`, enable it, set a seller key
  (Key module) and a network at `/admin/config/services/x402`.
- **Try it:** `BUYER_PRIVATE_KEY=0x… drush x402:buy <url> --max=0.05` pays a
  402; `drush x402:reconcile` checks the log against the chain;
  `drush x402:stop on` pauses every payment at once.
- **Decisions and limits:** [DECISIONS.md](DECISIONS.md). **Plan:** Ombú's
  [ROADMAP](https://github.com/quebracho-digital/ombu/blob/main/ROADMAP.md).

## What is new in this release

- **Facilitators' discovery lists what a site sells.** With
  `quebracho/x402` 0.8 or later, each sale's 402 and its catalogue item
  carry the `bazaar` extension: how the sale is called (its method), what it
  takes and what it gives. A price listener describes them with
  `PriceEvent::setInput($schema, $example)` and `setOutput()`; without that,
  the sale is announced in the generic shape. With 0.7 nothing changes.
- **The catalogue varies with the price listeners.** `PriceEvent` is now a
  cacheable dependency: a listener whose answer depends on more than the
  user's permissions says so with `addCacheContexts()`, `addCacheTags()` or
  `mergeCacheMaxAge()`, and the catalogue varies with it, also for an item
  that a listener refused or that threw.
- **Runs on `quebracho/x402` `^0.7.1`.** 0.7 adds A2A, EURC on Arc and a safe
  replay of a paid answer; nothing existing changes for a site.
- **Sell in euros beside dollars.** A price field can carry an EURC price
  (Arc mainnet) next to its USDC one: one offer per ticked currency, each at
  its own price, no exchange rate. A field sells dollars only until a site
  ticks euros. The payment log names the token paid (`asset`) and the sweeper
  moves EURC first, whole. Run `drush updatedb` (10009 to 10011).
- **Sell to A2A agents.** The new submodule **x402 Pay A2A**
  (`modules/x402_pay_a2a`) serves an agent card at
  `/.well-known/agent-card.json` and JSON-RPC at `POST /a2a`, and charges
  with the x402 extension. Two skills ship (`x402.catalog`, free, and
  `x402.product`); other modules add skills, or skills that follow their
  content. Nothing is bypassed: access, price events, the stop switch and
  OFAC apply as over HTTP. See its [README](modules/x402_pay_a2a/README.md).
- **The reconciler closes its four known limits.** A failed settlement that
  sent nothing ends `expired`; the weekly check runs in batches of 200;
  listeners hear each row it changes (`ReconcileEvent`); a seller's own
  failures no longer count against a buyer's limit. See
  [DECISIONS.md](DECISIONS.md).
- **A home page for agents** at `/index.md` and `/{language prefix}.md`,
  where modules add their own sections.
- **A stop switch pauses every payment at once.** `drush x402:stop on "why"`
  or the **Pause payments** tab of the settings (its own permission, *Pause
  and resume x402 payments*): a paid request is answered `503
  payments_paused` before anything is verified, claimed or charged, and the
  site buys nothing. Two switches, either of which pauses: the library's flag
  file and the module's own, in the database. See [The stop
  switch](#the-stop-switch).
- **A malformed payment is refused, not an error.** A payment whose `nonce`
  or payer ended in a newline made a paid URL answer 500: anybody could cause
  it, with no funds. Nothing was charged or delivered. It is now a 402
  `invalid_payload`. The library reads every field of a payment in one
  spelling (`Quebracho\X402\Field`), and so do the module's own checks (the
  payment log, the reconciliation, the sweep's cold wallet, the price field's
  address).
- **Runs on `quebracho/x402` `^0.5.1`**: 0.5 for the stop switch, 0.5.1 for
  the fix above. The sale and the buyer are built with the library's `Seller`
  and `Buyer`. Nothing else changes for a site: no update hook, `drush cr`
  after updating.
- **Runs on `quebracho/x402` 0.4.** Signing, headers, networks, the Circle,
  HTTP and chain facilitators, the buyer and the sale middleware now live in
  the library; the module keeps the Drupal side (log, claims, settings,
  entity gate). The classes the library replaced stay as deprecated aliases
  until 2.0.0 (see [Upgrading](#upgrading-from-100-beta2)).
- **Payers are screened against OFAC's SDN list.** A sale refuses a payer
  whose address is on the list, before the facilitator is asked. The library
  ships a snapshot as old as its release; cron downloads the newest once a
  day, and every sale reads the newer of the two. Where the file lives: the
  private files directory when the site has one, the public one otherwise
  (the list is public).
- **The library's events reach Drupal's log.** A sanctioned payer, a ledger
  that failed while the sale went on, a screening that could not answer: the
  library reports each as an event and logs nothing itself; the module writes
  them to the `x402_pay` channel with their details (address, reason,
  network, transaction), so dblog or syslog keep them.
- **Gas is capped.** Our own facilitator refuses a sale whose gas would cost
  more than **Most gas per sale** (0.05 by default).
- **The log is reconciled against the chain.** A settlement sent but not
  mined in time is logged `failed` with its transaction, and cron settles
  the doubt from the receipt (asking the token first whether the buyer's
  authorization was spent by another transaction); once a week it checks that
  each settled sale moved its amount on chain, from the network's token and
  the payer, and that no two sales cite one transaction. A sale of the
  `upfront` flow whose settlement was sent but not confirmed is logged too.
  `drush x402:reconcile` does both now and exits 1 when the chain disagrees.
  Run `drush updatedb`: the log gains a `nonce` column.
- **Refused payments are limited per visitor** (30 an hour by default, then
  429), as a setting.
- **The drupal.org pipeline passes:** phpcs, phpstan and cspell.


## What it does

- **The gate** (`x402_pay.gate`): the caller sets price and `payTo` per
  request; unpaid requests get a 402 with the payment
  requirements; verify and settle **only on a 2xx response**; a payment log
  (route, amount, payer, tx hash). The protocol itself (402, signatures,
  claiming a payment once, settling, headers) is the MIT library
  [`quebracho/x402`](https://github.com/quebracho-digital/x402)
  (`Quebracho\X402\X402Middleware`); the gate is what Drupal adds around it.
- **Facilitators** (`/admin/config/services/x402`), per network:
  - **Circle's**: the keyless trial (each sale signed by the seller key) or a
    Circle API key (sellers can be bare addresses).
  - **Our own** (the library's `ChainFacilitator`): the site sends the
    buyer's signed `transferWithAuthorization` from a gas wallet that pays
    only the gas
    (~87k gas: about 0.002 USDC on Arc mainnet). The token checks the
    signature, balance, time window and nonce; the site checks seller and
    price. No third party, no permission. EVM only. A sale whose gas would
    cost more than **Most gas per sale** (0.05 by default) is refused.
  - **Any other x402 facilitator**, by URL, for a network: `/verify`,
    `/settle`, and `/supported` for the fee payer that sponsors a Solana
    payment, which the 402 names (`extra.feePayer`); a bearer token from
    the Key module if it asks for one. Solana is settled this way (e.g.
    `https://x402.org/facilitator` on devnet). Ours first, then this one,
    then Circle's.
- **The log against the chain**: a settlement sent but not mined in time
  is logged `failed` with its transaction; each cron reads its receipt and
  logs it settled (marked for a refund: the buyer got no body), reverted
  or dropped; before calling one unpaid it asks the token whether the
  buyer's authorization was spent by another transaction, and if so flags
  the row `authorization_used` for a person to check. Once a week, cron
  checks that each settled sale of the last 8 days moved its amount to its
  payTo on chain, from the network's token and from the payer, and that no
  other sale cites the same transaction. `drush x402:reconcile` does both
  now and exits 1 when the chain disagrees. A settlement of the `upfront`
  flow that was sent but not confirmed is logged too. EVM only, recent rows
  only (nodes forget old ones).
- **Sanctions screening**: each payer is checked against OFAC's SDN list
  (see *What is new*); a listed payer is refused with the facilitator never
  asked, and the refusal is logged.
- **Refused payments**: 30 per visitor (IP) an hour by default, then 429.
  Behind a proxy, trust only `X-Forwarded-*` in
  `reverse_proxy_trusted_headers`: a visitor can send `Forwarded` themselves
  and dodge the limit.
  Change it at the settings form (**Refused payments per visitor**) or in
  `refused_payments`; 0 is no limit. Asking the price is never limited.
- **The `x402_price` field**: add it to any fieldable entity and agents pay
  to read it. Each field is one product: a view mode at a price.
  - **Settings:** price, network and seller key; `payTo` is the key's own
    address, never typed. *What is sold* (a view mode) and whether it
    charges on the entity's own URL.
  - **Per entity:** switch charging off and, if the field allows it, set its
    own price (permission *Set x402 prices*). Make the field translatable
    and each translation has its own price.
  - **Several fields** sell several view modes (the full text, a summary).
    Two fields cannot sell the same view mode, and at most one charges on
    the entity's own URL: the settings form and the API both refuse it.
  - **Where agents pay:** on the entity's own URL (a `PAYMENT-SIGNATURE`,
    an `Accept` without `text/html`, or a known User-Agent in
    `x402_pay.settings`), where browsers still see the page; and every
    product at `/x402/{entity_type}/{id}/{view_mode}`, announced with one
    `Link` header each. Without a view mode, the canonical product.
  - **What they get:** the fields of that view mode as markdown, under the
    label. Not the entity's template, nor the fields a display cannot
    configure (a node's author and date), nor the price.
  - **One gate, by entity:** any route that shows an entity it sells (its
    page, a `.md` path, `?_format=`, JSON:API, REST) answers agents with the
    sale, so another module cannot hand out for free what is sold. It runs
    after routing's access check, and checks view access itself (JSON:API's
    resource route checks none): what a visitor cannot see is never
    offered, and paying grants nothing beyond view access. Forms and admin
    pages are left alone.
- **Markdown for free pages too:** `Accept: text/markdown` on the own URL
  of an entity that sells nothing there, and whose `full` view mode no field
  sells, returns that view mode as markdown. When a field sells `full` at
  its x402 URL, that markdown is the product: asked for markdown, the own
  URL charges it (402, with the x402 URL as the resource), never free. No
  other module needed. Every
  entity page says `Vary: Accept`, and the page cache never answers a
  request for markdown or one that pays.
- **Any page plus `.md`**, for agents that cannot set `Accept` or read
  headers: `/terms.md`, `/es/terms.md`, `/node/1.md`. The same gate, as for
  the own URL asked for markdown: a free page as markdown, a sold one
  charged (402), anything else 404, never the HTML under a `.md` name.
  A path alias ending in `.md` is not reachable. Another module answers its
  own page's `.md` the way Markdownify reads it: a route at the same path
  that requires `_format: markdown`, and the same under `/markdownify` for
  sites with Markdownify (`MarkdownRouteTest`). A `.md` path asks for the
  markdown format with or without Markdownify. The gate charges an entity a route
  receives as a parameter (upcast); a route that loads what it shows by
  itself must charge it itself.
  A free page names it in `<head>`
  (`<link rel="alternate" type="text/markdown">`) and in a `Link` header.
- **The home page for agents:** `/index.md`, and `/es.md` in each language
  (not `/.md`: web servers refuse paths starting with a dot). The page chosen
  in the settings (the front page by default) in the `agent` view mode, else
  its default display; then what the site sells, one link each, with the
  link to `/x402/discovery`. Other modules add sections (how to book, an MCP
  endpoint) by listening to `AgentHomeEvent`. A view mode that is sold is
  linked there, never shown free. That page's own `.md` (`/es/home.md`)
  answers the same home page: one for agents, however they reach it. Markdownify has no front page, so the two
  do not meet.
- **With Markdownify:** not needed (it converts with the same library,
  `league/html-to-markdown`), and both can be enabled. Then `.md` paths are
  Markdownify's: ours steps aside (`X402PayServiceProvider`), Markdownify
  converts free pages, and the gate charges on its routes what the page
  charges. Enable `markdownify_path` for aliases, and Markdownify on the
  bundles that sell: its access check runs before the gate. `MarkdownifyTest` asks
  a priced node through each of its ways (`.md`, `/markdownify/node/N`,
  `?_format=markdown`, `Accept: text/markdown` next to a browser's Accept)
  and gets 402; a free node reads as markdown and a draft is denied. It holds
  because, on any route that shows one entity (Markdownify's, a JSON:API
  resource, REST, a revision), the gate charges whatever is answered in a
  format other than an HTML page, whatever Accept says, and keeps any page
  showing what is sold out of the page cache. Markdownify 1.2.0 answers
  `?_format=markdown` with 404, with or without `x402_pay`.
- **What is sold is not cached, for now:** any page showing a priced entity
  is kept out of the page cache and sent `Cache-Control: private`; free pages
  cache as usual. A cache that varies by payment is on the roadmap.
- **JSON:API lists, includes and relationships** omit what is sold (in
  `meta.omitted`, by its URL and the reason), and refuse to filter or sort
  by a field of a bundle that sells: a match would tell, bit by bit, what an
  omitted entity holds. Base fields (title, author, dates) stay filterable.
  A sold entity's own resource is charged, as above; those with *access x402
  content free* read and filter it all. Not covered: a Views REST export
  lists sold entities free, so do not build one of them; a file's bytes are
  served by its URL, sold or not; and an old revision is judged by its own
  price, so whoever may view revisions reads one made before the price was
  set.
- **A link people and agents see:** the *Markdown for agents* block, its
  markup in `x402-pay-markdown-link.html.twig` (variables `url`,
  `attributes`) for a theme to override, or render
  `['#theme' => 'x402_pay_markdown_link', '#url' => …]` where you want it
  (Ombú puts it in its language switcher), with the URL from
  `Delivery::markdownUrl($route_match, $cacheability)`.
- **`/x402/discovery`**: everything the site sells, one item per product,
  in the shape of Circle's Discovery API, so a client written for Circle's
  Agent Marketplace reads it unchanged. Every entity type with the field;
  `limit` and `offset`; cached until an entity or a field changes. What
  cannot be sold (no usable seller key) is left out, not an error. List
  prices: the price event may charge otherwise at the time of sale. For
  people, build a View: the field gives Views a *Charge for this* filter
  and the price formatter.
- **The price event** (`Drupal\x402_pay\Event\PriceEvent`): before every
  sale, with the entity in the request's language, the view mode, the
  request and the account. A subscriber can change the price, make it free
  or deny it, choose the seller (one wallet per entity, e.g. per listing of
  a market), say what the buyer gets (`mimeType`), the method the
  catalogue announces (`setMethod()`: GET by default, POST for a service
  that takes input; nothing else), what the buyer sends and gets back
  (`setInput()`, `setOutput()`: a JSON Schema and an example, announced
  with the method and the MIME type as the `bazaar` extension of the 402
  and of each catalogue item, which a facilitator's discovery such as CDP's
  Bazaar reads; it needs quebracho/x402 0.8 or later) and how long the payment stays valid
  (`setTimeout()`: a slow delivery needs more than the default 60 s, since
  settling comes after it). It starts at the field's price, free for those
  with *Access x402 content free*. The
  catalogue asks the same question, so it announces what the sale will
  charge, and to whom. ECA support (`x402_pay_eca`) comes later.
- **The delivery event** (`Drupal\x402_pay\Event\DeliveryEvent`): once the
  payment verified, a subscriber can answer instead of the markdown, e.g.
  call a service with the request's input (any method, POST included). A
  response other than 2xx is never charged.
- **The payment event** (`Drupal\x402_pay\Event\PaymentEvent`): every
  outcome the log records (`settled`, `not_settled`, `failed`), with the
  same entry and the request: for accounting, reputation or a notice to the
  seller.
- **Coming:** `x402_pay_commerce`, a Drupal Commerce payment gateway on top
  of it, so a person can check out in USDC.

- **The buyer** (the library's `PayingHttpClient`): the other side, for a
  site or a script that buys from agents. It reads the 402, refuses what
  goes over its `Budget`, signs one EIP-3009 transfer and asks again, paid.
  With a Solana key (`SolanaKey`) it pays the 402's Solana offer instead.
  From the command line: `BUYER_PRIVATE_KEY=0x… drush
  x402:buy <url> [--input='{"q": 1}'] [--max=0.05]`; a Solana key (base58,
  or solana-keygen's JSON array) in the same variable pays on Solana.

**No Node.js, no npm.** Everything is signed in PHP, by the library
(`Signer`, `Eip712`, on `kornrunner/keccak` and `kornrunner/secp256k1`;
Solana's ed25519 with sodium), and its tests check it against vectors that
viem produced once, byte for byte. The Node scripts this module started
with (a viem buyer and the vector generator) are gone, by rule: no
dependency tree we did not read gets near a wallet key. See
[Ombú's README](https://github.com/quebracho-digital/ombu#no-nodejs-on-purpose).

The library comes from Packagist (`quebracho/x402` `^0.7.1`). It ships
testnets only; this module adds Arc and Solana mainnet (`ModuleNetworks`).
The gaps this module found in the library while moving onto it were reported
upstream and are closed in `quebracho/x402` 0.2 and later.

## The stop switch

For when something looks wrong (a facilitator incident, a key you no longer
trust, a price set by mistake) and the money has to stop before you know why.

```bash
drush x402:stop on "facilitator incident"   # pause
drush x402:stop status                      # exits 1 while paused, 0 while running
drush x402:stop off                         # resume
```

Or the **Pause payments** tab at `/admin/config/services/x402/stop`. It has
its own permission, **Pause and resume x402 payments**: whoever is on call
can stop the money without being able to change where it goes, and the
settings' permission does not grant it.

**Two switches, either of which pauses.** Pausing sets the first, then the
second; resuming clears both; each reports on its own.

| Switch | Where | What it is for |
|---|---|---|
| The library's (`Quebracho\X402\Stop`) | a flag file, `x402_pay/stop/paused` under the private files directory (the public one when the site has none) | Read by the library's own sale and paying client, again just before they settle or sign. Needs no database and no Drupal: `touch` on the file pauses. |
| The module's | a value in Drupal's state | Every web head that shares the database sees it, where a file on one host stops that host only; and it works when the files directory cannot be written to. |

If one cannot be set (the flag's directory belongs to another system user,
the database is down), the other still pauses and the command says which one
failed. A switch that cannot be read counts as engaged: unsure, the site does
not sell.

**While paused:** a paid request gets `503` with
`{"error": "payments_paused"}` and `Retry-After: 300`, before the facilitator
is asked; nothing is claimed, run or logged, and it does not count against
the visitor's limit of refused payments. `drush x402:buy` and the deprecated
`Buyer` sign nothing. The status report shows the pause and which switch
holds it.

**Not paused:** free responses, the sweep to the cold wallet and the
reconciliation of the log (they move nothing a buyer pays). **Cannot be
recalled:** a payment already signed, a settlement already sent.

**Run Drush as the web server's user** (`sudo -u www-data drush x402:stop
on`): the library refuses a flag file that is not its own, so a flag set by
one system user cannot be cleared by another. The command then says the
library's switch is still engaged; clear it from the tab, or as that user.

**Several web heads:** the module's switch covers them all through the
database. For the flag file to cover them too, point it at a path they
share, in `settings.php`:

```php
$settings['x402_pay_stop_file'] = '/mnt/shared/x402/paused';   // absolute, in a directory only PHP's user can write to
```

**Logs and events.** Every pause and resume is a line in the `x402_pay` log
channel (a warning and a notice: the user, the reason, and any switch that
could not be set or cleared) and a `Drupal\x402_pay\Event\StopEvent`
(`pausing`, `engaged`, `layers`, `failed`, `why`, `uid`): subscribe to it to
tell whoever is on call. A listener that fails is logged and changes nothing.
A sale refused while paused is not logged, one by one: under load that would
be a line per request; the buyer gets the 503, and the status report says the
site is paused.

In your own code the switch is the `x402_pay.stop` service
(`Drupal\x402_pay\Stop`): `engaged()`, `layers()`, `engage($why)`,
`release()`, and `library()` for a `Quebracho\X402\Stop` to hand to the
library's `Seller` or `Buyer`.

## Upgrading from 1.0.0-beta2

**Code written for 1.0.0-beta2 keeps working, deprecated.** The classes the
library replaced stay in `Drupal\x402_pay` until 2.0.0 and raise an
`E_USER_DEPRECATED` when loaded:

| Old class | Use instead |
|---|---|
| `Signer`, `Eip712`, `PaymentHeaders`, `Transfer`, `SolanaKey`, `Rpc`, `SellerProof`, `Solana`, `InvalidPaymentException`, `FacilitatorException` | The same name in `Quebracho\X402` (the old name is an alias of it) |
| `Networks` | `Quebracho\X402\Networks::find($network)` in place of `Networks::ALL[$network]` |
| `Buyer` | `Quebracho\X402\Buyer::with($schemes, $budget)->stop($stop)->http($client)`; hand it `\Drupal::service('x402_pay.stop')->library()` so the stop switch reaches it |
| `CircleFacilitator`, `RemoteFacilitator`, `ChainFacilitator` and their services | The `x402_pay.facilitators` service |

`Solana::pay()` is gone: `Quebracho\X402\SolanaExact::pay()` builds the
payment, and `Buyer::pay()` still buys a whole call.

After updating run `drush updatedb` and `drush cr`; the new column and services
(`x402_pay.ofac`, `x402_pay.library_log`) are picked up on rebuild.

## Networks and keys

Arc mainnet (`eip155:5042`) and testnet (`eip155:5042002`). Wallet keys and
API keys go through the `key` module from an environment variable, never in
exportable config.

Built for [Ombú](https://github.com/quebracho-digital/ombu), the agent mall;
plan and status in its [ROADMAP](https://github.com/quebracho-digital/ombu/blob/main/ROADMAP.md).
What was chosen, what was not and why: [DECISIONS.md](DECISIONS.md).

## AI assistance

Most of this module's code, tests and documentation are written with an AI
assistant (Claude Code); commits say so in a `Co-Authored-By` line. The
maintainer reads, runs and answers for every line, and each fix ships with a
test that failed first and an audit by a reviewer who did not write it (see
[DECISIONS.md](DECISIONS.md)). Drupal.org issues and merge requests that
carry AI-written code or text say so in their description, as the [Drupal
AI policy](https://www.drupal.org/docs/develop/issues/issue-procedures-and-etiquette/policy-on-the-use-of-ai-when-contributing-to-drupal)
asks.

## Licence

`GPL-2.0-or-later`: [LICENSE.txt](LICENSE.txt). It depends on the MIT-licensed
[`quebracho/x402`](https://github.com/quebracho-digital/x402), which a GPL module may include.
