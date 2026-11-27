<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

/**
 * A module's skills that follow its content, announced as a group.
 *
 * Register it as a service tagged `x402_pay_a2a.skill_provider`. The registry
 * asks for the skills on every call, so a skill that appears or disappears
 * with the content shows up without a cache rebuild.
 */
interface SkillProviderInterface {

  /**
   * The skills this provider offers now.
   *
   * @return iterable<\Drupal\x402_pay_a2a\SkillInterface>
   *   The skills. An id another skill already has is skipped (and logged).
   */
  public function skills(): iterable;

  /**
   * The cache tags the list of skills depends on.
   *
   * The agent card carries them, so a change to the content purges the card.
   *
   * @return string[]
   *   Cache tags.
   */
  public function cacheTags(): array;

}
