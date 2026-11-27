<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay_a2a\Kernel;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\Core\Session\AccountInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\key\Entity\Key;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\x402_pay\Delivery;
use Drupal\x402_pay\Event\DeliveryEvent;
use Drupal\x402_pay\Event\PriceEvent;
use Drupal\x402_pay\Facilitators;
use Drupal\x402_pay_a2a\ProductSkill;
use Drupal\x402_pay_a2a\SkillInterface;
use Drupal\x402_pay_a2a\SkillProviderInterface;
use Drupal\x402_pay_a2a\TaskStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Quebracho\X402\A2a;
use Quebracho\X402\A2aTaskStore;
use Quebracho\X402\EvmExact;
use Quebracho\X402\Facilitator;
use Quebracho\X402\Networks;
use Quebracho\X402\Signer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A2A with the x402 extension for a Drupal site: the agent card and /a2a.
 *
 * Two skills come with the module: x402.catalog (free: what the site sells,
 * as /x402/discovery lists it) and x402.product (buy one product: an
 * entity's view mode, at the price its 402 asks). Other modules add skills
 * as services tagged x402_pay_a2a.skill. Drupal's access checks hold: an
 * agent gets nothing over A2A it could not get over HTTP.
 */
#[Group('x402_pay')]
#[RunTestsInSeparateProcesses]
final class A2aEndpointTest extends KernelTestBase {

  private const KEY = '0xac0974bec39a17e36ba4a6b4d238ff944bacb478cbed5efcae784d7bf4f2ff80';
  private const PAY_TO = '0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266';
  private const TX = '0x2189f224626f989efef1c28f8f72a6ea205805f7394313139ddc2f51b027674d';
  private const BUYER = '0x5de4111afa1a4b94908f83103eb1f1706367c2e68ca870fc3fb9a804cdab365a';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'x402_pay',
    'x402_pay_a2a',
    'key',
    'entity_test',
    'field',
    'user',
    'system',
    'text',
    'filter',
  ];

  /**
   * How many times the facilitator settled.
   */
  private int $settles = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('user');
    $this->installSchema('x402_pay', ['x402_pay_log', 'x402_pay_claim']);
    $this->installConfig(['system', 'x402_pay', 'x402_pay_a2a']);
    $this->config('system.site')->set('name', 'Test market')->save();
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
    FieldConfig::create([
      'field_name' => 'field_price',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'settings' => ['amount' => '0.01', 'key_id' => 'seller', 'view_mode' => 'full', 'canonical' => TRUE],
    ])->save();
    EntityViewMode::create(['id' => 'entity_test.full', 'label' => 'Full', 'targetEntityType' => 'entity_test'])->save();
    EntityTest::create(['name' => 'Terms of X', 'field_price' => ['enabled' => 1]])->save();
    EntityTest::create(['name' => 'Free page'])->save();

    $facilitator = $this->createMock(Facilitator::class);
    $facilitator->method('verify')->willReturn([
      'isValid' => TRUE,
      'payer' => '0x857b06519E91e3A54538791bDbb0E22373e36b66',
    ]);
    $facilitator->method('settle')->willReturnCallback(function (array $payment, array $req): array {
      ++$this->settles;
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
   * Handles a request through the kernel.
   */
  private function handle(Request $request): Response {
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * A JSON-RPC call to /a2a; returns the decoded answer.
   */
  private function rpc(string $method, array $params, bool $activated = TRUE, string $version = A2a::V03): array {
    $request = Request::create('/a2a', 'POST', content: json_encode([
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => $method,
      'params' => $params,
    ]));
    $request->headers->set('Content-Type', 'application/json');
    if ($activated) {
      $request->headers->set('X-A2A-Extensions', A2a::EXTENSION_V02);
    }
    if ($version === A2a::V10) {
      $request->headers->set('A2A-Version', '1.0');
    }
    $response = $this->handle($request);
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
    return json_decode($response->getContent(), TRUE);
  }

  /**
   * Asks for a skill with a data part.
   */
  private function ask(array $data, bool $activated = TRUE): array {
    return $this->rpc('message/send', [
      'message' => [
        'kind' => 'message',
        'role' => 'user',
        'messageId' => 'm-' . bin2hex(random_bytes(4)),
        'parts' => [['kind' => 'data', 'data' => $data]],
      ],
    ], $activated);
  }

  /**
   * Pays the offer of a task.
   */
  private function pay(array $task): array {
    $required = $task['status']['message']['metadata'][A2a::REQUIRED];
    $payment = (new EvmExact(new Signer(self::BUYER)))->pay($required, $required['accepts'][0]);
    return $this->rpc('message/send', [
      'message' => [
        'kind' => 'message',
        'role' => 'user',
        'messageId' => 'm-' . bin2hex(random_bytes(4)),
        'taskId' => $task['id'],
        'contextId' => $task['contextId'],
        'parts' => [['kind' => 'text', 'text' => 'paying']],
        'metadata' => [A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => $payment],
      ],
    ]);
  }

  /**
   * The card is at the well-known path, named after the site.
   */
  public function testTheCardIsAtTheWellKnownPath(): void {
    $response = $this->handle(Request::create('/.well-known/agent-card.json'));
    $this->assertSame(200, $response->getStatusCode());
    $card = json_decode($response->getContent(), TRUE);
    $this->assertSame('Test market', $card['name']);
    $this->assertStringEndsWith('/a2a', $card['url']);
    $this->assertSame(A2a::EXTENSIONS, array_column($card['capabilities']['extensions'], 'uri'));
    $ids = array_column($card['skills'], 'id');
    $this->assertContains('x402.catalog', $ids);
    $this->assertContains('x402.product', $ids);
  }

  /**
   * The card says nothing about the site's keys or settings.
   */
  public function testTheCardLeaksNoSecret(): void {
    $json = $this->handle(Request::create('/.well-known/agent-card.json'))->getContent();
    $this->assertStringNotContainsString(substr(self::KEY, 2, 20), $json);
    $this->assertStringNotContainsString('seller', strtolower(json_encode(array_column(json_decode($json, TRUE)['skills'], 'id'))));
  }

  /**
   * A skill from another module is announced and runs.
   */
  public function testSkillFromAnotherModuleIsAnnouncedAndRuns(): void {
    $skill = new class implements SkillInterface {

      /**
       * {@inheritdoc}
       */
      public function id(): string {
        return 'test.echo';
      }

      /**
       * {@inheritdoc}
       */
      public function card(): array {
        return [
          'id' => 'test.echo',
          'name' => 'Echo',
          'description' => 'Says hi.',
          'tags' => ['test'],
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function price(array $message): ?array {
        return NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function execute(array $message, string $taskId, string $contextId): array {
        return ['state' => A2a::COMPLETED, 'parts' => [['text' => 'hi']]];
      }

    };
    $this->container->get('x402_pay_a2a.skills')->add($skill);
    $card = json_decode($this->handle(Request::create('/.well-known/agent-card.json'))->getContent(), TRUE);
    $this->assertContains('test.echo', array_column($card['skills'], 'id'));
    $task = $this->ask(['skill' => 'test.echo'])['result'];
    $this->assertSame('completed', $task['status']['state']);
    $this->assertSame('hi', $task['status']['message']['parts'][0]['text']);
  }

  /**
   * The catalog is free and lists what /x402/discovery lists.
   */
  public function testTheCatalogIsFreeAndMatchesDiscovery(): void {
    $task = $this->ask(['skill' => 'x402.catalog'], FALSE)['result'];
    $this->assertSame('completed', $task['status']['state']);
    $items = $task['artifacts'][0]['parts'][0]['data']['items'];
    $discovery = json_decode($this->handle(Request::create('/x402/discovery'))->getContent(), TRUE)['items'];
    $this->assertSame(array_column($discovery, 'resource'), array_column($items, 'resource'));
    $this->assertSame(0, $this->settles);
  }

  /**
   * Buying needs the x402 extension.
   */
  public function testBuyingNeedsTheExtension(): void {
    $out = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1'], FALSE);
    $this->assertSame(A2a::EXTENSION_REQUIRED, $out['error']['code']);
  }

  /**
   * The offer is the one the HTTP 402 makes for the same product.
   */
  public function testTheOfferIsTheSameAsThe402(): void {
    $task = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1'])['result'];
    $this->assertSame('input-required', $task['status']['state']);
    $offer = $task['status']['message']['metadata'][A2a::REQUIRED];
    $http = $this->handle(Request::create('/x402/entity_test/1'));
    $this->assertSame(402, $http->getStatusCode());
    $required = json_decode(base64_decode((string) $http->headers->get('PAYMENT-REQUIRED')), TRUE);
    $this->assertSame($required['accepts'][0]['amount'], $offer['accepts'][0]['amount']);
    $this->assertSame($required['accepts'][0]['payTo'], $offer['accepts'][0]['payTo']);
    $this->assertStringEndsWith('/entity_test/1', $offer['resource']['url']);
  }

  /**
   * The price event is asked, as for HTTP.
   */
  public function testThePriceEventApplies(): void {
    $this->container->get('event_dispatcher')->addListener(PriceEvent::class, fn(PriceEvent $e) => $e->setPrice('0.05'));
    $task = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1'])['result'];
    $this->assertSame('50000', $task['status']['message']['metadata'][A2a::REQUIRED]['accepts'][0]['amount']);
  }

  /**
   * A paid product is delivered as markdown, with the receipt, and logged.
   */
  public function testPaidProductIsDeliveredAndLogged(): void {
    $task = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1'])['result'];
    $done = $this->pay($task)['result'];
    $this->assertSame('completed', $done['status']['state']);
    $this->assertTrue($done['status']['message']['metadata'][A2a::RECEIPTS][0]['success']);
    $part = $done['artifacts'][0]['parts'][0];
    $this->assertStringStartsWith("# Terms of X\n", $part['text']);
    $this->assertSame(1, $this->settles);
    $row = \Drupal::database()->select('x402_pay_log', 'l')->fields('l')->execute()->fetchAssoc();
    $this->assertSame('settled', $row['status']);
    $this->assertSame(self::PAY_TO, $row['pay_to']);
    $this->assertStringEndsWith('/entity_test/1', $row['resource']);
  }

  /**
   * The same payment again: the same task, no second settle.
   */
  public function testTheSamePaymentAgainIsTheSameTask(): void {
    $task = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1'])['result'];
    $required = $task['status']['message']['metadata'][A2a::REQUIRED];
    $payment = (new EvmExact(new Signer(self::BUYER)))->pay($required, $required['accepts'][0]);
    $send = fn() => $this->rpc('message/send', [
      'message' => [
        'kind' => 'message',
        'role' => 'user',
        'messageId' => 'm-1',
        'taskId' => $task['id'],
        'contextId' => $task['contextId'],
        'parts' => [['kind' => 'text', 'text' => 'paying']],
        'metadata' => [A2a::STATUS => A2a::PAYMENT_SUBMITTED, A2a::PAYLOAD => $payment],
      ],
    ])['result'];
    $first = $send();
    $again = $send();
    $this->assertSame($first['status']['message']['metadata'][A2a::RECEIPTS], $again['status']['message']['metadata'][A2a::RECEIPTS]);
    $this->assertSame(1, $this->settles);
  }

  /**
   * GetTask returns the paid task, in the caller's version.
   */
  public function testGetTaskReturnsThePaidTask(): void {
    $task = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1'])['result'];
    $this->pay($task);
    $got = $this->rpc('GetTask', ['id' => $task['id']], TRUE, A2a::V10)['result'];
    $this->assertSame('TASK_STATE_COMPLETED', $got['status']['state']);
  }

  /**
   * A free entity is not sold over A2A.
   */
  public function testFreeEntityIsNotForSale(): void {
    $out = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '2']);
    $this->assertSame(A2a::INVALID_PARAMS, $out['error']['code']);
  }

  /**
   * What the visitor may not view is not offered, and is "not found".
   */
  public function testWhatTheVisitorCannotViewIsNotOffered(): void {
    Role::load(AccountInterface::ANONYMOUS_ROLE)->revokePermission('view test entity')->save();
    $out = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1']);
    $this->assertSame(A2a::INVALID_PARAMS, $out['error']['code']);
    $this->assertStringNotContainsString('Terms of X', json_encode($out));
  }

  /**
   * A denied sale is not offered.
   */
  public function testDeniedSaleIsNotOffered(): void {
    $this->container->get('event_dispatcher')->addListener(PriceEvent::class, fn(PriceEvent $e) => $e->deny());
    $answer = $this->ask([
      'skill' => 'x402.product',
      'entity_type' => 'entity_test',
      'id' => '1',
    ]);
    $this->assertSame(A2a::INVALID_PARAMS, $answer['error']['code']);
  }

  /**
   * Bad product references are refused before anything is looked up.
   */
  public function testBadProductReferencesAreRefused(): void {
    foreach ([
      ['skill' => 'x402.product'],
      ['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '999'],
      ['skill' => 'x402.product', 'entity_type' => 'user', 'id' => '1'],
      ['skill' => 'x402.product', 'entity_type' => 'no_such_type', 'id' => '1'],
      ['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => ['1']],
      ['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1', 'view_mode' => '../../etc'],
      ['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1 OR 1=1'],
    ] as $data) {
      $out = $this->ask($data);
      $this->assertSame(A2a::INVALID_PARAMS, $out['error']['code'] ?? NULL, json_encode($data));
    }
    $this->assertSame(0, $this->settles);
  }

  /**
   * A product can be named by its URL on this site, never fetched.
   */
  public function testProductCanBeNamedByItsUrlOnThisSiteOnly(): void {
    $task = $this->ask(['skill' => 'x402.product', 'url' => '/entity_test/1'])['result'];
    $this->assertSame('input-required', $task['status']['state']);
    $urls = [
      'https://evil.example/entity_test/1',
      '//evil.example/entity_test/1',
      'file:///etc/passwd',
      '/admin/config',
    ];
    foreach ($urls as $url) {
      $this->assertSame(A2a::INVALID_PARAMS, $this->ask(['skill' => 'x402.product', 'url' => $url])['error']['code'] ?? NULL, $url);
    }
  }

  /**
   * An unknown skill is invalid params.
   */
  public function testAnUnknownSkillIsInvalidParams(): void {
    $this->assertSame(A2a::INVALID_PARAMS, $this->ask(['skill' => 'nope'])['error']['code']);
  }

  /**
   * The site's stop switch stops A2A sales too.
   */
  public function testTheStopSwitchStopsA2aSales(): void {
    $this->container->get('x402_pay.stop')->engage('test');
    $out = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1']);
    $this->assertSame(-32000, $out['error']['code']);
    $this->assertSame('payments_paused', $out['error']['data']['reason']);
  }

  /**
   * Only POST reaches the endpoint.
   */
  public function testOnlyPostReachesTheEndpoint(): void {
    $this->assertSame(405, $this->handle(Request::create('/a2a', 'GET'))->getStatusCode());
  }

  /**
   * The buyer's input reaches the delivery as a JSON POST, as over HTTP.
   */
  public function testTheInputReachesTheDeliveryAsJsonPost(): void {
    $seen = NULL;
    $this->container->get('event_dispatcher')->addListener(DeliveryEvent::class, function (DeliveryEvent $e) use (&$seen): void {
      $seen = [
        $e->request->getMethod(),
        json_decode($e->request->getContent(), TRUE),
        $e->request->headers->get('Content-Type'),
      ];
      $e->setResponse(new JsonResponse(['verdict' => 'hire', 'input' => $seen[1]]));
    });
    $task = $this->ask([
      'skill' => 'x402.product',
      'entity_type' => 'entity_test',
      'id' => '1',
      'input' => ['listing' => '7', 'budget' => 0.05],
    ])['result'];
    $done = $this->pay($task)['result'];
    $this->assertSame(['POST', ['listing' => '7', 'budget' => 0.05], 'application/json'], $seen);
    // A JSON delivery is a data part; markdown is a text part.
    $this->assertSame(['verdict' => 'hire', 'input' => ['listing' => '7', 'budget' => 0.05]], $done['artifacts'][0]['parts'][0]['data']);
  }

  /**
   * The input must be an object.
   */
  public function testTheInputMustBeAnObject(): void {
    foreach (['text', 5, [1, 2]] as $input) {
      $out = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1', 'input' => $input]);
      $this->assertSame(A2a::INVALID_PARAMS, $out['error']['code'] ?? NULL, json_encode($input));
    }
  }

  /**
   * A delivery that is not 2xx is not charged and its body is not sent.
   */
  public function testFailedDeliveryIsNotCharged(): void {
    $this->container->get('event_dispatcher')->addListener(
      DeliveryEvent::class,
      fn(DeliveryEvent $e) => $e->setResponse(new JsonResponse(['error' => 'bad listing'], 400)),
    );
    $task = $this->ask([
      'skill' => 'x402.product',
      'entity_type' => 'entity_test',
      'id' => '1',
      'input' => ['listing' => 'x'],
    ])['result'];
    $done = $this->pay($task)['result'];
    $this->assertSame('failed', $done['status']['state']);
    $this->assertSame(0, $this->settles);
  }

  /**
   * Another module's skill can sell a product through the module's own service.
   */
  public function testSkillCanSellProductThroughTheProductService(): void {
    $products = $this->container->get('x402_pay_a2a.product');
    $skill = new class($products) implements SkillInterface {

      public function __construct(private readonly ProductSkill $products) {}

      /**
       * {@inheritdoc}
       */
      public function id(): string {
        return 'test.terms';
      }

      /**
       * {@inheritdoc}
       */
      public function card(): array {
        return [
          'id' => 'test.terms',
          'name' => 'Terms',
          'description' => 'The terms of X.',
          'tags' => [],
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function price(array $message): ?array {
        return $this->products->price(EntityTest::load(1), $message);
      }

      /**
       * {@inheritdoc}
       */
      public function execute(array $message, string $taskId, string $contextId): array {
        return $this->products->execute(EntityTest::load(1), $message, $taskId, $contextId);
      }

    };
    $this->container->get('x402_pay_a2a.skills')->add($skill);
    $task = $this->ask(['skill' => 'test.terms'])['result'];
    $this->assertSame('input-required', $task['status']['state']);
    $this->assertSame('10000', $task['status']['message']['metadata'][A2a::REQUIRED]['accepts'][0]['amount']);
    $done = $this->pay($task)['result'];
    $this->assertStringStartsWith("# Terms of X\n", $done['artifacts'][0]['parts'][0]['text']);
  }

  /**
   * Refused payments over A2A count toward the same limit as over HTTP.
   */
  public function testRefusedPaymentsAreLimited(): void {
    $this->config('x402_pay.settings')->set('refused_payments', 2)->save();
    $facilitator = $this->createMock(Facilitator::class);
    $facilitator->method('verify')->willReturn([
      'isValid' => FALSE,
      'invalidReason' => 'execution reverted: transfer amount exceeds balance',
    ]);
    $facilitators = $this->createMock(Facilitators::class);
    $facilitators->method('for')->willReturn($facilitator);
    $this->container->set('x402_pay.facilitators', $facilitators);
    $task = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1'])['result'];
    $this->pay($task);
    $this->pay($task);
    $third = $this->pay($task);
    $this->assertSame(-32000, $third['error']['code'] ?? NULL, json_encode($third));
    $this->assertSame('too_many_refused_payments', $third['error']['data']['reason']);
    $this->assertSame(0, $this->settles);
  }

  /**
   * Offers cost the site a stored task: a visitor gets a bounded number.
   */
  public function testOffersPerVisitorAreLimited(): void {
    $this->config('x402_pay_a2a.settings')->set('offers_per_hour', 2)->save();
    $ask = fn() => $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1']);
    $this->assertSame('input-required', $ask()['result']['status']['state']);
    $this->assertSame('input-required', $ask()['result']['status']['state']);
    $third = $ask();
    $this->assertSame(-32000, $third['error']['code'] ?? NULL);
    $this->assertSame('too_many_offers', $third['error']['data']['reason']);
    // Free skills are never limited.
    $catalog = $this->ask(['skill' => 'x402.catalog'], FALSE);
    $this->assertSame('completed', $catalog['result']['status']['state']);
  }

  /**
   * A priced skill's offer names its own resource, not a product's.
   */
  public function testEachSkillsOfferNamesItsOwnResource(): void {
    $skill = new class implements SkillInterface {

      /**
       * {@inheritdoc}
       */
      public function id(): string {
        return 'test.paid';
      }

      /**
       * {@inheritdoc}
       */
      public function card(): array {
        return ['id' => 'test.paid', 'name' => 'Paid', 'description' => 'A paid thing.', 'tags' => []];
      }

      /**
       * {@inheritdoc}
       */
      public function price(array $message): ?array {
        return [Networks::requirements('eip155:5042002', '0.02', '0xf39Fd6e51aad88F6F4ce6aB8827279cffFb92266')];
      }

      /**
       * {@inheritdoc}
       */
      public function execute(array $message, string $taskId, string $contextId): array {
        return ['state' => A2a::COMPLETED, 'parts' => [['text' => 'done']]];
      }

    };
    $this->container->get('x402_pay_a2a.skills')->add($skill);
    $product = $this->ask(['skill' => 'x402.product', 'entity_type' => 'entity_test', 'id' => '1'])['result'];
    $this->assertStringEndsWith('/entity_test/1', $product['status']['message']['metadata'][A2a::REQUIRED]['resource']['url']);
    $paid = $this->ask(['skill' => 'test.paid'])['result'];
    $url = $paid['status']['message']['metadata'][A2a::REQUIRED]['resource']['url'];
    $this->assertStringNotContainsString('entity_test', $url);
    $this->assertStringEndsWith('/a2a', $url);
  }

  /**
   * The card is a cacheable Drupal response, invalidated with its config.
   */
  public function testTheCardIsCacheableWithItsConfig(): void {
    $response = $this->handle(Request::create('/.well-known/agent-card.json'));
    $this->assertInstanceOf(CacheableResponseInterface::class, $response);
    $tags = $response->getCacheableMetadata()->getCacheTags();
    $this->assertContains('config:system.site', $tags);
    $this->assertContains('config:x402_pay_a2a.settings', $tags);
    $this->assertContains('url.site', $response->getCacheableMetadata()->getCacheContexts());
  }

  /**
   * Only a JSON body is taken: a form or text POST from a page is refused.
   *
   * A cross-site page can send text/plain without a preflight; JSON needs
   * one, which the site does not grant.
   */
  public function testOnlyJsonBodiesAreTaken(): void {
    foreach (['text/plain', 'application/x-www-form-urlencoded', ''] as $type) {
      $request = Request::create('/a2a', 'POST', content: json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'message/send',
        'params' => [],
      ]));
      $request->headers->set('Content-Type', $type);
      $this->assertSame(415, $this->handle($request)->getStatusCode(), $type);
    }
  }

  /**
   * The delivery a product skill runs is x402_pay's own, as public API.
   */
  public function testTheDeliveryIsX402PaysPublicApi(): void {
    $this->assertTrue((new \ReflectionMethod(Delivery::class, 'deliver'))->isPublic());
  }

  /**
   * Drupal's expirable key-value is the task store.
   */
  public function testTheTaskStoreIsDrupalsExpirableKeyValue(): void {
    $store = $this->container->get('x402_pay_a2a.tasks');
    $this->assertInstanceOf(TaskStore::class, $store);
    $this->assertInstanceOf(A2aTaskStore::class, $store);
    $store->put('task-1', ['task' => ['id' => 'task-1']], 60);
    $this->assertSame(['task' => ['id' => 'task-1']], $store->get('task-1'));
    $this->assertNull($store->get('task-2'));
  }

  /**
   * A free skill that answers its own id.
   */
  private function providedSkill(string $id): SkillInterface {
    return new class($id) implements SkillInterface {

      public function __construct(private readonly string $skillId) {}

      /**
       * {@inheritdoc}
       */
      public function id(): string {
        return $this->skillId;
      }

      /**
       * {@inheritdoc}
       */
      public function card(): array {
        return [
          'id' => $this->skillId,
          'name' => $this->skillId,
          'description' => 'A provided skill.',
          'tags' => [],
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function price(array $message): ?array {
        return NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function execute(array $message, string $taskId, string $contextId): array {
        return ['state' => A2a::COMPLETED, 'parts' => [['text' => $this->skillId]]];
      }

    };
  }

  /**
   * A provider announces several skills, and the card's cache knows its tags.
   *
   * A module whose skills follow its content (one per listing) registers a
   * SkillProviderInterface tagged x402_pay_a2a.skill_provider; it never
   * replaces the module's registry.
   */
  public function testProviderAnnouncesSkillsWithItsCacheTags(): void {
    $provider = new class([$this->providedSkill('test.one'), $this->providedSkill('test.two')]) implements SkillProviderInterface {

      public function __construct(private readonly array $provided) {}

      /**
       * {@inheritdoc}
       */
      public function skills(): iterable {
        return $this->provided;
      }

      /**
       * {@inheritdoc}
       */
      public function cacheTags(): array {
        return ['test_list'];
      }

    };
    $this->container->get('x402_pay_a2a.skills')->addProvider($provider);
    $response = $this->handle(Request::create('/.well-known/agent-card.json'));
    $ids = array_column(json_decode($response->getContent(), TRUE)['skills'], 'id');
    $this->assertContains('test.one', $ids);
    $this->assertContains('test.two', $ids);
    $this->assertContains('x402.catalog', $ids);
    $this->assertContains('test_list', $response->getCacheableMetadata()->getCacheTags());
    $task = $this->ask(['skill' => 'test.two'], FALSE)['result'];
    $this->assertSame('test.two', $task['status']['message']['parts'][0]['text']);
  }

}
