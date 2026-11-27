<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

/**
 * One thing an agent can ask this site for over A2A.
 *
 * Another module adds a skill as a service tagged `x402_pay_a2a.skill`. The
 * agent names it in a data part of its message: {"skill": "<id>", ...}.
 */
interface SkillInterface {

  /**
   * The skill's id: letters, digits and "_.:-", as the data part names it.
   */
  public function id(): string;

  /**
   * What the agent card says: id, name, description, tags.
   *
   * @return array<string, mixed>
   *   The card's entry for the skill (examples, inputModes, outputModes
   *   optionally), and nothing else.
   */
  public function card(): array;

  /**
   * What the skill costs for this message, or NULL when it is free.
   *
   * Asked first, for every message, and before anything is stored: validate
   * the input here and throw \Quebracho\X402\A2aError (INVALID_PARAMS) for
   * what cannot be served. A skill that is sold returns the x402 `accepts`
   * list (Delivery::offers() makes it for a product).
   *
   * @param array<string, mixed> $message
   *   The agent's message, in the library's canonical shape.
   *
   * @return array<int, array<string, mixed>>|null
   *   The offers, or NULL when free.
   */
  public function price(array $message): ?array;

  /**
   * Runs the skill, once, and only after it was paid when it is priced.
   *
   * Only a task that ends in `completed` is charged.
   *
   * @param array<string, mixed> $message
   *   The agent's original message, canonical.
   * @param string $taskId
   *   The task this runs for.
   * @param string $contextId
   *   The task's context.
   *
   * @return array<string, mixed>
   *   `state`, `parts` and optionally `artifacts`, as the library's
   *   A2aExecutor documents.
   */
  public function execute(array $message, string $taskId, string $contextId): array;

}
