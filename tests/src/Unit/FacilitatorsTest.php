<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\key\KeyInterface;
use Drupal\key\KeyRepositoryInterface;
use Drupal\x402_pay\Facilitators;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\Attributes\Group;
use Quebracho\X402\ChainFacilitator;
use Quebracho\X402\CircleFacilitator;
use Quebracho\X402\FacilitatorException;
use Quebracho\X402\HttpFacilitator;
use Quebracho\X402\Networks;

/**
 * Which facilitator a network uses: ours first, then the URL set, then Circle.
 */
#[Group('x402_pay')]
final class FacilitatorsTest extends UnitTestCase {

  private const ARC = 'eip155:5042002';
  private const GAS_KEY = '0xac0974bec39a17e36ba4a6b4d238ff944bacb478cbed5efcae784d7bf4f2ff80';

  /**
   * The first Solana network the library knows.
   */
  private function solana(): string {
    return array_key_first(array_filter(Networks::all(), fn($id) => str_starts_with($id, 'solana:'), ARRAY_FILTER_USE_KEY));
  }

  /**
   * Facilitators with these facilitator settings and Key module secrets.
   *
   * @param array $settings
   *   The `facilitator` part of x402_pay.settings.
   * @param array $secrets
   *   Key id => key value.
   */
  private function facilitators(array $settings, array $secrets = []): Facilitators {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('facilitator')->willReturn($settings);
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->with('x402_pay.settings')->willReturn($config);
    $keys = $this->createMock(KeyRepositoryInterface::class);
    $keys->method('getKey')->willReturnCallback(function (string $id) use ($secrets) {
      if (!isset($secrets[$id])) {
        return NULL;
      }
      $key = $this->createMock(KeyInterface::class);
      $key->method('getKeyValue')->willReturn($secrets[$id]);
      return $key;
    });
    return new Facilitators(new Client(), new HttpFactory(), $factory, $keys, $this->createMock(LockBackendInterface::class), $this->createMock(CacheBackendInterface::class));
  }

  /**
   * Nothing set for a network: Circle's.
   */
  public function testCircleIsTheDefault(): void {
    $this->assertInstanceOf(CircleFacilitator::class, $this->facilitators([])->for(self::ARC, NULL));
  }

  /**
   * A network marked as settled by the site gets our own, on chain.
   */
  public function testOwnNetworkGetsOurFacilitator(): void {
    $f = $this->facilitators(['own_networks' => [self::ARC], 'own_key_id' => 'gas'], ['gas' => self::GAS_KEY]);
    $this->assertTrue($f->settlesItself(self::ARC));
    $this->assertInstanceOf(ChainFacilitator::class, $f->for(self::ARC, NULL));
  }

  /**
   * Ours wins over a URL set for the same network.
   */
  public function testOursComesBeforeTheUrl(): void {
    $f = $this->facilitators([
      'own_networks' => [self::ARC],
      'own_key_id' => 'gas',
      'remote' => [self::ARC => ['url' => 'https://facilitator.example']],
    ], ['gas' => self::GAS_KEY]);
    $this->assertInstanceOf(ChainFacilitator::class, $f->for(self::ARC, NULL));
  }

  /**
   * A URL set for the network comes before Circle's.
   */
  public function testTheUrlComesBeforeCircle(): void {
    $f = $this->facilitators(['remote' => [$this->solana() => ['url' => 'https://facilitator.example']]]);
    $this->assertTrue($f->hasRemote($this->solana()));
    $this->assertFalse($f->hasRemote(self::ARC));
    $this->assertInstanceOf(HttpFacilitator::class, $f->for($this->solana(), NULL));
  }

  /**
   * An empty URL counts as none.
   */
  public function testEmptyUrlIsNoFacilitator(): void {
    $f = $this->facilitators(['remote' => [self::ARC => ['url' => '']]]);
    $this->assertFalse($f->hasRemote(self::ARC));
    $this->assertInstanceOf(CircleFacilitator::class, $f->for(self::ARC, NULL));
  }

  /**
   * The site never settles Solana itself, even if asked to.
   */
  public function testSolanaIsNeverSettledByTheSite(): void {
    $f = $this->facilitators(['own_networks' => [$this->solana()], 'own_key_id' => 'gas'], ['gas' => self::GAS_KEY]);
    $this->assertFalse($f->settlesItself($this->solana()));
  }

  /**
   * Ours without its gas wallet key refuses, saying so.
   */
  public function testOursWithoutGasKeyRefuses(): void {
    $f = $this->facilitators(['own_networks' => [self::ARC], 'own_key_id' => 'missing']);
    $this->expectException(FacilitatorException::class);
    $this->expectExceptionMessageMatches('/gas wallet/i');
    $f->for(self::ARC, NULL);
  }

  /**
   * A gas cap that is not an amount refuses instead of selling uncapped.
   */
  public function testGasCapThatIsNotAnAmountRefuses(): void {
    $f = $this->facilitators(['own_networks' => [self::ARC], 'own_key_id' => 'gas', 'max_gas_cost' => 'plenty'], ['gas' => self::GAS_KEY]);
    $this->expectException(FacilitatorException::class);
    $f->for(self::ARC, NULL);
  }

  /**
   * A facilitator URL must be https.
   */
  public function testPlainHttpUrlRefuses(): void {
    $f = $this->facilitators(['remote' => [$this->solana() => ['url' => 'http://facilitator.example']]]);
    $this->expectException(FacilitatorException::class);
    $f->for($this->solana(), NULL);
  }

  /**
   * Circle in API key mode without its key refuses, never going keyless.
   */
  public function testApiKeyModeWithoutTheKeyRefuses(): void {
    $f = $this->facilitators(['auth' => 'api_key', 'api_key_id' => 'circle']);
    $this->expectException(FacilitatorException::class);
    $this->expectExceptionMessageMatches('/API key/i');
    $f->for(self::ARC, NULL);
  }

  /**
   * With its key present, API key mode gives Circle's facilitator.
   */
  public function testApiKeyModeWithTheKeyWorks(): void {
    $f = $this->facilitators(['auth' => 'api_key', 'api_key_id' => 'circle'], ['circle' => 'TEST_KEY']);
    $this->assertInstanceOf(CircleFacilitator::class, $f->for(self::ARC, NULL));
  }

  /**
   * A fee payer is asked only of a network that has a facilitator by URL.
   */
  public function testFeePayerWithoutUrlRefuses(): void {
    $this->expectException(FacilitatorException::class);
    $this->facilitators([])->feePayer($this->solana());
  }

}
