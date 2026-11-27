<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

/**
 * A priced skill that sells something at a URL of its own.
 *
 * The offer names the resource bought. A skill that does not implement this
 * is offered at the /a2a URL.
 */
interface ResourceAwareSkillInterface extends SkillInterface {

  /**
   * The resource the offer for this message names.
   *
   * Pure: it keeps nothing between calls.
   *
   * @param array<string, mixed> $message
   *   The agent's message, canonical.
   *
   * @return array<string, string>|null
   *   url, description and mimeType; NULL for the /a2a URL.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS for what cannot be sold, as price().
   */
  public function resource(array $message): ?array;

}
