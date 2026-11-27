<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a\Skill;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\x402_pay\Catalog;
use Drupal\x402_pay_a2a\Messages;
use Drupal\x402_pay_a2a\SkillInterface;
use Quebracho\X402\A2a;
use Quebracho\X402\A2aError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Free: what the site sells, as /x402/discovery lists it.
 *
 * The same Catalog, for the same visitor: what is denied or hidden is left
 * out. Optional `limit` (at most 100, 50 by default) and `offset` page it.
 */
final class CatalogSkill implements SkillInterface {

  public const ID = 'x402.catalog';

  public function __construct(
    private readonly Catalog $catalog,
    private readonly RequestStack $requests,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return self::ID;
  }

  /**
   * {@inheritdoc}
   */
  public function card(): array {
    return [
      'id' => self::ID,
      'name' => 'Catalog',
      'description' => 'Free. Lists what this site sells (resource, price and what is delivered), as /x402/discovery does. Data part: {"skill": "x402.catalog", "limit": 50, "offset": 0}.',
      'tags' => ['x402', 'catalog', 'discovery'],
      'examples' => ['{"skill": "x402.catalog"}'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function price(array $message): ?array {
    $this->page(Messages::data($message));
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $message, string $taskId, string $contextId): array {
    [$limit, $offset] = $this->page(Messages::data($message));
    $request = $this->requests->getCurrentRequest() ?? Request::create('/');
    $items = $this->catalog->items($request, new CacheableMetadata());
    return [
      'state' => A2a::COMPLETED,
      'parts' => [['text' => 'The catalog is in the artifact.']],
      'artifacts' => [[
        'artifactId' => 'catalog',
        'name' => 'Catalog',
        'parts' => [[
          'data' => [
            'x402Version' => 2,
            'items' => array_slice($items, $offset, $limit),
            'pagination' => ['limit' => $limit, 'offset' => $offset, 'total' => count($items)],
          ],
        ],
        ],
      ],
      ],
    ];
  }

  /**
   * The page asked for: limit and offset.
   *
   * @param array<string, mixed> $data
   *   The data part.
   *
   * @return array{0: int, 1: int}
   *   Limit and offset.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS: one is not a whole number in range.
   */
  private function page(array $data): array {
    $limit = $data['limit'] ?? 50;
    $offset = $data['offset'] ?? 0;
    if (!is_int($limit) || !is_int($offset) || $limit < 1 || $limit > 100 || $offset < 0) {
      throw new A2aError('Invalid params', A2a::INVALID_PARAMS);
    }
    return [$limit, $offset];
  }

}
