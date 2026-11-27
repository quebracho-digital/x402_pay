<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

use Quebracho\X402\A2a;
use Quebracho\X402\A2aError;

/**
 * Every skill the site offers.
 *
 * The module's and other modules' (services tagged x402_pay_a2a.skill).
 */
final class Skills {

  /**
   * The skills by id.
   *
   * @var array<string, \Drupal\x402_pay_a2a\SkillInterface>
   */
  private array $skills = [];

  /**
   * Collects the tagged skills.
   *
   * @param iterable<\Drupal\x402_pay_a2a\SkillInterface> $skills
   *   The services tagged x402_pay_a2a.skill.
   */
  public function __construct(iterable $skills = []) {
    foreach ($skills as $skill) {
      $this->add($skill);
    }
  }

  /**
   * Adds a skill.
   *
   * @throws \InvalidArgumentException
   *   The id is not a legal one, or another skill has it.
   */
  public function add(SkillInterface $skill): void {
    $id = $skill->id();
    if (!A2a::isId($id) || isset($this->skills[$id])) {
      throw new \InvalidArgumentException('A skill needs an id of letters, digits and "_.:-", and no two share one.');
    }
    $this->skills[$id] = $skill;
  }

  /**
   * The cards of every skill, in a list.
   *
   * @return list<array<string, mixed>>
   *   One entry per skill.
   */
  public function cards(): array {
    return array_values(array_map(static fn(SkillInterface $skill): array => $skill->card(), $this->skills));
  }

  /**
   * The skill a message asks for.
   *
   * @param array<string, mixed> $message
   *   The message, canonical.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS: it names none, or one this site does not have.
   */
  public function requested(array $message): SkillInterface {
    $id = Messages::data($message)['skill'] ?? NULL;
    if (!is_string($id) || !isset($this->skills[$id])) {
      throw new A2aError('Invalid params', A2a::INVALID_PARAMS);
    }
    return $this->skills[$id];
  }

}
