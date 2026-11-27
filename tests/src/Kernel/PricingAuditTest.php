<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Kernel;

use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\x402_pay\Event\PriceEvent;
use Drupal\x402_pay\Plugin\Field\FieldType\X402PriceItem;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Quebracho\X402\Networks;
use Quebracho\X402\PaymentHeaders;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the audits of the multicurrency work found, as tests.
 */
#[Group('x402_pay')]
#[RunTestsInSeparateProcesses]
final class PricingAuditTest extends KernelTestBase {

  private const KEY = '0xac0974bec39a17e36ba4a6b4d238ff944bacb478cbed5efcae784d7bf4f2ff80';
  private const EURC = '0xbEf5f6d51CB62b58e6A8f77868681825C6fe21c1';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'x402_pay',
    'key',
    'entity_test',
    'field',
    'user',
    'system',
    'text',
    'filter',
  ];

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
    FieldStorageConfig::create([
      'field_name' => 'field_price',
      'entity_type' => 'entity_test',
      'type' => 'x402_price',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_price',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'settings' => [
        'network' => 'eip155:5042',
        'key_id' => 'seller',
        'amount' => '1.00',
        'currencies' => [Networks::USD, Networks::EUR],
        'amounts' => [Networks::EUR => '0.92'],
        'view_mode' => 'full',
        'canonical' => TRUE,
      ],
    ])->save();
    EntityViewMode::create([
      'id' => 'entity_test.full',
      'label' => 'Full',
      'targetEntityType' => 'entity_test',
    ])->save();
    EntityTest::create(['name' => 'Report', 'field_price' => ['enabled' => 1]])->save();
  }

  /**
   * Handles a GET request through the kernel.
   */
  private function get(string $path): Response {
    return $this->container->get('http_kernel')->handle(Request::create($path));
  }

  /**
   * The offers' assets of the product's 402.
   */
  private function assets(): array {
    $response = $this->get('/x402/entity_test/1');
    $this->assertSame(402, $response->getStatusCode(), $response->getContent());
    $required = PaymentHeaders::decode($response->headers->get(PaymentHeaders::REQUIRED));
    return array_column($required['accepts'], 'asset');
  }

  /**
   * Adds a price event listener.
   */
  private function listen(callable $listener): void {
    $this->container->get('event_dispatcher')->addListener(PriceEvent::class, $listener);
  }

  /**
   * The event is still built with a dollar price, as before multicurrency.
   */
  public function testTheEventStillTakesDollarPrice(): void {
    $entity = EntityTest::load(1);
    $event = new PriceEvent(
      $entity,
      X402PriceItem::find($entity),
      'full',
      Request::create('/'),
      new AnonymousUserSession(),
      '0.01',
      FALSE,
    );
    $this->assertSame([Networks::USD => '0.01'], $event->prices());
    $this->assertSame('0.01', $event->price());
  }

  /**
   * Setting only the euro price withdraws the dollar one it did not set.
   *
   * The same rule as setPrice(): a listener that names prices names all
   * that stay on sale.
   */
  public function testSettingOnlyEurosWithdrawsDollars(): void {
    $this->listen(fn(PriceEvent $e) => $e->setPriceIn(Networks::EUR, '1.50'));
    $this->assertSame([self::EURC], $this->assets());
  }

  /**
   * An empty or zero price is the listener's mistake, never a free sale.
   *
   * MakeFree() says free; a computed zero says a bug.
   */
  public function testAnEmptyOrZeroPriceIsRefused(): void {
    foreach (['', '0', '0.000000'] as $bad) {
      $event = NULL;
      $this->listen(function (PriceEvent $e) use (&$event): void {
        $event = $e;
      });
      $this->get('/x402/entity_test/1');
      try {
        $event->setPrice($bad);
        $this->fail("setPrice('$bad') was taken");
      }
      catch (\InvalidArgumentException) {
        $this->assertSame([Networks::USD => '1.00', Networks::EUR => '0.92'], $event->prices());
      }
    }
  }

  /**
   * An entity's own euro price of zero fails validation, not the sale.
   */
  public function testZeroOwnEuroPriceFailsValidation(): void {
    $entity = EntityTest::load(1);
    foreach (['0', '0.0', '0.000000'] as $zero) {
      $entity->set('field_price', ['enabled' => 1, 'amount' => '1', 'amount_eur' => $zero]);
      $this->assertGreaterThan(0, $entity->validate()->count(), $zero);
    }
  }

  /**
   * The gate needs at least one offer.
   */
  public function testTheGateNeedsAnOffer(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->container->get('x402_pay.gate')->handle(
      Request::create('https://example.com/a'),
      [],
      ['url' => 'https://example.com/a'],
      NULL,
      fn() => new Response('paid'),
    );
  }

}
