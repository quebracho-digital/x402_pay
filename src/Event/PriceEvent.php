<?php

declare(strict_types=1);

namespace Drupal\x402_pay\Event;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyTrait;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\x402_pay\Plugin\Field\FieldType\X402PriceItem;
use Quebracho\X402\Networks;
use Quebracho\X402\Signer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Before charging: the price, the seller and what the buyer gets.
 *
 * Change the price, make it free, or deny it; choose who is paid and say
 * what the buyer gets.
 *
 * Dispatched on every sale, with the whole context: the entity (already in
 * the request's language), what is sold (the view mode), who asks and how.
 * Starts at the field's price, free for those with "access x402 content
 * free". The field says what is sold; this says what it costs right now.
 *
 * A listener whose answer varies by more than the user's permissions says
 * so with addCacheContexts(), addCacheTags() or mergeCacheMaxAge(), so that
 * cached responses built from the price, like the catalogue, vary with it.
 */
final class PriceEvent extends Event implements RefinableCacheableDependencyInterface {

  use RefinableCacheableDependencyTrait;

  /**
   * Whether the sale was refused.
   */
  private bool $denied = FALSE;

  /**
   * The wallet paid, or NULL for the field's key.
   */
  private ?Signer $seller = NULL;

  /**
   * The address paid when no key here signs for it.
   */
  private ?string $payTo = NULL;

  /**
   * What the buyer gets, as a MIME type.
   */
  private string $mimeType = 'text/markdown';

  /**
   * The HTTP method a buyer calls the resource with, as catalogued.
   */
  private string $method = 'GET';

  /**
   * What the buyer sends, as a JSON Schema, and an example of it.
   */
  private ?array $input = NULL;

  /**
   * An input that fits $input.
   */
  private mixed $inputExample = NULL;

  /**
   * What the buyer gets back, as a JSON Schema, and an example of it.
   */
  private ?array $output = NULL;

  /**
   * An answer that fits $output.
   */
  private mixed $outputExample = NULL;

  /**
   * How long the buyer's payment stays valid, in seconds.
   */
  private int $timeout = Networks::TIMEOUT;

  /**
   * The network sold on, or NULL for the field's.
   */
  private ?string $network = NULL;

  /**
   * Whether the payment settles before the delivery (x402's `upfront`).
   */
  private bool $settleFirst = FALSE;

  /**
   * The currencies a listener set with setPriceIn() or setPrice().
   *
   * @var array<string, true>
   */
  private array $explicit = [];

  public function __construct(
    public readonly FieldableEntityInterface $entity,
    public readonly X402PriceItem $item,
    public readonly string $viewMode,
    public readonly Request $request,
    public readonly AccountInterface $account,
    string|array $price,
    private bool $free,
  ) {
    // A string is the dollar price, as the event was built before
    // multicurrency.
    $this->prices = is_array($price) ? $price : [Networks::USD => $price];
  }

  /**
   * Every price, by currency.
   *
   * @var array<string, string>
   */
  private array $prices;

  /**
   * The price in dollars, e.g. "0.01"; empty when the field sells no dollars.
   */
  public function price(): string {
    return $this->prices[Networks::USD] ?? '';
  }

  /**
   * Every price, by currency: the field's, as the listeners left them.
   *
   * @return array<string, string>
   *   Currency (USD, EUR) => amount in that currency, e.g. "0.92".
   */
  public function prices(): array {
    return $this->prices;
  }

  /**
   * Charges this price in dollars, e.g. "0.01", even if it was free.
   *
   * Once a listener names prices, only the currencies named in this event
   * stay on sale: the prices in other currencies the field had are withdrawn
   * unless a listener set them with setPriceIn(). A discount in dollars must
   * not leave the old price in euros on sale.
   *
   * @throws \InvalidArgumentException
   *   An empty, malformed or zero price: a bug of the listener, never a free
   *   sale (makeFree() says free).
   */
  public function setPrice(string $usd): void {
    $this->setPriceIn(Networks::USD, $usd);
  }

  /**
   * Charges this price in a currency, e.g. EUR "0.92", even if it was free.
   *
   * Nothing is converted: the buyer pays this amount in that currency's token.
   * A currency the network does not take is left out of the 402 when it is
   * built. The same rule as setPrice(): once a listener names prices, only
   * the currencies named in this event stay on sale.
   *
   * @throws \InvalidArgumentException
   *   A currency Networks does not list, or an empty, malformed or zero
   *   amount (never a free sale: makeFree() says free).
   */
  public function setPriceIn(string $currency, string $amount): void {
    if (!in_array($currency, Networks::CURRENCIES, TRUE)) {
      throw new \InvalidArgumentException("Unknown currency $currency.");
    }
    // Strict: at most the token's 6 decimals, above zero.
    Networks::atomic($amount, 6);
    $this->prices = array_intersect_key($this->prices, $this->explicit);
    $this->prices[$currency] = $amount;
    $this->explicit[$currency] = TRUE;
    // In the order of Networks::CURRENCIES: the first one is the main offer.
    $this->prices = array_replace(array_intersect_key(array_flip(Networks::CURRENCIES), $this->prices), $this->prices);
    $this->free = FALSE;
  }

  /**
   * Whether this sale costs nothing.
   */
  public function isFree(): bool {
    return $this->free;
  }

  /**
   * Delivers without charging.
   */
  public function makeFree(): void {
    $this->free = TRUE;
  }

  /**
   * Whether this sale was refused.
   */
  public function isDenied(): bool {
    return $this->denied;
  }

  /**
   * Refuses the sale: the buyer gets a 403; later listeners are skipped.
   */
  public function deny(): void {
    $this->denied = TRUE;
    $this->stopPropagation();
  }

  /**
   * The seller's key, when not the field's: one seller per entity.
   *
   * The money goes to this key's address; it signs the facilitator's proof.
   */
  public function setSeller(Signer $seller): void {
    $this->seller = $seller;
    $this->payTo = NULL;
  }

  /**
   * The seller's address alone, when not the field's.
   *
   * A wallet whose key is not on this site. Needs a Circle API key (the
   * keyless trial signs each sale with the seller key).
   */
  public function setPayTo(string $address): void {
    // Base58 (Solana) is kept as is; checksumming is EVM's.
    $this->payTo = X402PriceItem::isSolanaAddress($address) ? $address : Signer::checksum($address);
    $this->seller = NULL;
  }

  /**
   * The key of the wallet paid.
   *
   * NULL for the field's, or for an address set alone.
   */
  public function seller(): ?Signer {
    return $this->seller;
  }

  /**
   * The address paid for this sale, or NULL for the field's.
   */
  public function payTo(): ?string {
    return $this->payTo ?? $this->seller?->address();
  }

  /**
   * Says what the buyer gets, announced in the 402.
   *
   * Markdown unless delivered otherwise (see DeliveryEvent).
   */
  public function setMimeType(string $mimeType): void {
    $this->mimeType = $mimeType;
  }

  /**
   * What the buyer gets, as a MIME type.
   */
  public function mimeType(): string {
    return $this->mimeType;
  }

  /**
   * Says how a buyer calls the resource, announced in the discovery catalogue.
   *
   * GET unless the sale needs a body (a service that takes input: POST).
   *
   * @throws \InvalidArgumentException
   *   For any other method: the sale answers GET and POST only.
   */
  public function setMethod(string $method): void {
    $method = strtoupper($method);
    if (!in_array($method, ['GET', 'POST'], TRUE)) {
      throw new \InvalidArgumentException("A sale is called with GET or POST, not $method.");
    }
    $this->method = $method;
  }

  /**
   * The HTTP method a buyer calls the resource with.
   */
  public function method(): string {
    return $this->method;
  }

  /**
   * Says what the buyer sends: announced in the 402 and the catalogue.
   *
   * The `bazaar` extension a facilitator's discovery (CDP's Bazaar) reads:
   * the body of a POST sale, as a JSON Schema, and an example call. An
   * example that does not fit the schema is left out, with the schema, so
   * the announcement never contradicts itself.
   *
   * @param array $schema
   *   JSON Schema of the body (POST) or of the query parameters (GET).
   * @param mixed $example
   *   An input that fits it, e.g. ['url' => 'https://example.com'].
   */
  public function setInput(array $schema, mixed $example = NULL): void {
    $this->input = $schema;
    $this->inputExample = $example;
  }

  /**
   * What the buyer sends, as a JSON Schema, or NULL when not said.
   */
  public function input(): ?array {
    return $this->input;
  }

  /**
   * An example of what the buyer sends, or NULL.
   */
  public function inputExample(): mixed {
    return $this->inputExample;
  }

  /**
   * Says what the buyer gets back, as a JSON Schema and an example.
   *
   * @param array $schema
   *   JSON Schema of the answer.
   * @param mixed $example
   *   An answer that fits it.
   */
  public function setOutput(array $schema, mixed $example = NULL): void {
    $this->output = $schema;
    $this->outputExample = $example;
  }

  /**
   * What the buyer gets back, as a JSON Schema, or NULL when not said.
   */
  public function output(): ?array {
    return $this->output;
  }

  /**
   * An example of the answer, or NULL.
   */
  public function outputExample(): mixed {
    return $this->outputExample;
  }

  /**
   * How long the buyer's payment stays valid, in seconds.
   *
   * Settling happens after the delivery, so a slow product (a model reading
   * a long document) needs more than the default, or the buyer's signature
   * expires while the seller works and the sale fails.
   */
  public function setTimeout(int $seconds): void {
    $this->timeout = $seconds;
  }

  /**
   * How long the buyer's payment stays valid, in seconds.
   */
  public function timeout(): int {
    return $this->timeout;
  }

  /**
   * Sells on another network than the field's: one of Networks::all().
   *
   * On Solana, pay an address (setPayTo()): no key here settles there.
   *
   * @throws \InvalidArgumentException
   *   A network Networks does not list.
   */
  public function setNetwork(string $network): void {
    $this->network = isset(Networks::all()[$network]) ? $network : throw new \InvalidArgumentException("Unknown network $network.");
  }

  /**
   * The network sold on, or NULL for the field's.
   */
  public function network(): ?string {
    return $this->network;
  }

  /**
   * Settles the payment first, then delivers: x402's `upfront` flow.
   *
   * For a delivery that outlives the buyer's payment, e.g. a slow product
   * on Solana, whose payment dies with its blockhash (~60–90 s) whatever
   * the timeout says. The buyer pays even if the delivery then fails: check
   * the input before (a 4xx at the door costs nothing), and refund by hand
   * what the log shows settled with a failed delivery.
   */
  public function settleFirst(): void {
    $this->settleFirst = TRUE;
  }

  /**
   * Whether the payment settles before the delivery.
   */
  public function settlesFirst(): bool {
    return $this->settleFirst;
  }

}
