<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

use Psr\Log\LoggerInterface;
use Quebracho\X402\A2a;
use Quebracho\X402\A2aError;

/**
 * Every skill the site offers.
 *
 * The module's and other modules' (services tagged x402_pay_a2a.skill), and
 * the ones providers announce (tagged x402_pay_a2a.skill_provider).
 */
final class Skills {

  /**
   * The skills by id.
   *
   * @var array<string, \Drupal\x402_pay_a2a\SkillInterface>
   */
  private array $skills = [];

  /**
   * The providers, whose skills are asked for on every call.
   *
   * @var list<\Drupal\x402_pay_a2a\SkillProviderInterface>
   */
  private array $providers = [];

  /**
   * The provider and id pairs already warned about, so a call does not flood.
   *
   * @var array<string, true>
   */
  private array $warned = [];

  /**
   * Collects the tagged skills and providers.
   *
   * @param iterable<\Drupal\x402_pay_a2a\SkillInterface> $skills
   *   The services tagged x402_pay_a2a.skill.
   * @param iterable<\Drupal\x402_pay_a2a\SkillProviderInterface> $providers
   *   The services tagged x402_pay_a2a.skill_provider.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   Where a duplicated id is warned about.
   */
  public function __construct(iterable $skills = [], iterable $providers = [], private readonly ?LoggerInterface $logger = NULL) {
    foreach ($skills as $skill) {
      $this->add($skill);
    }
    foreach ($providers as $provider) {
      $this->addProvider($provider);
    }
  }

  /**
   * Adds a provider.
   */
  public function addProvider(SkillProviderInterface $provider): void {
    $this->providers[] = $provider;
  }

  /**
   * The cache tags of every provider's list of skills.
   *
   * @return string[]
   *   Cache tags.
   */
  public function cacheTags(): array {
    $tags = [];
    foreach ($this->providers as $provider) {
      $tags = array_merge($tags, $provider->cacheTags());
    }
    return array_values(array_unique($tags));
  }

  /**
   * Every skill by id: the added ones, then each provider's, first one wins.
   *
   * @return array<string, \Drupal\x402_pay_a2a\SkillInterface>
   *   The skills.
   */
  private function all(): array {
    $all = $this->skills;
    foreach ($this->providers as $provider) {
      foreach ($provider->skills() as $skill) {
        $id = $skill->id();
        if (!A2a::isId($id) || isset($all[$id])) {
          $key = get_class($provider) . '|' . $id;
          if (!isset($this->warned[$key])) {
            $this->warned[$key] = TRUE;
            $this->logger?->warning('Skill "@id" of @provider skipped: its id is not legal or another skill has it.', [
              '@id' => $id,
              '@provider' => get_class($provider),
            ]);
          }
          continue;
        }
        $all[$id] = $skill;
      }
    }
    return $all;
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
    return array_values(array_map(static fn(SkillInterface $skill): array => $skill->card(), $this->all()));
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
    $all = is_string($id) ? $this->all() : [];
    if (!is_string($id) || !isset($all[$id])) {
      throw new A2aError('Invalid params', A2a::INVALID_PARAMS);
    }
    return $all[$id];
  }

}
