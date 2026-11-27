<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\x402_pay\Event\ReconcileEvent;
use Drupal\x402_pay\Facilitators;
use Drupal\x402_pay\PaymentGate;
use Drupal\x402_pay\Reconciler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;
use Quebracho\X402\EvmExact;
use Quebracho\X402\Facilitator;
use Quebracho\X402\Networks;
use Quebracho\X402\PaymentHeaders;
use Quebracho\X402\Signer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The four limits DECISIONS wrote down on 2026-11-08, fixed.
 *
 * - A pending row that sent no transaction is closed once its authorization
 *   can no longer be spent.
 * - The weekly check runs in batches and only marks the week done at its end.
 * - Whoever listens hears when the reconciler changes a row.
 * - The refused-payments limit counts only what the buyer did wrong.
 */
#[Group('x402_pay')]
#[RunTestsInSeparateProcesses]
final class ReconcilerLimitsTest extends KernelTestBase {

  private const PAY_TO = '0x70997970C51812dc3A010C7d01b50e0d17dc79C8';
  private const PAYER = '0x1111111111111111111111111111111111111111';
  private const NONCE = '0x2222222222222222222222222222222222222222222222222222222222222222';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['x402_pay', 'key'];

  /**
   * The JSON-RPC calls the reconciler made.
   *
   * @var list<array>
   */
  private array $calls = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('x402_pay', ['x402_pay_log', 'x402_pay_claim']);
    $this->installConfig(['x402_pay']);
  }

  /**
   * A reconciler whose node answers receipts by hash and authorizationState.
   */
  private function reconciler(array $receipts = [], bool $spent = FALSE): Reconciler {
    $answer = function ($request) use ($receipts, $spent) {
      $call = json_decode((string) $request->getBody(), TRUE);
      $this->calls[] = $call;
      $result = $call['method'] === 'eth_call'
        ? '0x' . str_repeat('0', 63) . ($spent ? '1' : '0')
        : ($receipts[strtolower(substr($call['params'][0], 2))] ?? NULL);
      return new Response(200, [], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]));
    };
    $client = new Client(['handler' => HandlerStack::create(new MockHandler(array_fill(0, 1000, $answer)))]);
    return new Reconciler(\Drupal::database(), $client, new HttpFactory(), $this->container->get('datetime.time'), $this->container->get('state'), new NullLogger(), $this->container->get('event_dispatcher'));
  }

  /**
   * Logs a sale on Arc testnet; returns its id.
   */
  private function row(string $status, ?string $error, string $transaction, int $age = 60, ?string $nonce = NULL, ?int $validBefore = NULL): int {
    return (int) \Drupal::database()->insert('x402_pay_log')->fields([
      'created' => \Drupal::time()->getRequestTime() - $age,
      'resource' => 'https://example.com/a',
      'network' => 'eip155:5042002',
      'amount' => '10000',
      'pay_to' => self::PAY_TO,
      'payer' => self::PAYER,
      'status' => $status,
      'transaction' => $transaction,
      'handler_status' => 200,
      'error' => $error,
      'nonce' => $nonce,
      'valid_before' => $validBefore,
    ])->execute();
  }

  /**
   * A row's status and error.
   */
  private function outcome(int $id): array {
    $row = \Drupal::database()->select('x402_pay_log', 'l')->fields('l', ['status', 'error'])->condition('id', $id)->execute()->fetchAssoc();
    return [$row['status'], $row['error']];
  }

  // --- 1. Pending rows that sent nothing ---

  /**
   * Nothing sent, nonce known, expired and unspent: closed for good.
   */
  public function testAnExpiredUnspentAuthorizationThatSentNothingIsClosed(): void {
    $id = $this->row('failed', 'unexpected_settle_error', '', 3600, self::NONCE, \Drupal::time()->getRequestTime() - 60);
    $outcomes = array_column($this->reconciler()->pending(), 'outcome', 'id');
    $this->assertSame('expired', $outcomes[$id]);
    $this->assertSame(['failed', Reconciler::EXPIRED], $this->outcome($id));
    $this->assertArrayNotHasKey($id, array_column($this->reconciler()->pending(), 'outcome', 'id'));
  }

  /**
   * Nothing to ask the chain about: after a day, a person looks.
   *
   * A row with no nonce cannot be proven unpaid (a facilitator that timed
   * out may have settled it), so it is not closed as expired: it is marked
   * for a person and leaves the automatic queue.
   */
  public function testRowWithNothingToAskAboutGoesToPersonAfterOneDay(): void {
    $young = $this->row('failed', 'unexpected_settle_error', '', 3600);
    $old = $this->row('failed', 'unexpected_settle_error', '', 2 * 86400);
    $outcomes = array_column($this->reconciler()->pending(), 'outcome', 'id');
    $this->assertSame('pending', $outcomes[$young]);
    $this->assertSame('unverifiable', $outcomes[$old]);
    $this->assertSame(['failed', Reconciler::UNVERIFIABLE], $this->outcome($old));
    $this->assertArrayNotHasKey(
      $old,
      array_column($this->reconciler()->pending(), 'outcome', 'id'),
    );
    $this->assertNotSame(Reconciler::EXPIRED, Reconciler::UNVERIFIABLE);
  }

  /**
   * Still signable: no verdict yet, whatever was sent.
   */
  public function testAnAuthorizationStillValidStaysPending(): void {
    $id = $this->row('failed', 'unexpected_settle_error', '', 3600, self::NONCE, \Drupal::time()->getRequestTime() + 300);
    $this->assertSame('pending', array_column($this->reconciler()->pending(), 'outcome', 'id')[$id]);
  }

  /**
   * Spent although we sent nothing: someone else submitted it, a person looks.
   */
  public function testSpentAuthorizationThatWeNeverSentIsFlagged(): void {
    $id = $this->row('failed', 'unexpected_settle_error', '', 3600, self::NONCE, \Drupal::time()->getRequestTime() - 60);
    $this->assertSame('authorization_used', array_column($this->reconciler([], TRUE)->pending(), 'outcome', 'id')[$id]);
    $this->assertSame(['failed', Reconciler::USED], $this->outcome($id));
  }

  // --- 2. The weekly check in batches ---

  /**
   * Inserts $n settled sales whose transactions have no receipt.
   */
  private function settledRows(int $n): void {
    for ($i = 1; $i <= $n; $i++) {
      $this->row('settled', NULL, '0x' . str_pad(dechex($i), 64, '0', STR_PAD_LEFT), 3600, self::NONCE);
    }
  }

  /**
   * How many receipts the reconciler asked for.
   */
  private function receiptsAsked(): int {
    return count(array_filter($this->calls, fn(array $c) => $c['method'] === 'eth_getTransactionReceipt'));
  }

  /**
   * A cron run checks at most one batch, and the week is done only at the end.
   */
  public function testTheWeeklyCheckRunsInBatches(): void {
    $this->settledRows(Reconciler::BATCH + 5);
    $reconciler = $this->reconciler();

    $reconciler->cron();
    $this->assertSame(Reconciler::BATCH, $this->receiptsAsked());
    $this->assertSame(0, (int) \Drupal::state()->get('x402_pay.reconciled', 0), 'Not done: the week is not marked.');

    $this->calls = [];
    $reconciler->cron();
    $this->assertSame(5, $this->receiptsAsked(), 'The next run goes on where the last stopped.');
    $this->assertGreaterThan(0, (int) \Drupal::state()->get('x402_pay.reconciled', 0));

    $this->calls = [];
    $reconciler->cron();
    $this->assertSame(0, $this->receiptsAsked(), 'Done for the week.');
  }

  /**
   * A run that dies halfway leaves the week to do, not marked done.
   */
  public function testRunThatDiesLeavesTheWeekToDo(): void {
    $this->settledRows(3);
    $dying = function () {
      throw new \RuntimeException('node down');
    };
    $client = new Client(['handler' => HandlerStack::create(new MockHandler(array_fill(0, 50, $dying)))]);
    $reconciler = new Reconciler(\Drupal::database(), $client, new HttpFactory(), $this->container->get('datetime.time'), $this->container->get('state'), new NullLogger(), $this->container->get('event_dispatcher'));
    $reconciler->cron();
    $this->assertSame(0, (int) \Drupal::state()->get('x402_pay.reconciled', 0));
  }

  /**
   * The batch size is a declared limit.
   */
  public function testTheBatchIsBounded(): void {
    $this->assertGreaterThanOrEqual(50, Reconciler::BATCH);
    $this->assertLessThanOrEqual(500, Reconciler::BATCH);
  }

  // --- 3. Listeners hear what the reconciler changed ---

  /**
   * A row the reconciler changes is dispatched once, with its new outcome.
   */
  public function testChangedRowIsDispatched(): void {
    $heard = [];
    $this->container->get('event_dispatcher')->addListener(ReconcileEvent::class, function (ReconcileEvent $e) use (&$heard): void {
      $heard[] = [$e->id, $e->outcome, $e->entry['status'], $e->entry['error'], $e->previous['error']];
    });
    $mined = $this->row('failed', 'settlement_pending', '0x' . str_repeat('a', 64));
    $waiting = $this->row('failed', 'settlement_pending', '0x' . str_repeat('c', 64));
    $this->reconciler([str_repeat('a', 64) => ['status' => '0x1', 'logs' => []]])->pending();
    $this->assertSame([[$mined, 'settled', 'settled', Reconciler::REFUND, 'settlement_pending']], $heard, 'Only the row that changed.');
    // A second run changes nothing and says nothing.
    $this->reconciler([str_repeat('a', 64) => ['status' => '0x1', 'logs' => []]])->pending();
    $this->assertCount(1, $heard);
    $this->assertNotContains($waiting, array_column($heard, 0));
  }

  /**
   * A listener that throws does not stop the reconciler.
   */
  public function testThrowingListenerDoesNotStopTheRun(): void {
    $this->container->get('event_dispatcher')->addListener(ReconcileEvent::class, fn() => throw new \RuntimeException('listener down'));
    $a = $this->row('failed', 'settlement_pending', '0x' . str_repeat('a', 64));
    $b = $this->row('failed', 'settlement_pending', '0x' . str_repeat('b', 64));
    $this->reconciler([
      str_repeat('a', 64) => ['status' => '0x1', 'logs' => []],
      str_repeat('b', 64) => ['status' => '0x0', 'logs' => []],
    ])->pending();
    $this->assertSame(['settled', Reconciler::REFUND], $this->outcome($a));
    $this->assertSame(['failed', 'transaction_reverted'], $this->outcome($b));
  }

  // --- 4. Refused-payments limit counts the buyer's mistakes ---

  /**
   * A real payment for the offer, with a fresh nonce each time.
   */
  private function paidRequest(array $req): Request {
    $buyer = new EvmExact(new Signer('0x5de4111afa1a4b94908f83103eb1f1706367c2e68ca870fc3fb9a804cdab365a'));
    $required = ['resource' => ['url' => 'https://example.com/a'], 'accepts' => [$req]];
    return Request::create('https://example.com/a', server: ['HTTP_' . str_replace('-', '_', strtoupper(PaymentHeaders::SIGNATURE)) => PaymentHeaders::encode($buyer->pay($required, $req))]);
  }

  /**
   * Settles with $receipt, verifying every payment.
   */
  private function facilitator(array $receipt): void {
    $facilitator = $this->createMock(Facilitator::class);
    $facilitator->method('verify')->willReturn([
      'isValid' => TRUE,
      'payer' => '0x857b06519E91e3A54538791bDbb0E22373e36b66',
    ]);
    $facilitator->method('settle')->willReturn($receipt);
    $facilitators = $this->createMock(Facilitators::class);
    $facilitators->method('for')->willReturn($facilitator);
    $this->container->set('x402_pay.facilitators', $facilitators);
  }

  /**
   * Settles that fail on the facilitator's side never lock a buyer out.
   */
  public function testFacilitatorFailuresDoNotCountAgainstTheBuyer(): void {
    $this->config('x402_pay.settings')->set('refused_payments', 2)->save();
    $this->facilitator([
      'success' => FALSE,
      'errorReason' => 'unexpected_settle_error',
      'transaction' => '',
      'network' => 'eip155:5042002',
    ]);
    $req = Networks::requirements('eip155:5042002', '0.01', self::PAY_TO);
    $gate = $this->container->get('x402_pay.gate');
    $statuses = [];
    for ($i = 0; $i < 5; $i++) {
      $statuses[] = $gate->handle($this->paidRequest($req), $req, ['url' => 'https://example.com/a'], NULL, fn() => new HttpResponse('paid'))->getStatusCode();
    }
    $this->assertNotContains(429, $statuses);
  }

  /**
   * The buyer's own mistakes still count: a malformed payment.
   */
  public function testTheBuyersMistakesStillCount(): void {
    $this->config('x402_pay.settings')->set('refused_payments', 2)->save();
    $req = Networks::requirements('eip155:5042002', '0.01', self::PAY_TO);
    $gate = $this->container->get('x402_pay.gate');
    $bad = fn() => $gate->handle(
      Request::create('https://example.com/a', server: ['HTTP_' . str_replace('-', '_', strtoupper(PaymentHeaders::SIGNATURE)) => 'not a payment']),
      $req, ['url' => 'https://example.com/a'], NULL, fn() => new HttpResponse('paid'),
    )->getStatusCode();
    $this->assertSame([400, 400, 429], [$bad(), $bad(), $bad()]);
  }

  /**
   * What is not the buyer's fault is declared; everything else counts.
   */
  public function testTheSellersFaultsAreDeclared(): void {
    foreach ([
      'unexpected_settle_error',
      'unexpected_verify_error',
      'facilitator_unavailable',
      'settlement_pending',
      'ledger_unavailable',
      'payments_paused',
    ] as $reason) {
      $this->assertContains($reason, PaymentGate::NOT_BUYER_FAULTS, $reason);
    }
    $this->assertNotContains('insufficient_funds', PaymentGate::NOT_BUYER_FAULTS);
  }

  /**
   * A refusal for a reason no list names still counts.
   *
   * The list is of the seller's faults, not of the buyer's.
   */
  public function testAnUnlistedBuyerRefusalCounts(): void {
    $this->config('x402_pay.settings')->set('refused_payments', 2)->save();
    $facilitator = $this->createMock(Facilitator::class);
    $facilitator->method('verify')->willReturn([
      'isValid' => FALSE,
      'invalidReason' => 'execution reverted: transfer amount exceeds balance',
    ]);
    $facilitators = $this->createMock(Facilitators::class);
    $facilitators->method('for')->willReturn($facilitator);
    $this->container->set('x402_pay.facilitators', $facilitators);
    $req = Networks::requirements('eip155:5042002', '0.01', self::PAY_TO);
    $gate = $this->container->get('x402_pay.gate');
    $statuses = [];
    for ($i = 0; $i < 3; $i++) {
      $statuses[] = $gate->handle(
        $this->paidRequest($req),
        $req,
        ['url' => 'https://example.com/a'],
        NULL,
        fn() => new HttpResponse('paid'),
      )->getStatusCode();
    }
    $this->assertSame(429, $statuses[2], json_encode($statuses));
  }

  /**
   * A row the chain cannot judge does not stop the weekly check.
   */
  public function testOneSilentRowDoesNotStallTheWeek(): void {
    $this->row('settled', NULL, '', 3600, self::NONCE);
    $this->settledRows(3);
    $reconciler = $this->reconciler();
    $reconciler->cron();
    $reconciler->cron();
    $this->assertSame(3, $this->receiptsAsked(), 'Every real sale is checked.');
    $this->assertGreaterThan(0, (int) \Drupal::state()->get('x402_pay.reconciled', 0));
  }

}
