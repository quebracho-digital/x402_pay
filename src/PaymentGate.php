<?php

declare(strict_types=1);

namespace Drupal\x402_pay;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Site\Settings;
use Drupal\x402_pay\Event\PaymentEvent;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Quebracho\X402\Bazaar;
use Quebracho\X402\EvmExact;
use Quebracho\X402\FacilitatorException;
use Quebracho\X402\Field;
use Quebracho\X402\OfacSdn;
use Quebracho\X402\PaymentHeaders;
use Quebracho\X402\Seller;
use Quebracho\X402\Settlement;
use Quebracho\X402\Signer;
use Quebracho\X402\SolanaExact;
use Symfony\Bridge\PsrHttpMessage\HttpFoundationFactoryInterface;
use Symfony\Bridge\PsrHttpMessage\HttpMessageFactoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Charges for a Drupal response over x402, and settles only on a 2xx.
 *
 * The protocol (402, verifying the payment, claiming it once, settling only
 * a 2xx, the receipt header) is the library's X402Middleware. This class is
 * what is Drupal's around it: the price and payTo of this request, the
 * facilitator the site configured, the payment log and event, the deadline,
 * the stop switch,
 * Server-Timing, and the bridge between Symfony and PSR-7 messages.
 *
 * The flow: verify, claim, run the handler, 2xx? settle, hand over the body
 * only once the money settled. A failed handler costs the buyer nothing; a
 * failed settlement gets the buyer nothing.
 */
class PaymentGate {

  /**
   * The default of the refused_payments setting.
   *
   * Refused payments one visitor (IP) may send per window. Each costs us a
   * node call. Per IP, not per payer: before verifying, the payer is whatever
   * the request claims.
   */
  private const REFUSALS = 30;

  /**
   * The refusal reasons that are not the buyer's doing.
   *
   * Every other refusal of a paying request counts toward the limit: a
   * malformed payment, a signature, amount, recipient or time that does not
   * match, and what only the facilitator knows (insufficient funds, a spent
   * nonce) in whatever free text it says it. What fails on the facilitator's
   * or the site's side must not lock the buyer out.
   */
  public const array NOT_BUYER_FAULTS = [
    'unexpected_settle_error',
    'unexpected_verify_error',
    'invalid_settle_response',
    Settlement::UNAVAILABLE,
    'settlement_pending',
    'ledger_unavailable',
    'reference_unavailable',
    'payments_paused',
    Stop::REASON,
  ];

  /**
   * The window of the refused payments limit, in seconds.
   */
  private const WINDOW = 3600;

  public function __construct(
    private readonly Facilitators $facilitators,
    private readonly PaymentLog $log,
    private readonly ClaimStore $claims,
    private readonly HttpFactory $psr17,
    private readonly HttpMessageFactoryInterface $psrFactory,
    private readonly HttpFoundationFactoryInterface $foundationFactory,
    private readonly ?EventDispatcherInterface $eventDispatcher = NULL,
    private readonly ?Settings $settings = NULL,
    private readonly ?FloodInterface $flood = NULL,
    private readonly ?ConfigFactoryInterface $configFactory = NULL,
    private readonly ?OfacSdn $ofac = NULL,
    private readonly ?Stop $stop = NULL,
  ) {}

  /**
   * Charges for the handler's response: 402, verify, run, settle.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The buyer's request, with PAYMENT-SIGNATURE once it pays.
   * @param array $requirements
   *   The x402 PaymentRequirements the buyer may pick from: one (scheme,
   *   network, amount, asset, payTo, maxTimeoutSeconds, extra), or a list of
   *   them, e.g. one per currency, all on one network. Set by the caller, so
   *   price and payTo can differ per listing.
   * @param array $resource
   *   url, description, mimeType; entity_type and entity_id, logged only.
   * @param \Quebracho\X402\Signer|null $seller
   *   The payTo key, for the facilitator's seller proof; NULL when a Circle
   *   API key authenticates instead.
   * @param callable $handler
   *   Produces the paid response. Runs only after the payment verified.
   * @param array $extensions
   *   The 402's extensions by name, e.g. `bazaar` (Delivery::extensions());
   *   none by default. Left out with a library release that takes none.
   */
  public function handle(Request $request, array $requirements, array $resource, ?Signer $seller, callable $handler, array $extensions = []): Response {
    // Paused by hand (Stop): nothing is quoted, verified, claimed or charged.
    // Asked here for both switches, before the facilitator is even built; the
    // library asks its own again below, just before it settles.
    if ($this->stop?->engaged()) {
      return new JsonResponse(['error' => Stop::REASON], 503, ['Retry-After' => '300']);
    }
    // One offer, as callers always passed it, or a list of them.
    $offers = isset($requirements['network']) ? [$requirements] : array_values($requirements);
    if (!$offers) {
      throw new \InvalidArgumentException('The gate needs at least one offer to charge.');
    }
    $requirements = $offers[0];
    $paying = $request->headers->has(PaymentHeaders::SIGNATURE);
    $limit = (int) ($this->configFactory?->get('x402_pay.settings')->get('refused_payments') ?? self::REFUSALS);
    if ($paying && $this->flood && $limit > 0 && !$this->flood->isAllowed('x402_pay.refused_payment', $limit, self::WINDOW)) {
      return new JsonResponse(['error' => 'Too many refused payments: try again later'], 429, ['Retry-After' => (string) self::WINDOW]);
    }
    $timings = [];
    // What happened, for the log: filled by the steps below as they run.
    $run = new \stdClass();
    $run->handlerStatus = NULL;
    $run->settlement = NULL;
    $run->payer = NULL;
    $run->error = NULL;
    $run->unavailable = NULL;

    try {
      // On Solana the buyer builds the transaction around the fee payer of
      // the facilitator that sponsors it, so the 402 names it.
      if (str_starts_with($requirements['network'], 'solana:') && empty($requirements['extra']['feePayer'])) {
        $feePayer = $this->facilitators->feePayer($requirements['network'])
          ?? throw new FacilitatorException('it names no fee payer for ' . $requirements['network']);
        foreach ($offers as $i => $offer) {
          $offers[$i]['extra']['feePayer'] ??= $feePayer;
        }
      }
      $facilitator = $this->facilitators->for($requirements['network'], $seller);
    }
    catch (FacilitatorException $e) {
      return new JsonResponse(['error' => 'Payment facilitator unavailable: ' . $e->getMessage()], 502);
    }
    $timed = function (string $step, callable $do) use (&$timings): mixed {
      $start = hrtime(TRUE);
      try {
        return $do();
      }
      finally {
        $timings[$step] = round((hrtime(TRUE) - $start) / 1e6, 1);
      }
    };

    // What the chain alone knows (balance, a spent nonce) is the
    // facilitator's to say; the signature and the terms the library checked.
    $verify = function (array $payment, array $req) use ($facilitator, $timed, $run): ?string {
      try {
        $verified = $timed('verify', fn() => $facilitator->verify($payment, $req));
      }
      catch (FacilitatorException $e) {
        $run->unavailable = $e->getMessage();
        return 'facilitator_unavailable';
      }
      $run->payer = $verified['payer'] ?? NULL;
      // The library reads this strictly: NULL approves, a non-empty string
      // refuses. Anything else would be refused as unexpected_verify_error.
      $reason = $verified['invalidReason'] ?? NULL;
      return empty($verified['isValid']) ? (is_string($reason) && $reason !== '' ? $reason : 'invalid_payment') : NULL;
    };

    $settle = function (array $payment, array $req) use ($facilitator, $timed, $run): array {
      try {
        $receipt = $timed('settle', fn() => $facilitator->settle($payment, $req));
      }
      catch (FacilitatorException $e) {
        // Recorded so the response keeps the facilitator's own message.
        $run->unavailable = $e->getMessage();
        $receipt = [
          'success' => FALSE,
          'errorReason' => 'facilitator_unavailable',
          'transaction' => '',
          'network' => $req['network'],
        ];
      }
      $run->settlement = $receipt;
      if (empty($receipt['success'])) {
        // Nothing broadcast: the same payment may be offered again. A
        // transaction sent but not confirmed (settlement_pending) stays
        // claimed, since it may still land.
        // The same for a failure that may have moved money (the facilitator
        // sent it and timed out): the buyer must sign anew, not retry.
        if (($receipt['transaction'] ?? '') === '' && !in_array($receipt['errorReason'] ?? '', Settlement::MAY_HAVE_MOVED, TRUE)) {
          $this->claims->release(Settlement::key($payment));
        }
        return $receipt;
      }
      return [
        'success' => TRUE,
        'transaction' => $receipt['transaction'],
        'network' => $receipt['network'] ?? $req['network'],
        'payer' => $receipt['payer'] ?? $run->payer,
      ];
    };

    // The payment is already decoded and verified when the handler runs.
    $payment = fn(): array => PaymentHeaders::decode((string) $request->headers->get(PaymentHeaders::SIGNATURE));
    $release = fn() => $this->claims->release(Settlement::key($payment()));
    $overDeadline = $this->deadline($request);
    $paid = function () use ($handler, $timed, $run, $release, $overDeadline): ResponseInterface {
      $response = $timed('handler', $handler);
      $run->handlerStatus = $response->getStatusCode();
      // After settling (the upfront flow) the money moved: keep the claim.
      $unspent = $run->settlement === NULL;
      if (!$response->isSuccessful()) {
        // Nothing delivered, nothing charged: the payment is still good.
        $unspent && $release();
      }
      elseif ($unspent && $overDeadline && $overDeadline()) {
        // A proxy that drops slow responses (Cloudflare's tunnel: 524 at
        // 100 s) leaves the buyer without the body, so charging them would
        // be for nothing.
        $run->error = 'deadline';
        $release();
        $response = new JsonResponse(['error' => 'Took too long: not charged, try a smaller input'], 504);
      }
      return $this->psrFactory->createResponse($response);
    };
    $inner = new class($paid) implements RequestHandlerInterface {

      public function __construct(private readonly \Closure $run) {}

      /**
       * {@inheritdoc}
       */
      public function handle(ServerRequestInterface $request): ResponseInterface {
        return ($this->run)();
      }

    };

    // The library's sale, built by name (Seller): our claims table, our
    // verify and settle around the facilitator, the list of sanctioned
    // addresses cron keeps fresh, and the library's own stop switch.
    $seller = Seller::with([new EvmExact(), new SolanaExact()], $settle, $this->psr17, $this->psr17)
      ->claims($this->claims->__invoke(...))
      ->verify($verify);
    $seller = $this->eventDispatcher ? $seller->events($this->eventDispatcher) : $seller;
    // Without it: the list that ships with the library.
    $seller = $this->ofac ? $seller->ofac($this->ofac) : $seller;
    $seller = $this->stop ? $seller->stop($this->stop->library()) : $seller;
    $middleware = $seller->http(
      fn() => $offers,
      fn() => array_intersect_key($resource, array_flip(['url', 'description', 'mimeType'])),
      // The 402's extensions (Delivery::extensions()): only a release of the
      // library that takes them (Bazaar came with them) is handed any.
      ...($extensions && class_exists(Bazaar::class) ? ['extensions' => fn() => $extensions] : []),
    );
    $response = $this->foundationFactory->createResponse($middleware->process($this->psrFactory->createRequest($request), $inner));

    if ($run->unavailable !== NULL) {
      // The facilitator, not the buyer, is the problem: 502, as before.
      $response = new JsonResponse(['error' => 'Payment facilitator unavailable: ' . $run->unavailable], 502);
    }
    if ($paying && $this->buyerRefused($response)) {
      $this->flood?->register('x402_pay.refused_payment', self::WINDOW);
    }
    $this->recordRun($request, $this->offerPaid($request, $offers), $resource, $run);
    $steps = array_map(fn($step, $ms) => "x402-$step;dur=$ms", array_keys($timings), $timings);
    $response->headers->set('Server-Timing', implode(', ', $steps));
    return $response;
  }

  /**
   * Whether the response refuses the payment for a reason that is the buyer's.
   *
   * A 400 is a payment that could not even be read; a 402 says why in its
   * `error`, in the body and in the PAYMENT-REQUIRED header: any reason that
   * NOT_BUYER_FAULTS does not name counts.
   */
  private function buyerRefused(Response $response): bool {
    $status = $response->getStatusCode();
    if ($status === 400) {
      return TRUE;
    }
    if ($status !== 402) {
      return FALSE;
    }
    $error = json_decode((string) $response->getContent(), TRUE)['error'] ?? NULL;
    if (!is_string($error) && $response->headers->has(PaymentHeaders::REQUIRED)) {
      try {
        $error = PaymentHeaders::decode((string) $response->headers->get(PaymentHeaders::REQUIRED))['error'] ?? NULL;
      }
      catch (\Throwable) {
        $error = NULL;
      }
    }
    return !is_string($error) || !in_array($error, self::NOT_BUYER_FAULTS, TRUE);
  }

  /**
   * The offer the payment took, among the ones made: the first when none.
   *
   * The library matches it the same way, so the log says what was charged.
   */
  private function offerPaid(Request $request, array $offers): array {
    try {
      $payment = PaymentHeaders::decode((string) $request->headers->get(PaymentHeaders::SIGNATURE));
    }
    catch (\Throwable) {
      return $offers[0];
    }
    return Settlement::offer($offers, $payment['accepted'] ?? NULL) ?? $offers[0];
  }

  /**
   * Logs the outcome of a payment that reached the handler or the settle.
   *
   * A 402 for a missing, invalid or repeated payment is not an attempt to
   * sell, and is not logged.
   */
  private function recordRun(Request $request, array $requirements, array $resource, \stdClass $run): void {
    $settlement = $run->settlement;
    if ($run->handlerStatus === NULL && $settlement === NULL) {
      return;
    }
    $authorization = $this->authorization($request);
    $entry = [
      'resource' => $resource['url'],
      'network' => $requirements['network'],
      'amount' => $requirements['amount'],
      'asset' => $requirements['asset'] ?? NULL,
      'pay_to' => $requirements['payTo'],
      // Whoever signed, not whoever the facilitator says: the library has
      // checked the signature, and the reconciler checks the chain against it.
      'payer' => $authorization['from'] ?? $settlement['payer'] ?? $run->payer,
      'handler_status' => $run->handlerStatus,
      'transaction' => $this->hash($requirements['network'], $settlement['transaction'] ?? NULL),
      'entity_type' => $resource['entity_type'] ?? NULL,
      'entity_id' => $resource['entity_id'] ?? NULL,
      'nonce' => $authorization['nonce'] ?? NULL,
      'valid_before' => $authorization['validBefore'] ?? NULL,
    ];
    if ($settlement === NULL) {
      $this->record($request, ['status' => 'not_settled', 'error' => $run->error] + $entry);
    }
    elseif (!empty($settlement['success'])) {
      $failed = $run->handlerStatus !== NULL && ($run->handlerStatus < 200 || $run->handlerStatus >= 300);
      $error = $failed ? Reconciler::REFUND : NULL;
      $this->record($request, ['status' => 'settled', 'error' => $error] + $entry);
    }
    elseif ($run->handlerStatus !== NULL) {
      // Delivered but not paid: the body was withheld.
      $this->record($request, ['status' => 'failed', 'error' => $settlement['errorReason'] ?? NULL] + $entry);
    }
    elseif (($settlement['transaction'] ?? '') !== '' || in_array($settlement['errorReason'] ?? '', Settlement::MAY_HAVE_MOVED, TRUE)) {
      // The upfront flow settled before the handler, and the transaction was
      // sent but not confirmed, or the facilitator timed out after sending
      // it: the money may still move, so the buyer may have paid and got
      // nothing. Logged for the reconciler. A refusal that cannot have moved
      // money (an invalid payment, say) is not logged.
      $this->record($request, [
        'status' => 'failed',
        'error' => $settlement['errorReason'] ?? NULL,
        'handler_status' => 0,
      ] + $entry);
    }
  }

  /**
   * The signed EIP-3009 authorization of the request: signer, nonce, deadline.
   *
   * @return array{from?: string, nonce?: string, validBefore?: int}
   *   Empty when the request pays another way or carries no payment.
   */
  private function authorization(Request $request): array {
    try {
      $payment = PaymentHeaders::decode((string) $request->headers->get(PaymentHeaders::SIGNATURE));
    }
    catch (\Throwable) {
      return [];
    }
    $authorization = $payment['payload']['authorization'] ?? [];
    $found = [];
    $from = $authorization['from'] ?? NULL;
    if (Field::is(Field::ADDRESS, $from)) {
      $found['from'] = $from;
    }
    $nonce = $authorization['nonce'] ?? NULL;
    if (Field::is(Field::BYTES32, $nonce)) {
      $found['nonce'] = strtolower($nonce);
    }
    $until = $authorization['validBefore'] ?? NULL;
    if ((is_string($until) || is_int($until)) && Field::is(Field::TIMESTAMP, (string) $until)) {
      $found['validBefore'] = (int) $until;
    }
    return $found;
  }

  /**
   * A transaction hash as the log keeps it: lower case on EVM networks.
   *
   * The node answers to any case, so the same transaction must not look like
   * two when the reconciler counts who cites it.
   */
  private function hash(string $network, ?string $transaction): ?string {
    return $transaction !== NULL && str_starts_with($network, 'eip155:') ? strtolower($transaction) : $transaction;
  }

  /**
   * A check for whether the request has run past the site's deadline.
   *
   * Off unless settings.php sets it, e.g. $settings['x402_pay_deadline'] = 95;
   * ponytail: one limit for the whole site; long jobs go async later.
   */
  private function deadline(Request $request): ?\Closure {
    $deadline = $this->settings?->get('x402_pay_deadline');
    $started = (float) $request->server->get('REQUEST_TIME_FLOAT', microtime(TRUE));
    return $deadline ? fn(): bool => microtime(TRUE) - $started > $deadline : NULL;
  }

  /**
   * Logs an outcome, then tells whoever listens (PaymentEvent).
   */
  private function record(Request $request, array $entry): void {
    $this->log->record($entry);
    $this->eventDispatcher?->dispatch(new PaymentEvent($entry, $request));
  }

}
