<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Unit;

use Drupal\Core\Flood\FloodInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\x402_pay\Controller\SolanaTransactionController;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Quebracho\X402\Networks;
use Symfony\Component\HttpFoundation\Request;

/**
 * POST /x402/solana/transaction builds a payment only for a 402 of this site.
 */
#[Group('x402_pay')]
final class SolanaTransactionControllerTest extends UnitTestCase {

  /**
   * The first Solana network the library knows.
   */
  private static function network(): string {
    return array_key_first(array_filter(Networks::all(), fn($id) => str_starts_with($id, 'solana:'), ARRAY_FILTER_USE_KEY));
  }

  /**
   * That network's USDC.
   */
  private static function usdc(): string {
    return Networks::all()[self::network()]['asset'];
  }

  private const SELLER = '11111111111111111111111111111111';
  private const BUYER = 'Vote111111111111111111111111111111111111111';
  private const PAYER_OF_FEES = 'Stake11111111111111111111111111111111111111';

  /**
   * The controller, with a flood that allows or refuses and a mocked node.
   */
  private function controller(bool $allowed, ?FloodInterface &$flood = NULL, array $node = []): SolanaTransactionController {
    $flood = $this->createMock(FloodInterface::class);
    $flood->method('isAllowed')->willReturn($allowed);
    $client = new Client(['handler' => HandlerStack::create(new MockHandler($node))]);
    return new SolanaTransactionController($client, new HttpFactory(), $flood);
  }

  /**
   * A POST with this body.
   */
  private static function post(array|string $body): Request {
    return Request::create('/x402/solana/transaction', 'POST', [], [], [], [], is_array($body) ? json_encode($body) : $body);
  }

  /**
   * A body the site could have asked for, with the given parts replaced.
   */
  private static function body(array $accepted = [], ?string $buyer = self::BUYER): array {
    return [
      'accepted' => $accepted + [
        'network' => self::network(),
        'asset' => self::usdc(),
        'amount' => '10000',
        'payTo' => self::SELLER,
        'extra' => ['feePayer' => self::PAYER_OF_FEES],
      ],
      'buyer' => $buyer,
    ];
  }

  /**
   * Whatever is not a Solana payment of this site is refused with 400.
   */
  #[DataProvider('refused')]
  public function testWhatThisSiteWouldNotAskIsRefused(array|string $body): void {
    $response = $this->controller(TRUE)(self::post($body));
    $this->assertSame(400, $response->getStatusCode());
    $this->assertArrayHasKey('error', json_decode($response->getContent(), TRUE));
  }

  /**
   * Bodies that are no 402 of ours.
   */
  public static function refused(): array {
    return [
      'not json' => ['{nope'],
      'empty body' => [''],
      'an EVM network' => [self::body(['network' => 'eip155:8453'])],
      'an unknown Solana network' => [self::body(['network' => 'solana:unknown'])],
      'another token than the network USDC' => [self::body(['asset' => self::SELLER])],
      'an amount that is not digits' => [self::body(['amount' => '1.5'])],
      'a negative amount' => [self::body(['amount' => '-5'])],
      'no amount' => [
        [
          'accepted' => ['network' => self::network(), 'asset' => self::usdc(), 'payTo' => self::SELLER],
          'buyer' => self::BUYER,
        ],
      ],
      'a seller that is no address' => [self::body(['payTo' => 'not-an-address'])],
      'a fee payer that is no address' => [self::body(['extra' => ['feePayer' => '0xdeadbeef']])],
      'no fee payer' => [self::body(['extra' => []])],
      'a buyer that is no address' => [self::body([], 'hello')],
      'no buyer' => [self::body([], NULL)],
    ];
  }

  /**
   * Past the limit, the answer is 429 and no node is asked.
   */
  public function testTooManyTransactionsAreRefused(): void {
    $flood = NULL;
    $response = $this->controller(FALSE, $flood)(self::post(self::body()));
    $this->assertSame(429, $response->getStatusCode());
  }

  /**
   * Every attempt counts against the visitor, valid or not.
   */
  public function testEveryAttemptIsCounted(): void {
    $flood = NULL;
    $controller = $this->controller(TRUE, $flood);
    $flood->expects($this->once())->method('register')->with('x402_pay.solana_transaction');
    $controller(self::post('{nope'));
  }

  /**
   * A node that does not answer is a 502, not a crash.
   */
  public function testNodeFailureIsBadGateway(): void {
    $node = array_fill(0, 5, new Response(500, [], 'down'));
    $response = $this->controller(TRUE, node: $node)(self::post(self::body()));
    $this->assertSame(502, $response->getStatusCode());
    $this->assertStringContainsString('node', json_decode($response->getContent(), TRUE)['error']);
  }

}
