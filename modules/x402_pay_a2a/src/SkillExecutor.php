<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

use Quebracho\X402\A2aExecutor;

/**
 * The library's executor: hands the message to the skill it names.
 */
final class SkillExecutor implements A2aExecutor {

  public function __construct(private readonly Skills $skills) {}

  /**
   * {@inheritdoc}
   */
  public function execute(array $message, string $taskId, string $contextId): array {
    return $this->skills->requested($message)->execute($message, $taskId, $contextId);
  }

}
