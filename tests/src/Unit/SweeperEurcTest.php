<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\StateInterface;
use Drupal\key\KeyInterface;
use Drupal\key\KeyRepositoryInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\x402_pay\ModuleNetworks;
use Drupal\x402_pay\Sweeper;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

/**
 * Sweeping EURC on Arc mainnet beside USDC.
 *
 * On Arc the gas is paid in USDC (the native token), so a EURC transfer
 * costs no EURC: its whole balance moves, and the USDC sweep, which runs
 * after it, keeps what both transfers may cost.
 */
#[Group('x402_pay')]
final class SweeperEurcTest extends UnitTestCase {

  private const COLD = '0x70997970C51812dc3A010C7d01b50e0d17dc79C8';
  private const USDC = '0x3600000000000000000000000000000000000000';
  private const EURC = '0xbef5f6d51cb62b58e6a8f77868681825c6fe21c1';

  /**
   * The JSON-RPC requests sent.
   */
  private array $history = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    ModuleNetworks::register();
  }

  /**
   * A sweeper answering balanceOf by token, 25 gwei, 50,000 gas.
   *
   * @param array<string, int> $balances
   *   Lower-case token address => atomic balance, on every network.
   * @param string $min
   *   The minimum balance worth sweeping.
   */
  private function sweeper(array $balances, string $min = '0.01'): Sweeper {
    $handler = function ($request) use ($balances) {
      $call = json_decode((string) $request->getBody(), TRUE);
      $result = match ($call['method']) {
        'eth_call' => '0x' . str_pad(dechex($balances[strtolower($call['params'][0]['to'])] ?? 0), 64, '0', STR_PAD_LEFT),
        'eth_gasPrice' => '0x' . dechex(25_000_000_000),
        'eth_estimateGas' => '0x' . dechex(50000),
        'eth_getTransactionCount' => '0x3',
        'eth_sendRawTransaction' => '0xtx',
      };
      return new Response(200, [], json_encode(['result' => $result]));
    };
    $stack = HandlerStack::create(new MockHandler(array_fill(0, 40, $handler)));
    $stack->push(Middleware::history($this->history));
    $key = $this->createMock(KeyInterface::class);
    $key->method('getKeyValue')->willReturn('0xac0974bec39a17e36ba4a6b4d238ff944bacb478cbed5efcae784d7bf4f2ff80');
    $keys = $this->createMock(KeyRepositoryInterface::class);
    $keys->method('getKey')->willReturn($key);
    $sweep = ['to' => self::COLD, 'keys' => ['seller'], 'min' => $min];
    $config = $this->getConfigFactoryStub(['x402_pay.settings' => ['sweep' => $sweep]]);
    return new Sweeper(new Client(['handler' => $stack]), new HttpFactory(), $config, $keys, $this->createMock(StateInterface::class), $this->createMock(TimeInterface::class), new NullLogger());
  }

  /**
   * The rows of one network, by token.
   */
  private static function on(array $rows, string $network): array {
    $mine = array_values(array_filter($rows, fn(array $r) => $r['network'] === $network));
    return array_combine(array_map(fn(array $r) => strtolower($r['token']), $mine), $mine);
  }

  /**
   * Whole EURC balance moves; USDC keeps the gas of both transfers.
   */
  public function testEurcMovesWholeAndUsdcKeepsTheGasOfBoth(): void {
    $rows = self::on($this->sweeper([self::USDC => 140000, self::EURC => 500000])->sweep(), 'eip155:5042');
    $this->assertSame('500000', $rows[self::EURC]['amount']);
    $this->assertSame('0xtx', $rows[self::EURC]['transaction']);
    // 60,000 gas at 50 gwei is 0.003 USDC per transfer; two transfers.
    $this->assertSame('134000', $rows[self::USDC]['amount']);
  }

  /**
   * EURC goes first: the USDC sweep must not spend the gas it needs.
   */
  public function testEurcIsSweptBeforeUsdc(): void {
    $this->sweeper([self::USDC => 140000, self::EURC => 500000])->sweep();
    $tokens = [];
    foreach ($this->history as $h) {
      $call = json_decode((string) $h['request']->getBody(), TRUE);
      if ($call['method'] === 'eth_estimateGas') {
        $tokens[] = strtolower($call['params'][0]['to']);
      }
    }
    $this->assertSame([self::EURC, self::USDC], array_slice($tokens, 0, 2));
  }

  /**
   * Without USDC for gas, EURC waits and says why.
   */
  public function testWithoutUsdcForGasEurcWaits(): void {
    $rows = self::on($this->sweeper([self::USDC => 0, self::EURC => 500000])->sweep(), 'eip155:5042');
    $this->assertSame('0', $rows[self::EURC]['amount']);
    $this->assertNull($rows[self::EURC]['transaction']);
    $this->assertStringContainsString('gas', (string) $rows[self::EURC]['error']);
  }

  /**
   * EURC below the minimum waits; the minimum is in its own units.
   */
  public function testEurcBelowTheMinimumWaits(): void {
    $rows = self::on($this->sweeper([self::USDC => 140000, self::EURC => 5000], '0.01')->sweep(), 'eip155:5042');
    $this->assertSame('0', $rows[self::EURC]['amount']);
  }

  /**
   * Arc testnet has no EURC here: nothing is asked about it.
   */
  public function testArcTestnetIsNotAskedAboutEurc(): void {
    $this->sweeper([self::USDC => 140000, self::EURC => 500000])->sweep(FALSE);
    foreach ($this->history as $h) {
      $call = json_decode((string) $h['request']->getBody(), TRUE);
      $host = $h['request']->getUri()->getHost();
      if ($call['method'] === 'eth_call' && str_contains($host, 'testnet')) {
        $this->assertSame(self::USDC, strtolower($call['params'][0]['to']));
      }
    }
  }

  /**
   * Each row names the token it moved.
   */
  public function testEachRowNamesItsToken(): void {
    foreach ($this->sweeper([self::USDC => 140000, self::EURC => 500000])->sweep(FALSE) as $row) {
      $this->assertContains(strtolower($row['token']), [self::USDC, self::EURC]);
    }
  }

  /**
   * The nonce is read once per wallet and network, then counted locally.
   *
   * A load-balanced node may not yet see the EURC transfer when the USDC one
   * asks for the pending nonce: both would get the same one.
   */
  public function testTheNonceIsCountedLocallyWithinRun(): void {
    $this->sweeper([self::USDC => 140000, self::EURC => 500000])->sweep();
    $asked = [];
    foreach ($this->history as $h) {
      $call = json_decode((string) $h['request']->getBody(), TRUE);
      if ($call['method'] === 'eth_getTransactionCount') {
        $asked[] = $h['request']->getUri()->getHost();
      }
    }
    $this->assertSame(count(array_unique($asked)), count($asked), 'one read per network');
  }

}
