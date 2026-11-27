<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\Url;
use Drupal\key\KeyRepositoryInterface;
use Drupal\x402_pay\Delivery;
use Drupal\x402_pay\Facilitators;
use Drupal\x402_pay\Plugin\Field\FieldType\X402PriceItem;
use Psr\Log\LoggerInterface;
use Quebracho\X402\A2a;
use Quebracho\X402\A2aError;
use Quebracho\X402\A2aServer;
use Quebracho\X402\FacilitatorException;
use Quebracho\X402\Signer;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sells one product of an entity over A2A: what the x402_price field sells.
 *
 * A skill of any module can use it: look the entity up, then
 * price($entity, $message) and execute($entity, $message, ...). The offers
 * are the ones the HTTP 402 makes (Delivery::offers), after the same price
 * event; the delivery is Delivery::deliver(), the one the HTTP sale runs. The
 * visitor's own access holds: what it may not view is not offered, and says
 * nothing.
 *
 * The message's data part may carry `view_mode` (the product to buy; else
 * the one sold on the entity's own URL) and `input`, an object the delivery
 * receives as a JSON POST body.
 */
final class ProductSkill {

  /**
   * The most a delivery may weigh, in bytes: it travels in a task.
   */
  private const MAX_DELIVERY = 1048576;

  private const SELLERS = 'x402_pay_a2a_sellers';

  public function __construct(
    private readonly Delivery $delivery,
    private readonly Facilitators $facilitators,
    private readonly RequestStack $requests,
    private readonly KeyValueExpirableFactoryInterface $keyValue,
    private readonly KeyRepositoryInterface $keys,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * The offers for the product, as the 402 of its URL makes them.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity sold.
   * @param array<string, mixed> $message
   *   The agent's message, canonical.
   *
   * @return array<int, array<string, mixed>>
   *   The `accepts` list. Never NULL: what is free or denied is not sold
   *   here, it is refused.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS for what is not for sale to this visitor, the same
   *   answer whatever the reason; INTERNAL_ERROR when the site cannot sell.
   */
  public function price(EntityInterface $entity, array $message): array {
    [$entity, $item] = $this->product($entity, $message);
    $this->input($message);
    $url = $this->url($entity, $item);
    $request = $this->request($url);
    try {
      $quote = $this->delivery->quote($request, $entity, $item);
    }
    catch (\RuntimeException | \InvalidArgumentException $e) {
      throw $this->unavailable($entity, $e);
    }
    if ($quote->isDenied() || $quote->isFree()) {
      throw $this->invalid();
    }
    try {
      $offers = $this->delivery->offers($quote, $item);
      $seller = $quote->payTo() !== NULL ? $quote->seller() : $item->seller();
      $network = (string) $offers[0]['network'];
      // On Solana the buyer builds the transaction around the fee payer of
      // the facilitator that sponsors it, so the offer names it.
      if (str_starts_with($network, 'solana:') && empty($offers[0]['extra']['feePayer'])) {
        $feePayer = $this->facilitators->feePayer($network) ?? throw new FacilitatorException("it names no fee payer for $network");
        foreach ($offers as $i => $offer) {
          $offers[$i]['extra']['feePayer'] ??= $feePayer;
        }
      }
    }
    catch (\RuntimeException | \InvalidArgumentException $e) {
      throw $this->unavailable($entity, $e);
    }
    // The settling needs the seller's key (Circle's keyless proof) when the
    // payment comes back, in another request: remember which key owns the
    // address, never the key.
    $keyId = (string) $item->getFieldDefinition()->getSetting('key_id');
    if ($seller !== NULL && $quote->payTo() === NULL && $keyId !== '') {
      $this->keyValue->get(self::SELLERS)->setWithExpire(strtolower($seller->address()), $keyId, 86400);
    }
    return $offers;
  }

  /**
   * The resource a product is sold at: its URL, label and delivery type.
   *
   * Pure: it keeps nothing, so a skill can ask for the offer's resource
   * whenever it is asked, whatever was priced before.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity sold.
   * @param array<string, mixed> $message
   *   The agent's message, canonical.
   *
   * @return array<string, string>
   *   url, description and mimeType.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS: not for sale to this visitor; INTERNAL_ERROR when the
   *   site cannot price it.
   */
  public function describe(EntityInterface $entity, array $message): array {
    [$entity, $item] = $this->product($entity, $message);
    $url = $this->url($entity, $item);
    try {
      $quote = $this->delivery->quote($this->request($url), $entity, $item);
    }
    catch (\RuntimeException | \InvalidArgumentException $e) {
      throw $this->unavailable($entity, $e);
    }
    return [
      'url' => $url,
      'description' => mb_substr((string) $entity->label(), 0, 200),
      'mimeType' => $quote->mimeType(),
    ];
  }

  /**
   * Delivers the product: its view mode as markdown, or what a listener gives.
   *
   * Runs only once paid. Anything but a 2xx delivery fails the task, which is
   * not charged, and its body is not sent.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity sold.
   * @param array<string, mixed> $message
   *   The agent's original message, canonical.
   * @param string $taskId
   *   The task.
   * @param string $contextId
   *   The task's context.
   *
   * @return array<string, mixed>
   *   The answer for the A2A server.
   */
  public function execute(EntityInterface $entity, array $message, string $taskId, string $contextId): array {
    $failed = ['state' => A2a::FAILED, 'parts' => [['text' => A2aServer::FAILED_TEXT]]];
    try {
      [$entity, $item] = $this->product($entity, $message);
      $input = $this->input($message);
    }
    catch (A2aError) {
      // No longer for sale to this visitor since it was offered.
      return $failed;
    }
    $request = $this->request($this->url($entity, $item), $input);
    if ($this->delivery->quote($request, $entity, $item)->isDenied()) {
      return $failed;
    }
    $response = $this->delivery->deliver($request, $entity, $item);
    $body = $response->getContent();
    if (!$response->isSuccessful() || !is_string($body) || strlen($body) > self::MAX_DELIVERY || !mb_check_encoding($body, 'UTF-8')) {
      return $failed;
    }
    return [
      'state' => A2a::COMPLETED,
      'parts' => [['text' => 'The product is in the artifact.']],
      'artifacts' => [[
        'artifactId' => 'product',
        'name' => mb_substr((string) $entity->label(), 0, 200),
        'parts' => [$this->part($response, $body)],
      ],
      ],
    ];
  }

  /**
   * The key that signs for a seller's address, if a field's key owns it.
   *
   * @param string $payTo
   *   The address of an offer.
   */
  public function seller(string $payTo): ?Signer {
    $keyId = $this->keyValue->get(self::SELLERS)->get(strtolower($payTo));
    $value = is_string($keyId) ? trim((string) $this->keys->getKey($keyId)?->getKeyValue()) : '';
    if ($value === '') {
      return NULL;
    }
    try {
      $signer = new Signer($value);
    }
    catch (\InvalidArgumentException) {
      return NULL;
    }
    return strcasecmp($signer->address(), $payTo) === 0 ? $signer : NULL;
  }

  /**
   * The entity and the field item that sells what the message asks for.
   *
   * @return array{0: \Drupal\Core\Entity\FieldableEntityInterface, 1: \Drupal\x402_pay\Plugin\Field\FieldType\X402PriceItem}
   *   The entity and the item.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS: not viewable by the visitor, no such product.
   */
  private function product(EntityInterface $entity, array $message): array {
    $mode = Messages::data($message)['view_mode'] ?? NULL;
    if ($mode !== NULL && (!is_string($mode) || !preg_match('/^[a-z0-9_]{1,64}$/', $mode))) {
      throw $this->invalid();
    }
    if (!$entity instanceof FieldableEntityInterface || !$entity->access('view')) {
      throw $this->invalid();
    }
    $item = $mode !== NULL
      ? X402PriceItem::find($entity, $mode)
      : (X402PriceItem::find($entity) ?? X402PriceItem::all($entity)[0] ?? NULL);
    return [$entity, $item ?? throw $this->invalid()];
  }

  /**
   * The input the buyer gave the product, an object.
   *
   * @return array<string, mixed>|null
   *   NULL when there is none.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS: it is not an object.
   */
  private function input(array $message): ?array {
    $data = Messages::data($message);
    if (!array_key_exists('input', $data)) {
      return NULL;
    }
    // An empty object and an empty list decode the same.
    if (!is_array($data['input']) || ($data['input'] !== [] && array_is_list($data['input']))) {
      throw $this->invalid();
    }
    return $data['input'];
  }

  /**
   * The URL the product is sold at: the one its 402 is on.
   */
  private function url(FieldableEntityInterface $entity, X402PriceItem $item): string {
    $url = $item->isCanonical()
      ? $entity->toUrl('canonical', ['absolute' => TRUE])
      : Url::fromRoute('x402_pay.entity', [
        'entity_type' => $entity->getEntityTypeId(),
        'entity' => $entity->id(),
        'view_mode' => $item->viewMode(),
      ], ['absolute' => TRUE, 'language' => $entity->language()]);
    return $url->toString(TRUE)->getGeneratedUrl();
  }

  /**
   * The request the price and the delivery see: the product's URL.
   *
   * It carries the caller's address and user agent, and the input as a JSON
   * POST body, as a client of the HTTP product would send it.
   *
   * @param string $url
   *   The product's URL.
   * @param array<string, mixed>|null $input
   *   The buyer's input, if any.
   */
  private function request(string $url, ?array $input = NULL): Request {
    $current = $this->requests->getCurrentRequest();
    $server = [
      'REMOTE_ADDR' => $current?->server->get('REMOTE_ADDR', '127.0.0.1'),
      'HTTP_USER_AGENT' => $current?->headers->get('User-Agent', ''),
    ];
    if ($input === NULL) {
      return Request::create($url, 'GET', [], [], [], $server);
    }
    $server['CONTENT_TYPE'] = 'application/json';
    return Request::create($url, 'POST', [], [], [], $server, json_encode($input === [] ? new \stdClass() : $input, JSON_THROW_ON_ERROR));
  }

  /**
   * The part a delivery becomes: JSON as data, anything else as text.
   */
  private function part(Response $response, string $body): array {
    if (str_contains(strtolower((string) $response->headers->get('Content-Type')), 'json')) {
      $data = json_decode($body, TRUE, 32);
      if (is_array($data) && $data !== [] && !array_is_list($data)) {
        return ['data' => $data];
      }
    }
    return ['text' => $body];
  }

  /**
   * The answer when the site cannot sell: logged, never explained.
   */
  private function unavailable(EntityInterface $entity, \Throwable $e): A2aError {
    // A listener asked for what the sale cannot do, no usable seller, no fee
    // payer: the site's problem, which the agent is not told.
    $this->logger->error('Cannot sell @type @id over A2A: @message', [
      '@type' => $entity->getEntityTypeId(),
      '@id' => $entity->id(),
      '@message' => $e->getMessage(),
    ]);
    return new A2aError(A2a::INTERNAL_TEXT, A2a::INTERNAL_ERROR);
  }

  /**
   * The one answer for everything the agent may not buy, whatever the reason.
   */
  private function invalid(): A2aError {
    return new A2aError('Invalid params', A2a::INVALID_PARAMS);
  }

}
