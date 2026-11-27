<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Kernel;

use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\Core\Session\AccountInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\x402_pay\Event\PriceEvent;
use Drupal\x402_pay\Facilitators;
use Drupal\x402_pay\Plugin\Field\FieldType\X402PriceItem;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Quebracho\X402\EvmExact;
use Quebracho\X402\Facilitator;
use Quebracho\X402\Networks;
use Quebracho\X402\PaymentHeaders;
use Quebracho\X402\Signer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One price per currency: USDC and EURC on Arc mainnet (decided 2026-11-27).
 *
 * The seller ticks the currencies a price field takes and enters an amount
 * for each; the 402 offers one `accepts` per ticked currency. No exchange
 * rate: a price in euros is paid in EURC, one in dollars in USDC.
 */
#[Group('x402_pay')]
#[RunTestsInSeparateProcesses]
final class MulticurrencyTest extends KernelTestBase {

  private const KEY = '0xac0974bec39a17e36ba4a6b4d238ff944bacb478cbed5efcae784d7bf4f2ff80';
  private const PAY_TO = '0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266';
  private const ARC = 'eip155:5042';
  private const USDC = '0x3600000000000000000000000000000000000000';
  private const EURC = '0xbEf5f6d51CB62b58e6A8f77868681825C6fe21c1';
  private const TX = '0x2189f224626f989efef1c28f8f72a6ea205805f7394313139ddc2f51b027674d';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['x402_pay', 'key', 'entity_test', 'field', 'user', 'system', 'text', 'filter'];

  /**
   * The price field.
   */
  private FieldConfig $field;

  /**
   * What the facilitator was asked to settle.
   *
   * @var list<array>
   */
  private array $settled = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('user');
    $this->installSchema('x402_pay', ['x402_pay_log', 'x402_pay_claim']);
    $this->installConfig(['system', 'x402_pay']);
    Role::create(['id' => AccountInterface::ANONYMOUS_ROLE, 'label' => 'Anonymous'])
      ->grantPermission('view test entity')
      ->save();
    Key::create([
      'id' => 'seller',
      'label' => 'Seller',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => self::KEY],
    ])->save();
    FieldStorageConfig::create(['field_name' => 'field_price', 'entity_type' => 'entity_test', 'type' => 'x402_price'])->save();
    $this->field = FieldConfig::create([
      'field_name' => 'field_price',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'settings' => [
        'network' => self::ARC,
        'key_id' => 'seller',
        'amount' => '1.00',
        'currencies' => [Networks::USD, Networks::EUR],
        'amounts' => [Networks::EUR => '0.92'],
        'view_mode' => 'full',
        'canonical' => TRUE,
      ],
    ]);
    $this->field->save();
    EntityViewMode::create(['id' => 'entity_test.full', 'label' => 'Full', 'targetEntityType' => 'entity_test'])->save();
    EntityTest::create(['name' => 'Report', 'field_price' => ['enabled' => 1, 'amount' => '5', 'amount_eur' => '4.60']])->save();
  }

  /**
   * The field as it is stored now.
   */
  private function item(): X402PriceItem {
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
    \Drupal::entityTypeManager()->getStorage('entity_test')->resetCache();
    return X402PriceItem::find(EntityTest::load(1));
  }

  /**
   * Handles a GET request through the kernel.
   */
  private function get(string $path, array $headers = []): Response {
    $request = Request::create($path);
    foreach ($headers as $name => $value) {
      $request->headers->set($name, $value);
    }
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * The PaymentRequired of a path.
   */
  private function required(string $path = '/x402/entity_test/1'): array {
    $response = $this->get($path);
    $this->assertSame(402, $response->getStatusCode(), $response->getContent());
    return PaymentHeaders::decode($response->headers->get(PaymentHeaders::REQUIRED));
  }

  /**
   * A facilitator that settles everything and remembers what.
   */
  private function facilitator(): void {
    $facilitator = $this->createMock(Facilitator::class);
    $facilitator->method('verify')->willReturn([
      'isValid' => TRUE,
      'payer' => '0x857b06519E91e3A54538791bDbb0E22373e36b66',
    ]);
    $facilitator->method('settle')->willReturnCallback(function (array $payment, array $req): array {
      $this->settled[] = $req;
      return [
        'success' => TRUE,
        'transaction' => self::TX,
        'network' => $req['network'],
        'payer' => '0x857b06519E91e3A54538791bDbb0E22373e36b66',
      ];
    });
    $facilitators = $this->createMock(Facilitators::class);
    $facilitators->method('for')->willReturn($facilitator);
    $this->container->set('x402_pay.facilitators', $facilitators);
  }

  /**
   * Pays one of the offers, signed for real.
   */
  private function pay(array $required, int $offer): Response {
    $buyer = new EvmExact(new Signer('0x5de4111afa1a4b94908f83103eb1f1706367c2e68ca870fc3fb9a804cdab365a'));
    return $this->get('/x402/entity_test/1', [PaymentHeaders::SIGNATURE => PaymentHeaders::encode($buyer->pay($required, $required['accepts'][$offer]))]);
  }

  /**
   * A new field takes dollars only, as every field did before.
   */
  public function testNewFieldTakesDollarsOnly(): void {
    $settings = X402PriceItem::defaultFieldSettings();
    $this->assertSame([Networks::USD], $settings['currencies']);
    $this->assertSame([], $settings['amounts']);
  }

  /**
   * The 402 offers one entry per ticked currency, at its own price.
   */
  public function testThe402OffersEachCurrencyAtItsOwnPrice(): void {
    $accepts = $this->required()['accepts'];
    $this->assertSame([self::USDC, self::EURC], array_column($accepts, 'asset'));
    $this->assertSame(['1000000', '920000'], array_column($accepts, 'amount'));
    $this->assertSame('EURC', $accepts[1]['extra']['name']);
  }

  /**
   * The item says its prices by currency.
   */
  public function testTheItemSaysItsPricesByCurrency(): void {
    $this->assertSame([Networks::USD => '1.00', Networks::EUR => '0.92'], $this->item()->prices());
    $this->assertCount(2, $this->item()->offers());
    // The one-offer method keeps its meaning: the first currency.
    $this->assertSame(self::USDC, $this->item()->requirements()['asset']);
  }

  /**
   * Only euros: one offer, in EURC.
   */
  public function testOnlyEuros(): void {
    $this->field->setSetting('currencies', [Networks::EUR])->save();
    $accepts = $this->required()['accepts'];
    $this->assertCount(1, $accepts);
    $this->assertSame(self::EURC, $accepts[0]['asset']);
  }

  /**
   * An entity's own prices win, one per currency, when override is allowed.
   */
  public function testTheEntityOwnPricesWinPerCurrency(): void {
    $this->field->setSetting('allow_override', TRUE)->save();
    $this->assertSame([Networks::USD => '5', Networks::EUR => '4.60'], $this->item()->prices());
    $this->assertSame(['5000000', '4600000'], array_column($this->required()['accepts'], 'amount'));
  }

  /**
   * An entity's own dollar price keeps the field's euro price.
   *
   * The entity has no euro price of its own.
   */
  public function testMissingOwnPriceFallsBackToTheFieldsForThatCurrency(): void {
    $this->field->setSetting('allow_override', TRUE)->save();
    EntityTest::load(1)->set('field_price', ['enabled' => 1, 'amount' => '5', 'amount_eur' => ''])->save();
    $this->assertSame([Networks::USD => '5', Networks::EUR => '0.92'], $this->item()->prices());
  }

  /**
   * A euro amount that is not a plain decimal is refused by validation.
   */
  public function testAnOwnEuroPriceIsValidated(): void {
    $entity = EntityTest::load(1);
    foreach (['1e3', '-1', '0.1234567', '1,5', ' 1', '<b>1</b>'] as $bad) {
      $entity->set('field_price', ['enabled' => 1, 'amount' => '5', 'amount_eur' => $bad]);
      $this->assertGreaterThan(0, $entity->validate()->count(), $bad);
    }
  }

  /**
   * A payment in euros settles on EURC and is logged with its token.
   */
  public function testPaymentInEurosSettlesOnEurcAndIsLoggedWithItsToken(): void {
    $this->facilitator();
    $response = $this->pay($this->required(), 1);
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $this->assertSame(self::EURC, $this->settled[0]['asset']);
    $row = \Drupal::database()->select('x402_pay_log', 'l')->fields('l')->execute()->fetchAssoc();
    $this->assertSame(strtolower(self::EURC), strtolower((string) $row['asset']));
    $this->assertSame('920000', $row['amount']);
  }

  /**
   * A payment in dollars is logged with USDC.
   */
  public function testPaymentInDollarsIsLoggedWithUsdc(): void {
    $this->facilitator();
    $this->pay($this->required(), 0);
    $row = \Drupal::database()->select('x402_pay_log', 'l')->fields('l')->execute()->fetchAssoc();
    $this->assertSame(strtolower(self::USDC), strtolower((string) $row['asset']));
  }

  /**
   * A euro signature for less than the euro price is refused.
   */
  public function testAnEuroPaymentBelowTheEuroPriceIsRefused(): void {
    $this->facilitator();
    $required = $this->required();
    $required['accepts'][1]['amount'] = '1';
    $this->assertSame(402, $this->pay($required, 1)->getStatusCode());
    $this->assertSame([], $this->settled);
  }

  /**
   * A price event that changes the dollar price withdraws a euro price.
   *
   * The euro price is one the event did not set.
   *
   * Otherwise a discount (or a surcharge) in dollars would leave the old
   * euro price on sale.
   */
  public function testPriceEventChangingDollarsWithdrawsEurosItDidNotSet(): void {
    $this->container->get('event_dispatcher')->addListener(PriceEvent::class, fn(PriceEvent $e) => $e->setPrice('2.00'));
    $accepts = $this->required()['accepts'];
    $this->assertSame([self::USDC], array_column($accepts, 'asset'));
    $this->assertSame('2000000', $accepts[0]['amount']);
  }

  /**
   * A price event can set the price in each currency.
   */
  public function testPriceEventCanSetEachCurrency(): void {
    $this->container->get('event_dispatcher')->addListener(PriceEvent::class, function (PriceEvent $e): void {
      $e->setPrice('2.00');
      $e->setPriceIn(Networks::EUR, '1.84');
    });
    $this->assertSame(['2000000', '1840000'], array_column($this->required()['accepts'], 'amount'));
  }

  /**
   * The price event says the prices it was given.
   */
  public function testThePriceEventKnowsEveryPrice(): void {
    $seen = NULL;
    $this->container->get('event_dispatcher')->addListener(PriceEvent::class, function (PriceEvent $e) use (&$seen): void {
      $seen = $e->prices();
    });
    $this->required();
    $this->assertSame([Networks::USD => '1.00', Networks::EUR => '0.92'], $seen);
  }

  /**
   * Setting a price in a currency the network does not take is a mistake.
   *
   * The mistake is the caller's.
   */
  public function testPriceEventCannotSetAnUnknownCurrency(): void {
    $this->container->get('event_dispatcher')->addListener(PriceEvent::class, fn(PriceEvent $e) => $e->setPriceIn('BTC', '1'));
    $this->assertSame(500, $this->get('/x402/entity_test/1')->getStatusCode());
  }

  /**
   * Moving the sale to a network without euros keeps only the dollar offer.
   */
  public function testMovingToAnotherNetworkWithoutEurosKeepsOnlyDollars(): void {
    $this->container->get('event_dispatcher')->addListener(
      PriceEvent::class,
      fn(PriceEvent $e) => $e->setNetwork('eip155:84532'),
    );
    $accepts = $this->required()['accepts'];
    $this->assertCount(1, $accepts);
    $this->assertSame('eip155:84532', $accepts[0]['network']);
  }

  /**
   * Field settings that tick euros on a network without them are refused.
   */
  public function testEurosOnNetworkWithoutThemAreSettingsError(): void {
    $errors = X402PriceItem::currencyErrors([
      'network' => 'eip155:5042002',
      'currencies' => [Networks::USD, Networks::EUR],
      'amount' => '1',
      'amounts' => [Networks::EUR => '1'],
    ]);
    $this->assertNotEmpty($errors);
    $this->assertSame([], X402PriceItem::currencyErrors([
      'network' => self::ARC,
      'currencies' => [Networks::USD, Networks::EUR],
      'amount' => '1',
      'amounts' => [Networks::EUR => '1'],
    ]));
  }

  /**
   * A ticked currency without an amount, or none ticked, is refused.
   */
  public function testEachTickedCurrencyNeedsAnAmount(): void {
    $this->assertNotEmpty(X402PriceItem::currencyErrors([
      'network' => self::ARC,
      'currencies' => [Networks::EUR],
      'amount' => '1',
      'amounts' => [],
    ]));
    $this->assertNotEmpty(X402PriceItem::currencyErrors([
      'network' => self::ARC,
      'currencies' => [],
      'amount' => '1',
      'amounts' => [],
    ]));
    $this->assertNotEmpty(X402PriceItem::currencyErrors([
      'network' => self::ARC,
      'currencies' => ['XXX'],
      'amount' => '1',
      'amounts' => [],
    ]));
  }

  /**
   * The formatter shows every price.
   */
  public function testTheFormatterShowsEveryPrice(): void {
    $build = \Drupal::service('entity_type.manager')->getViewBuilder('entity_test')->viewField(EntityTest::load(1)->get('field_price'), ['type' => 'x402_price_default']);
    $text = (string) \Drupal::service('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('USD 1.00', $text);
    $this->assertStringContainsString('EUR 0.92', $text);
  }

  /**
   * The discovery catalogue lists every offer.
   */
  public function testTheCatalogueListsEveryOffer(): void {
    $response = $this->get('/x402/discovery');
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $items = json_decode($response->getContent(), TRUE)['items'];
    $this->assertSame([self::USDC, self::EURC], array_column($items[0]['accepts'], 'asset'));
  }

}
