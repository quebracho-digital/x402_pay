<?php

declare(strict_types=1);

namespace Drupal\x402_pay;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\x402_pay\Event\DeliveryEvent;
use Drupal\x402_pay\Event\PriceEvent;
use Drupal\x402_pay\Plugin\Field\FieldType\X402PriceItem;
use League\HTMLToMarkdown\HtmlConverter;
use Quebracho\X402\Bazaar;
use Quebracho\X402\Networks;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sells what an x402_price field offers: prices it, charges, hands it over.
 */
class Delivery {

  public function __construct(
    private readonly PaymentGate $gate,
    private readonly RendererInterface $renderer,
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly AccountInterface $currentUser,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Sells one product of an entity: 402, then the delivery once paid.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The buyer's request.
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity sold.
   * @param \Drupal\x402_pay\Plugin\Field\FieldType\X402PriceItem $item
   *   The field item that sells it.
   * @param bool $canonical
   *   Sold on the entity's own URL: that is the resource bought.
   */
  public function charge(Request $request, FieldableEntityInterface $entity, X402PriceItem $item, bool $canonical): Response {
    // Paying grants nothing beyond view access, whatever the route checked
    // (JSON:API's resource checks none).
    if (!$entity->access('view')) {
      return new JsonResponse(['error' => 'Not for sale to you'], 403);
    }
    try {
      $event = $this->quote($request, $entity, $item);
    }
    catch (\InvalidArgumentException $e) {
      // A listener asked for something the sale cannot do (a currency, a
      // network that does not exist): its mistake, not a reason to crash.
      $this->logger->error('Price event for @type @id: @message', [
        '@type' => $entity->getEntityTypeId(),
        '@id' => $entity->id(),
        '@message' => $e->getMessage(),
      ]);
      return new JsonResponse(['error' => 'Price unavailable'], 500);
    }
    if ($event->isDenied()) {
      return new JsonResponse(['error' => 'Not for sale to you'], 403);
    }
    // A sale announced as POST takes its input in the body: any other
    // method would pay (or get free) a delivery without it.
    if ($event->method() === 'POST' && !$request->isMethod('POST')) {
      return new JsonResponse(['error' => 'Call this with POST'], 405, ['Allow' => 'POST']);
    }
    $deliver = fn() => $this->deliver($request, $entity, $item);
    if ($event->isFree()) {
      return $deliver();
    }
    try {
      // The event's seller, or its address alone; else the field's.
      $seller = $event->payTo() !== NULL ? $event->seller() : $item->seller();
      $requirements = $this->offers($event, $item);
    }
    catch (\RuntimeException | \InvalidArgumentException $e) {
      $this->logger->error('Cannot sell @type @id: @message', [
        '@type' => $entity->getEntityTypeId(),
        '@id' => $entity->id(),
        '@message' => $e->getMessage(),
      ]);
      return new JsonResponse(['error' => 'Not for sale right now'], 503);
    }
    $url = $canonical
      ? $entity->toUrl('canonical', ['absolute' => TRUE])
      : Url::fromRoute('x402_pay.entity', [
        'entity_type' => $entity->getEntityTypeId(),
        'entity' => $entity->id(),
        'view_mode' => $item->viewMode(),
      ], ['absolute' => TRUE, 'language' => $entity->language()]);
    $resource = [
      'url' => $url->toString(TRUE)->getGeneratedUrl(),
      'description' => (string) $entity->label(),
      'mimeType' => $event->mimeType(),
      // For the log only (PaymentGate): not sent to the buyer.
      'entity_type' => $entity->getEntityTypeId(),
      'entity_id' => (string) $entity->id(),
    ];
    return $this->gate->handle($request, $requirements, $resource, $seller, $deliver, $this->extensions($event));
  }

  /**
   * The extensions this sale's 402 and catalogue item announce: `bazaar`.
   *
   * What a facilitator's discovery (CDP's Bazaar) reads to list the sale:
   * how it is called, what it takes (PriceEvent::setInput()) and what it
   * gives (the MIME type, PriceEvent::setOutput()). Empty with a release of
   * quebracho/x402 that has no Bazaar (before 0.8).
   *
   * @return array<string, array>
   *   Extensions by name.
   */
  public function extensions(PriceEvent $quote): array {
    if (!class_exists(Bazaar::class)) {
      return [];
    }
    $mime = strtolower(trim(explode(';', $quote->mimeType())[0]));
    $json = $mime === 'application/json' || str_ends_with($mime, '+json');
    [$kind, $subtype] = explode('/', $mime, 2) + [1 => ''];
    return Bazaar::http(
      $quote->method(),
      $quote->input(),
      $quote->inputExample(),
      $quote->output(),
      $quote->outputExample(),
      outputType: $json ? 'json' : 'text',
      outputFormat: !$json && $kind === 'text' && $subtype !== 'plain' && $subtype !== '' ? $subtype : NULL,
    );
  }

  /**
   * What this sale costs, to whom it is paid, or whether it is not for sale.
   *
   * The field's answer, after the price event. The sale and the catalogue
   * both ask here, so the catalogue announces what the sale will charge.
   * Given $cache, it collects what the listeners declared, even when one
   * of them throws.
   */
  public function quote(
    Request $request,
    FieldableEntityInterface $entity,
    X402PriceItem $item,
    ?CacheableMetadata $cache = NULL,
  ): PriceEvent {
    $event = new PriceEvent(
      $entity, $item, $item->viewMode(), $request, $this->currentUser, $item->prices(),
      $this->currentUser->hasPermission('access x402 content free'),
    );
    try {
      return $this->eventDispatcher->dispatch($event);
    }
    finally {
      // Also when a listener throws: what it declared before still counts.
      $cache?->addCacheableDependency($event);
    }
  }

  /**
   * The PaymentRequirements of a quote: one offer per currency it prices.
   *
   * The sale (the 402) and the catalogue both list these. A currency the
   * network does not take is left out, e.g. when a price event moves the sale
   * to a network without euros.
   *
   * @return list<array>
   *   The offers, the first being the main one.
   *
   * @throws \RuntimeException|\InvalidArgumentException
   *   No usable seller, a price the network cannot charge, or none of the
   *   quote's currencies is one the network takes.
   */
  public function offers(PriceEvent $quote, X402PriceItem $item): array {
    $network = $quote->network() ?? (string) $item->getFieldDefinition()->getSetting('network');
    $taken = Networks::currencies($network);
    $payTo = $quote->payTo() ?? $item->payTo();
    $offers = [];
    foreach ($quote->prices() as $currency => $amount) {
      if (!in_array($currency, $taken, TRUE)) {
        continue;
      }
      $offer = Networks::requirements($network, $amount, $payTo, $quote->timeout(), [], (string) $currency);
      if ($quote->settlesFirst()) {
        // Announced: a client must know its money moves before the delivery.
        $offer['extra']['paymentFlow'] = 'upfront';
      }
      $offers[] = $offer;
    }
    return $offers ?: throw new \InvalidArgumentException("The quote prices nothing in a currency $network takes.");
  }

  /**
   * The main PaymentRequirements of a quote: its first offer.
   *
   * @throws \RuntimeException|\InvalidArgumentException
   *   No usable seller, or a price the network cannot charge.
   */
  public function requirements(PriceEvent $quote, X402PriceItem $item): array {
    return $this->offers($quote, $item)[0];
  }

  /**
   * What is sold: whatever a DeliveryEvent subscriber answers, else markdown.
   *
   * Public API: charge() calls it once the payment is settled or the sale is
   * free, and other transports of the same sale (x402_pay_a2a) call it after
   * their own payment. It checks nothing: the caller has priced, charged and
   * checked access.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The buyer's request (a JSON POST when it brings input).
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity sold.
   * @param \Drupal\x402_pay\Plugin\Field\FieldType\X402PriceItem $item
   *   The field item that sells it.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The delivery: a subscriber's response, else the view mode as markdown.
   */
  public function deliver(Request $request, FieldableEntityInterface $entity, X402PriceItem $item): Response {
    $event = $this->eventDispatcher->dispatch(new DeliveryEvent($entity, $item, $item->viewMode(), $request));
    return $event->getResponse() ?? $this->markdown($entity, $item->viewMode());
  }

  /**
   * Where agents read the page a route shows as markdown, if it is free.
   *
   * The entity's own URL plus ".md" (MarkdownPathProcessor), in the page's
   * language, when the gate gives it free: nothing charges on that URL and
   * no field sells the page's view mode. Otherwise its x402 links announce
   * what is sold. What it depends on goes to $cacheability: the route, the
   * entity, and its price fields' settings (one may start charging).
   */
  public static function markdownUrl(RouteMatchInterface $routeMatch, ?CacheableMetadata $cacheability = NULL): ?string {
    $cacheability?->addCacheContexts(['route']);
    $entity = preg_match('/^entity\.(\w+)\.canonical$/', (string) $routeMatch->getRouteName(), $m) ? $routeMatch->getParameter($m[1]) : NULL;
    if (!$entity instanceof FieldableEntityInterface) {
      return NULL;
    }
    $cacheability?->addCacheableDependency($entity);
    foreach ($entity->getFieldDefinitions() as $definition) {
      if ($definition->getType() === 'x402_price') {
        $cacheability?->addCacheableDependency($definition);
      }
    }
    if (X402PriceItem::find($entity) || X402PriceItem::find($entity, 'full')) {
      return NULL;
    }
    // In the page's language: an entity not translated to it would link to
    // its own.
    $cacheability?->addCacheContexts(['languages:' . LanguageInterface::TYPE_URL]);
    $url = $entity->toUrl('canonical', ['language' => \Drupal::languageManager()->getCurrentLanguage(LanguageInterface::TYPE_URL)])->toString(TRUE);
    $cacheability?->addCacheableDependency($url);
    return $url->getGeneratedUrl() . '.md';
  }

  /**
   * What a field sells of an entity shown in a view mode, if anything.
   *
   * Sold in that mode, or in one drawn with the same display: a mode with no
   * display of its own falls back to the default one, so selling it sells
   * what any other mode falling back there shows.
   */
  public static function soldIn(FieldableEntityInterface $entity, string $viewMode): ?X402PriceItem {
    $shown = EntityViewDisplay::collectRenderDisplay($entity, $viewMode)->getMode();
    foreach (X402PriceItem::all($entity) as $item) {
      $mode = $item->viewMode();
      if ($mode === $viewMode || $mode === $shown || EntityViewDisplay::collectRenderDisplay($entity, $mode)->getMode() === $shown) {
        return $item;
      }
    }
    return NULL;
  }

  /**
   * The fields of a view mode as markdown, under the entity's label.
   *
   * Only what the site builder chose in that display: not the entity's
   * template, nor the fields a display cannot configure (a node's title,
   * author and date, which the template shows), nor the price itself.
   */
  public function markdown(FieldableEntityInterface $entity, string $viewMode): Response {
    return new Response($this->markdownText($entity, $viewMode), 200, ['Content-Type' => 'text/markdown; charset=utf-8']);
  }

  /**
   * The markdown of markdown(), as text: for pages that put it with more.
   *
   * What the render depends on (referenced entities, access per user) goes
   * to $cache: a cached page without it is shared or stale.
   */
  public function markdownText(FieldableEntityInterface $entity, string $viewMode, ?CacheableMetadata $cache = NULL): string {
    $build = EntityViewDisplay::collectRenderDisplay($entity, $viewMode)->build($entity);
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() === 'x402_price' || !$definition->isDisplayConfigurable('view')) {
        unset($build[$name]);
      }
    }
    $html = (string) $this->renderer->renderInIsolation($build);
    $cache?->addCacheableDependency(CacheableMetadata::createFromRenderArray($build));
    $body = (new HtmlConverter(['strip_tags' => TRUE, 'remove_nodes' => 'script style', 'hard_break' => TRUE]))->convert($html);
    // Field wrappers leave runs of blank (or space-only) lines: one is enough.
    $body = preg_replace('/\n(?:[ \t\x{a0}]*\n){2,}/u', "\n\n", $body);
    return trim('# ' . $entity->label() . "\n\n" . $body) . "\n";
  }

}
