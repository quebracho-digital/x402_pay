<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\x402_pay\Event\PaymentEvent;
use Drupal\x402_pay\Facilitators;
use Drupal\x402_pay\PaymentGate;
use Drupal\x402_pay\PaymentLog;
use Drupal\x402_pay\Reconciler;
use Drupal\x402_pay\Stop;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Quebracho\X402\A2a;
use Quebracho\X402\A2aCall;
use Quebracho\X402\A2aError;
use Quebracho\X402\A2aServer;
use Quebracho\X402\A2aTaskStore;
use Quebracho\X402\AgentCard;
use Quebracho\X402\EvmExact;
use Quebracho\X402\Facilitator;
use Quebracho\X402\FacilitatorException;
use Quebracho\X402\Field;
use Quebracho\X402\LedgerUnavailableException;
use Quebracho\X402\OfacSdn;
use Quebracho\X402\PaymentLedger;
use Quebracho\X402\Settlement;
use Quebracho\X402\SolanaExact;
use Quebracho\X402\X402A2aMiddleware;
use Symfony\Bridge\PsrHttpMessage\HttpFoundationFactoryInterface;
use Symfony\Bridge\PsrHttpMessage\HttpMessageFactoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The site's A2A server, charged over x402, and what is Drupal's around it.
 *
 * The protocol (the card, JSON-RPC, tasks, the payment-required task, the
 * payment checked against what was offered, the claim, settling only a
 * completed task, the receipt) is the library's A2aServer and
 * X402A2aMiddleware. As in PaymentGate, what is Drupal's: the skills, the
 * facilitator the site configured per network, the ledger and task store in
 * the database, the stop switch, OFAC's list, and x402_pay's payment log and
 * event. Messages come in and out as PSR-7 through the module's bridge.
 */
final class A2aGate {

  /**
   * The version the agent card announces.
   */
  private const VERSION = '1.0.0';

  /**
   * The window of both limits, in seconds: x402_pay's own.
   */
  private const WINDOW = 3600;

  /**
   * The default of the refused_payments setting, as in PaymentGate.
   */
  private const REFUSALS = 30;

  /**
   * The content types a JSON-RPC body may have.
   */
  private const TYPES = ['application/json', 'application/a2a+json'];

  public function __construct(
    private readonly Skills $skills,
    private readonly A2aTaskStore $tasks,
    private readonly PaymentLedger $ledger,
    private readonly ProductSkill $products,
    private readonly Facilitators $facilitators,
    private readonly PaymentLog $log,
    private readonly HttpFactory $psr17,
    private readonly HttpMessageFactoryInterface $psrFactory,
    private readonly HttpFoundationFactoryInterface $foundationFactory,
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly ConfigFactoryInterface $config,
    private readonly UrlGeneratorInterface $urlGenerator,
    private readonly FloodInterface $flood,
    private readonly OfacSdn $ofac,
    private readonly Stop $stop,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Answers a request to the card or to /a2a.
   */
  public function handle(Request $request): Response {
    if ($request->isMethod('POST') && !in_array(strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0])), self::TYPES, TRUE)) {
      // A form or text POST of another site's page needs no preflight; JSON
      // does, and is never granted.
      return new JsonResponse(['error' => 'Unsupported Media Type'], 415);
    }
    $psr = $this->psrFactory->createRequest($request);
    $submitted = $this->submitted($psr);
    if ($submitted !== NULL && !$this->refusalsAllowed()) {
      // Before anything is verified: a refused payment costs a node call.
      return new JsonResponse(A2a::error($submitted->id, X402A2aMiddleware::PAUSED, 'Too many refused payments: try again later', ['reason' => 'too_many_refused_payments']));
    }
    $run = new PaymentRun();
    $server = new A2aServer(new SkillExecutor($this->skills), $this->tasks, $this->card(), $this->psr17, $this->psr17, logger: $this->logger);
    // Read before it runs: a paid task's offer is gone from the store after.
    $paying = $this->paying($psr);
    $response = $this->foundationFactory->createResponse($this->middleware($run)->process($psr, $server));
    if ($submitted !== NULL && $this->refused($response)) {
      $this->flood->register('x402_pay.refused_payment', self::WINDOW);
    }
    if ($paying !== NULL && $run->settlement !== NULL) {
      $this->record($request, $paying, $run, $response);
    }
    return $request->isMethod('GET') ? $this->cacheable($response) : $response;
  }

  /**
   * The card as a response the cache can hold and purge.
   *
   * It depends on the site's name and slogan, on this module's settings and
   * on what the skill providers say; a change to any purges it. No public
   * max-age: nothing could purge a browser's copy.
   */
  private function cacheable(Response $response): Response {
    if ($response->getStatusCode() !== 200) {
      return $response;
    }
    $cacheable = new CacheableJsonResponse((string) $response->getContent(), 200, [], TRUE);
    $cacheable->getCacheableMetadata()
      ->setCacheTags(array_merge(['config:system.site', 'config:x402_pay_a2a.settings'], $this->skills->cacheTags()))
      ->setCacheContexts(['url.site'])
      ->setCacheMaxAge(Cache::PERMANENT);
    return $cacheable;
  }

  /**
   * The SendMessage that submits a payment, if the request is one.
   */
  private function submitted(ServerRequestInterface $psr): ?A2aCall {
    if ($psr->getMethod() !== 'POST') {
      return NULL;
    }
    try {
      $call = A2a::parse($psr);
    }
    catch (A2aError) {
      return NULL;
    }
    return $call->method === A2a::SEND_MESSAGE && $call->message !== NULL && A2a::paymentStatus($call->message) === A2a::PAYMENT_SUBMITTED ? $call : NULL;
  }

  /**
   * Whether this visitor may still send a payment that gets refused.
   *
   * The limit of x402_pay: the same flood event, setting and window as
   * over HTTP.
   */
  private function refusalsAllowed(): bool {
    $limit = (int) ($this->config->get('x402_pay.settings')->get('refused_payments') ?? self::REFUSALS);
    return $limit <= 0 || $this->flood->isAllowed('x402_pay.refused_payment', $limit, self::WINDOW);
  }

  /**
   * Whether the answer to a payment refuses it for the buyer's own reason.
   *
   * Every refusal counts but the ones PaymentGate::NOT_BUYER_FAULTS names:
   * a task asking for payment again with a failed receipt, or an error that
   * says the payment was not valid.
   */
  private function refused(Response $response): bool {
    $body = json_decode((string) $response->getContent(), TRUE);
    if (!is_array($body)) {
      return FALSE;
    }
    if (($body['error']['code'] ?? NULL) === A2a::INVALID_PARAMS) {
      return TRUE;
    }
    $metadata = $body['result']['status']['message']['metadata'] ?? NULL;
    if (!is_array($metadata) || ($metadata[A2a::STATUS] ?? NULL) !== A2a::PAYMENT_FAILED) {
      return FALSE;
    }
    $reason = $metadata[A2a::REQUIRED]['error'] ?? NULL;
    return !is_string($reason) || !in_array($reason, PaymentGate::NOT_BUYER_FAULTS, TRUE);
  }

  /**
   * The agent card: the site's name, /a2a, and every skill.
   */
  private function card(): AgentCard {
    $site = $this->config->get('system.site');
    $description = trim((string) $this->config->get('x402_pay_a2a.settings')->get('description'))
      ?: trim((string) $site->get('slogan'))
      ?: 'Sells to AI agents, paid with x402.';
    return new AgentCard(
      trim((string) $site->get('name')) ?: 'Drupal',
      $description,
      $this->url(),
      self::VERSION,
      $this->skills->cards(),
    );
  }

  /**
   * The absolute URL of /a2a, always https: a card cannot say anything else.
   */
  private function url(): string {
    $url = (string) $this->urlGenerator->generateFromRoute('x402_pay_a2a.rpc', [], ['absolute' => TRUE]);
    return preg_replace('#^http://#i', 'https://', $url);
  }

  /**
   * The library's middleware, built by hand for this request.
   */
  private function middleware(PaymentRun $run): X402A2aMiddleware {
    $facilitator = fn(array $req): Facilitator => $this->facilitators->for((string) $req['network'], $this->products->seller((string) $req['payTo']));

    // What the chain alone knows (balance, a spent nonce) is the
    // facilitator's to say; the signature and the terms the library checked.
    $verify = function (array $payment, array $req) use ($facilitator, $run): ?string {
      try {
        $verified = $facilitator($req)->verify($payment, $req);
      }
      catch (FacilitatorException $e) {
        $this->logger->error('Facilitator unavailable to verify: @message', ['@message' => $e->getMessage()]);
        return 'facilitator_unavailable';
      }
      $run->payer = is_string($verified['payer'] ?? NULL) ? $verified['payer'] : NULL;
      $reason = $verified['invalidReason'] ?? NULL;
      return empty($verified['isValid']) ? (is_string($reason) && $reason !== '' ? $reason : 'invalid_payment') : NULL;
    };

    $settle = function (array $payment, array $req) use ($facilitator, $run): array {
      try {
        $receipt = $facilitator($req)->settle($payment, $req);
      }
      catch (FacilitatorException $e) {
        $this->logger->error('Facilitator unavailable to settle: @message', ['@message' => $e->getMessage()]);
        $receipt = [
          'success' => FALSE,
          'errorReason' => 'facilitator_unavailable',
          'transaction' => '',
          'network' => $req['network'],
        ];
      }
      $run->settlement = $receipt;
      if (empty($receipt['success'])) {
        return $receipt;
      }
      return [
        'success' => TRUE,
        'transaction' => $receipt['transaction'],
        'network' => $receipt['network'] ?? $req['network'],
        'payer' => $receipt['payer'] ?? $run->payer,
      ];
    };

    return new X402A2aMiddleware(
      schemes: [new EvmExact(), new SolanaExact()],
      price: $this->price(...),
      tasks: $this->tasks,
      ledger: $this->ledger,
      responses: $this->psr17,
      streams: $this->psr17,
      settle: $settle,
      events: $this->eventDispatcher,
      verify: $verify,
      resource: $this->resource(...),
      validate: $this->offerAllowed(...),
      ofac: $this->ofac,
      stop: $this->stop->library(),
    );
  }

  /**
   * The resource the offer for a message names: its skill's, else /a2a.
   *
   * @param array<string, mixed> $message
   *   The message, canonical.
   *
   * @return array<string, string>
   *   url, and description and mimeType when the skill says them.
   */
  private function resource(array $message): array {
    try {
      $skill = $this->skills->requested($message);
      $resource = $skill instanceof ResourceAwareSkillInterface ? $skill->resource($message) : NULL;
    }
    catch (A2aError) {
      $resource = NULL;
    }
    return $resource ?? ['url' => $this->url()];
  }

  /**
   * Counts an offer against the visitor's hourly limit, before it is stored.
   *
   * Only a priced message gets here: free skills are never limited.
   *
   * @param array<string, mixed> $message
   *   The message about to be offered.
   *
   * @return string|null
   *   Always NULL: the message is never invalid, only too many of them.
   *
   * @throws \Quebracho\X402\A2aError
   *   -32000, reason too_many_offers, when the visitor is over the limit.
   */
  private function offerAllowed(array $message): ?string {
    $limit = (int) ($this->config->get('x402_pay_a2a.settings')->get('offers_per_hour') ?? 0);
    if ($limit > 0) {
      if (!$this->flood->isAllowed('x402_pay_a2a.offer', $limit, self::WINDOW)) {
        throw new A2aError('Too many offers: try again later', X402A2aMiddleware::PAUSED, NULL, ['reason' => 'too_many_offers']);
      }
      $this->flood->register('x402_pay_a2a.offer', self::WINDOW);
    }
    return NULL;
  }

  /**
   * What the message costs: the skill it names, and nothing while paused.
   *
   * @param array<string, mixed> $message
   *   The message, canonical.
   *
   * @return array<int, array<string, mixed>>|null
   *   The offers, or NULL when free.
   *
   * @throws \Quebracho\X402\A2aError
   *   INVALID_PARAMS: no such skill, or what the skill refuses; the pause.
   */
  private function price(array $message): ?array {
    $accepts = $this->skills->requested($message)->price($message);
    // The library's own switch is a file; the module's is the database too.
    if ($accepts !== NULL && $this->stop->engaged()) {
      throw new A2aError('Payments are paused', X402A2aMiddleware::PAUSED, NULL, ['reason' => Stop::REASON]);
    }
    return $accepts;
  }

  /**
   * What a payment on a task is about to buy, read from the offered task.
   *
   * @return array<string, mixed>|null
   *   offer (what was offered and the buyer took), resource (its URL),
   *   payment, and the original message; NULL for anything that is not a
   *   payment on a task for sale.
   */
  private function paying(ServerRequestInterface $psr): ?array {
    if ($psr->getMethod() !== 'POST') {
      return NULL;
    }
    try {
      $call = A2a::parse($psr);
      $message = $call->message;
      $taskId = $message['taskId'] ?? NULL;
      if ($call->method !== A2a::SEND_MESSAGE || !is_string($taskId) || A2a::paymentStatus($message) !== A2a::PAYMENT_SUBMITTED) {
        return NULL;
      }
      $payment = A2a::payment($message);
      $record = $this->tasks->get($taskId);
    }
    catch (A2aError) {
      return NULL;
    }
    catch (LedgerUnavailableException $e) {
      // The payment goes on without a record of what was bought: the sale
      // would not be logged, which the site's owner must hear about.
      $this->logger->error('Cannot read the task of a payment, so its settlement will not be logged: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
    $accepts = $record['x402']['accepts'] ?? NULL;
    if ($payment === NULL || !is_array($accepts) || $accepts === []) {
      return NULL;
    }
    $offer = Settlement::offer($accepts, $payment['accepted'] ?? NULL, [new EvmExact(), new SolanaExact()]);
    $resource = $record['task']['status']['message']['metadata'][A2a::REQUIRED]['resource']['url'] ?? NULL;
    if ($offer === NULL || !is_string($resource)) {
      return NULL;
    }
    $data = Messages::data(is_array($record['x402']['message'] ?? NULL) ? $record['x402']['message'] : []);
    return ['offer' => $offer, 'resource' => $resource, 'payment' => $payment, 'data' => $data];
  }

  /**
   * Logs a settlement, as the HTTP gate does, then tells whoever listens.
   *
   * Only a facilitator call that moved, or may have moved, money is logged;
   * a payment refused before it is not a sale.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The agent's request.
   * @param array<string, mixed> $paying
   *   What paying() read.
   * @param \Drupal\x402_pay_a2a\PaymentRun $run
   *   What the facilitator steps recorded.
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The answer, which says whether the task was delivered.
   */
  private function record(Request $request, array $paying, PaymentRun $run, Response $response): void {
    $receipt = $run->settlement;
    $offer = $paying['offer'];
    $result = json_decode((string) $response->getContent(), TRUE)['result'] ?? [];
    $delivered = in_array($result['status']['state'] ?? '', [A2a::COMPLETED, A2a::STATES_V10[A2a::COMPLETED]], TRUE);
    $upfront = ($offer['extra']['paymentFlow'] ?? NULL) === 'upfront';
    $authorization = $this->authorization($paying['payment']);
    $data = $paying['data'];
    $entry = [
      'resource' => $paying['resource'],
      'network' => $offer['network'],
      'amount' => $offer['amount'],
      'asset' => $offer['asset'] ?? NULL,
      'pay_to' => $offer['payTo'],
      // Whoever signed, not whoever the facilitator says.
      'payer' => $authorization['from'] ?? $receipt['payer'] ?? $run->payer,
      'handler_status' => $delivered ? 200 : 500,
      'transaction' => $this->hash((string) $offer['network'], $receipt['transaction'] ?? NULL),
      'entity_type' => is_string($data['entity_type'] ?? NULL) && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $data['entity_type']) ? $data['entity_type'] : NULL,
      'entity_id' => is_string($data['id'] ?? NULL) && preg_match('/^[0-9]{1,18}$/', $data['id']) ? $data['id'] : NULL,
      'nonce' => $authorization['nonce'] ?? NULL,
      'valid_before' => $authorization['validBefore'] ?? NULL,
    ];
    if (!empty($receipt['success'])) {
      // Charged first and not delivered: the buyer is owed a refund.
      $entry = ['status' => 'settled', 'error' => $delivered || !$upfront ? NULL : Reconciler::REFUND] + $entry;
    }
    elseif (($receipt['transaction'] ?? '') !== '' || in_array($receipt['errorReason'] ?? '', Settlement::MAY_HAVE_MOVED, TRUE)) {
      // Sent but not confirmed, or the facilitator timed out after sending:
      // the money may still move. Logged for the reconciler.
      $entry = [
        'status' => 'failed',
        'error' => $receipt['errorReason'] ?? NULL,
        'handler_status' => $upfront ? 0 : $entry['handler_status'],
      ] + $entry;
    }
    else {
      return;
    }
    $this->log->record($entry);
    $this->eventDispatcher->dispatch(new PaymentEvent($entry, $request));
  }

  /**
   * The signed EIP-3009 authorization of a payment: signer, nonce, deadline.
   *
   * @param array<string, mixed> $payment
   *   The buyer's payment.
   *
   * @return array{from?: string, nonce?: string, validBefore?: int}
   *   Empty when the payment is of another kind.
   */
  private function authorization(array $payment): array {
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
   */
  private function hash(string $network, ?string $transaction): ?string {
    return $transaction !== NULL && str_starts_with($network, 'eip155:') ? strtolower($transaction) : $transaction;
  }

}
