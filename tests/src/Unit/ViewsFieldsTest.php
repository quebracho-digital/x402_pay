<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\views\ResultRow;
use Drupal\x402_pay\Plugin\views\field\X402Amount;
use Drupal\x402_pay\Plugin\views\field\X402Transaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * What the payment log shows people: amounts in USDC, hashes as links.
 */
#[Group('x402_pay')]
final class ViewsFieldsTest extends UnitTestCase {

  private const BASE = 'eip155:8453';

  /**
   * An amount field whose row holds a value and a network.
   */
  private function amount(string $atomic, string $network): X402Amount {
    $field = $this->createPartialMock(X402Amount::class, ['getValue']);
    $field->method('getValue')->willReturnCallback(fn($row, $alias = NULL) => $alias === 'network' ? $network : $atomic);
    return $field;
  }

  /**
   * A transaction field whose row holds a hash and a network.
   */
  private function transaction(string $hash, string $network): X402Transaction {
    $field = $this->createPartialMock(X402Transaction::class, ['getValue']);
    $field->method('getValue')->willReturnCallback(fn($row, $alias = NULL) => $alias === 'network' ? $network : $hash);
    return $field;
  }

  /**
   * Atomic units read as the token amount a person expects.
   */
  #[DataProvider('amounts')]
  public function testAmountIsShownInTokens(string $atomic, string $shown): void {
    $this->assertSame($shown, $this->amount($atomic, self::BASE)->render(new ResultRow()));
  }

  /**
   * Whole, fractional, sub-cent and zero amounts.
   */
  public static function amounts(): array {
    return [
      'one dollar' => ['1000000', '1'],
      'a dollar fifty' => ['1500000', '1.5'],
      'one cent' => ['10000', '0.01'],
      'five ten-thousandths' => ['500', '0.0005'],
      'one atomic unit' => ['1', '0.000001'],
      'a large sale' => ['123456789000000', '123456789'],
      'nothing' => ['0', '0'],
    ];
  }

  /**
   * A network this site does not know still shows an amount (USDC has six).
   */
  public function testUnknownNetworkReadsSixDecimals(): void {
    $this->assertSame('2.5', $this->amount('2500000', 'eip155:999999')->render(new ResultRow()));
  }

  /**
   * A hash is shortened to ten characters and links to its network's explorer.
   */
  public function testTransactionLinksToTheExplorerOfItsNetwork(): void {
    $hash = '0x' . str_repeat('ab', 32);
    $out = $this->transaction($hash, self::BASE)->render(new ResultRow());
    $this->assertSame('link', $out['#type']);
    $this->assertSame(substr($hash, 0, 10) . '…', $out['#title']);
    $this->assertSame('https://basescan.org/tx/' . $hash, $out['#url']->getUri());
    $this->assertSame($hash, $out['#attributes']['title'], 'The full hash stays one hover away.');
  }

  /**
   * Without an explorer the short hash is text, not a broken link.
   */
  public function testTransactionOnAnUnknownNetworkIsPlainText(): void {
    $hash = '0x' . str_repeat('cd', 32);
    $out = $this->transaction($hash, 'eip155:999999')->render(new ResultRow());
    $this->assertSame(['#plain_text' => substr($hash, 0, 10) . '…'], $out);
  }

  /**
   * A row with no transaction (an unpaid attempt) shows nothing.
   */
  public function testRowWithoutTransactionIsEmpty(): void {
    $this->assertSame('', $this->transaction('', self::BASE)->render(new ResultRow()));
  }

}
