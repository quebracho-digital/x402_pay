# x402 Pay A2A

## TL;DR

- Sells what x402 Pay sells to AI agents over A2A: the agent card at `/.well-known/agent-card.json` and JSON-RPC at `POST /a2a`, with the x402 extension for payment.
- Two skills ship: `x402.catalog` (free, what `/x402/discovery` lists) and `x402.product` (buy one entity's view mode at the price its HTTP 402 asks, named by `entity_type` + `id` or by a `url` of this site).
- Nothing is bypassed: the visitor's own view access, the price event, the delivery event, the stop switch and OFAC apply as over HTTP; what cannot be bought is one and the same `INVALID_PARAMS`.
- Another module adds a skill as a service tagged `x402_pay_a2a.skill` implementing `SkillInterface`, and can sell an entity through the `x402_pay_a2a.product` service (`ProductSkill::price()`, `describe()` and `execute()`).
- A module whose skills follow its content (one per listing, say) implements `SkillProviderInterface` and tags the service `x402_pay_a2a.skill_provider`; its skills are asked for on every call and its cache tags go on the agent card.
- Payments are claimed in x402_pay's `x402_pay_claim` table (atomic), tasks live in `keyvalue.expirable`, and settlements are logged in `x402_pay_log` like the HTTP gate does.

## How it works

The protocol is the library's (`quebracho/x402`): `A2aServer` behind `X402A2aMiddleware`. The module is what is Drupal's around it, mirroring `PaymentGate`: the facilitator per network (`x402_pay.facilitators`), the PSR-7 bridge, the ledger and the task store, the stop switch (`x402_pay.stop`) and the OFAC list.

1. The agent sends `{"skill": "x402.product", "entity_type": "node", "id": "7"}` in a data part. A priced skill answers a task in `input-required` with the offers (the ones the HTTP 402 makes) in `x402.payment.required`. Buying needs the x402 extension header.
2. The agent pays on that task. The payment is checked against what was offered, the skill runs, and only a `completed` task is settled. A delivery that is not 2xx fails the task and charges nothing.
3. The same payment again returns the same task and does not settle twice.

`x402.product` data part: `entity_type` and `id` (a string of digits), or `url` (a path of this site, resolved through the router and never fetched); optional `view_mode` and `input`, an object the delivery receives as a JSON POST body (see `DeliveryEvent`). A JSON delivery comes back as a data part, anything else as a text part.

## Adding a skill

```yaml
services:
  my_module.skill.thing:
    class: Drupal\my_module\ThingSkill
    tags:
      - { name: x402_pay_a2a.skill }
```

Implement `Drupal\x402_pay_a2a\SkillInterface`: `price()` validates the message (throw `Quebracho\X402\A2aError` with `A2a::INVALID_PARAMS`) and returns the offers or NULL when free; `execute()` returns `state`, `parts` and optionally `artifacts`.

### Skills that follow content

```yaml
services:
  my_module.skills:
    class: Drupal\my_module\ThingSkills
    tags:
      - { name: x402_pay_a2a.skill_provider }
```

`skills()` returns the `SkillInterface` objects that exist now; they join the agent card and the dispatch, resolved on every call, so a new or retired item shows at once. `cacheTags()` returns the tags the list depends on (`my_entity_list`): the card's cache carries them. Where two skills share an id the first wins (the module's own and tagged skills before any provider's) and a warning is logged.

## Notes

- The agent card's URL is always `https`: the card cannot say anything else.
- The card's description is the `description` setting of `x402_pay_a2a.settings`, else the site slogan. There is no settings form: set it with `drush config:set x402_pay_a2a.settings description '...'`.
- `offers_per_hour` (`x402_pay_a2a.settings`, default 60, 0 = no limit): priced offers one visitor (IP) may ask for per hour, each of which stores a task. Over it, `-32000` with `data.reason` `too_many_offers`. Free skills are never limited.
- Refused payments share x402_pay's limit (`refused_payments` of `x402_pay.settings`, flood event `x402_pay.refused_payment`): over it, `-32000` with `data.reason` `too_many_refused_payments`, before anything is verified.
- `POST /a2a` takes only `application/json` or `application/a2a+json` (415 otherwise). The card is a cacheable response tagged with the site and module config.
- A skill that sells at a URL of its own implements `ResourceAwareSkillInterface::resource()`; the others are offered at `/a2a`.
- The seller key of a product is found again at payment time through a key-value map from the seller's address to the Key id of its field (never the key). A seller set by a price event with `setSeller()` is not remembered: with Circle's keyless authentication such a payment cannot be settled.
- The refused-payment and offer limits use core's flood control, keyed by client IP. Behind a proxy or CDN, set `reverse_proxy` and `reverse_proxy_addresses` in `settings.php`, or every agent shares one address.
- A skill provider's entries go on the agent card, which is cached for everyone: they must not depend on who asks.
- `description` and `offers_per_hour` have no form yet; change them with `drush config:set x402_pay_a2a.settings`.
