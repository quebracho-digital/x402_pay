<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a\Skill;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\x402_pay_a2a\Messages;
use Drupal\x402_pay_a2a\ProductSkill;
use Drupal\x402_pay_a2a\ResourceAwareSkillInterface;
use Quebracho\X402\A2a;
use Quebracho\X402\A2aError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;

/**
 * Buys one product of the site, named by an entity or by its URL.
 *
 * Data part: {"skill": "x402.product", "entity_type": "node", "id": "7",
 * "view_mode": "full", "input": {...}}, or {"skill": "x402.product", "url":
 * "/some/path"}. The URL is a path on this site, resolved through the
 * router and never fetched. Everything the agent sent is validated before a
 * lookup; anything that cannot be bought (unknown, free, denied, not
 * viewable) is one and the same INVALID_PARAMS.
 */
final class ProductLookupSkill implements ResourceAwareSkillInterface {

  public const ID = 'x402.product';

  public function __construct(
    private readonly ProductSkill $products,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly EntityRepositoryInterface $entityRepository,
    private readonly RequestMatcherInterface $router,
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
      'name' => 'Buy a product',
      'description' => 'Buys one product of this site at the price its HTTP 402 asks, paid with the x402 extension. Name it by entity_type and id (digits, as strings) with an optional view_mode, or by url (a path on this site). An optional input object is passed to the product. The catalog skill lists what is sold.',
      'tags' => ['x402', 'product', 'buy'],
      'examples' => [
        '{"skill": "x402.product", "entity_type": "node", "id": "7"}',
        '{"skill": "x402.product", "url": "/about"}',
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function price(array $message): ?array {
    [$entity, $message] = $this->resolve($message);
    return $this->products->price($entity, $message);
  }

  /**
   * {@inheritdoc}
   */
  public function resource(array $message): ?array {
    [$entity, $message] = $this->resolve($message);
    return $this->products->describe($entity, $message);
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $message, string $taskId, string $contextId): array {
    try {
      [$entity, $message] = $this->resolve($message);
    }
    catch (A2aError) {
      return ['state' => A2a::FAILED, 'parts' => [['text' => 'The request could not be completed.']]];
    }
    return $this->products->execute($entity, $message, $taskId, $contextId);
  }

  /**
   * The entity the message names, and the message to sell it with.
   *
   * @param array<string, mixed> $message
   *   The message, canonical.
   *
   * @return array{0: \Drupal\Core\Entity\ContentEntityInterface, 1: array<string, mixed>}
   *   The entity, and the message with the view mode the URL named, if any.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS: not a well-formed reference, or nothing sold there.
   */
  private function resolve(array $message): array {
    $data = Messages::data($message);
    $byUrl = array_key_exists('url', $data);
    $byId = array_key_exists('entity_type', $data) || array_key_exists('id', $data);
    if ($byUrl === $byId) {
      throw $this->invalid();
    }
    if ($byUrl) {
      [$entity, $mode] = $this->byUrl($data['url']);
      if ($mode !== NULL && !array_key_exists('view_mode', $data)) {
        $message = Messages::withData($message, ['view_mode' => $mode] + $data);
      }
      return [$entity, $message];
    }
    $type = $data['entity_type'] ?? NULL;
    $id = $data['id'] ?? NULL;
    if (!is_string($type) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $type) || !is_string($id) || !preg_match('/^[0-9]{1,18}$/', $id)) {
      throw $this->invalid();
    }
    return [$this->load($type, $id), $message];
  }

  /**
   * Loads an entity of a type that sells something.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS: the type sells nothing, or there is no such entity.
   */
  private function load(string $type, string $id): ContentEntityInterface {
    if (!isset($this->entityFieldManager->getFieldMapByFieldType('x402_price')[$type]) || !$this->entityTypeManager->hasDefinition($type)) {
      throw $this->invalid();
    }
    $entity = $this->entityTypeManager->getStorage($type)->load($id);
    return $entity instanceof ContentEntityInterface
      ? $this->entityRepository->getTranslationFromContext($entity)
      : throw $this->invalid();
  }

  /**
   * The entity a path of this site shows, through the router.
   *
   * Only a path (starting with one slash, no scheme, host, query or fragment)
   * is read, and only to learn which entity it is: nothing is requested.
   * Its canonical page, or the x402 route of one of its view modes.
   *
   * @return array{0: \Drupal\Core\Entity\ContentEntityInterface, 1: string|null}
   *   The entity, and the view mode when the path is a view mode's.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS: not a path of this site that shows a product.
   */
  private function byUrl(mixed $url): array {
    if (!is_string($url) || strlen($url) > 2048 || !preg_match('#^/(?!/)[^\\\\\x00-\x20\x7f?\#]*$#', $url)) {
      throw $this->invalid();
    }
    try {
      $match = $this->router->matchRequest(Request::create($url));
    }
    catch (\Exception) {
      throw $this->invalid();
    }
    $route = (string) ($match['_route'] ?? '');
    if ($route === 'x402_pay.entity') {
      $entity = $match['entity'] ?? NULL;
      $mode = (string) ($match['view_mode'] ?? '');
      $mode = $mode === '' ? NULL : $mode;
    }
    elseif (preg_match('/^entity\.([a-z0-9_]+)\.canonical$/', $route, $found)) {
      $entity = $match[$found[1]] ?? NULL;
      $mode = NULL;
    }
    else {
      throw $this->invalid();
    }
    if (!$entity instanceof ContentEntityInterface || !isset($this->entityFieldManager->getFieldMapByFieldType('x402_price')[$entity->getEntityTypeId()])) {
      throw $this->invalid();
    }
    return [$this->entityRepository->getTranslationFromContext($entity), $mode];
  }

  /**
   * The one answer for everything that cannot be bought.
   */
  private function invalid(): A2aError {
    return new A2aError('Invalid params', A2a::INVALID_PARAMS);
  }

}
