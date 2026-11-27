<?php

declare(strict_types=1);

namespace Drupal\x402_pay;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Quebracho\X402\Field;
use Quebracho\X402\Networks;
use Quebracho\X402\Rpc;
use Quebracho\X402\Signer;
use Quebracho\X402\Transfer;

/**
 * Moves what the seller wallets collected to a cold wallet.
 *
 * Keyless selling keeps each seller's key on this server, and with it the
 * money. Sweeping bounds the loss if the server is compromised to what
 * arrived since the last sweep. Each wallet pays its own gas, which on Arc
 * is the same USDC: what moves is the balance less the most the gas can
 * cost. Where the network also takes EURC (Arc mainnet), that goes first, in
 * whole, its gas paid in USDC; the USDC sweep then keeps the gas of every
 * transfer of the run.
 */
class Sweeper {

  /**
   * Native USDC on Arc has 18 decimals; the token's interface, 6.
   */
  private const NATIVE_PER_ATOMIC = '1000000000000';

  /**
   * The networks whose gas is the same USDC that is swept.
   *
   * Ponytail: a chain with another gas token needs that token on each
   * wallet first, and a different fee calculation; add it here when it
   * does.
   */
  private const ARC = ['eip155:5042002', 'eip155:5042'];

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly HttpFactory $psr17,
    private readonly ConfigFactoryInterface $config,
    private readonly KeyRepositoryInterface $keys,
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Sweeps when it is on and the interval has passed.
   */
  public function cron(): void {
    $settings = $this->config->get('x402_pay.settings')->get('sweep') ?? [];
    $last = (int) $this->state->get('x402_pay.sweep_last', 0);
    if (empty($settings['enabled']) || $this->time->getRequestTime() - $last < (int) ($settings['interval'] ?? 21600)) {
      return;
    }
    $this->state->set('x402_pay.sweep_last', $this->time->getRequestTime());
    $this->sweep();
  }

  /**
   * Sweeps every configured key on every network.
   *
   * @param bool $send
   *   FALSE: only say what would move.
   *
   * @return list<array{from: string, network: string, token: string, balance: string, amount: string, transaction: ?string, error: ?string}>
   *   One row per wallet, network and token with a balance or an error;
   *   amount 0 when below the minimum.
   */
  public function sweep(bool $send = TRUE): array {
    $settings = $this->config->get('x402_pay.settings')->get('sweep') ?? [];
    $to = (string) ($settings['to'] ?? '');
    if (!Field::is(Field::ADDRESS, $to)) {
      throw new \RuntimeException('No cold wallet to sweep to.');
    }
    $min = Networks::atomic((string) ($settings['min'] ?? '1'), 6);
    $rows = [];
    foreach ($settings['keys'] ?? [] as $id) {
      try {
        $from = new Signer(trim((string) $this->keys->getKey($id)?->getKeyValue()));
      }
      catch (\InvalidArgumentException) {
        $this->logger->error('Sweep: the key @id is not an EVM private key.', ['@id' => $id]);
        continue;
      }
      // The gas of the transfers made so far on each network, which the
      // dollar's sweep keeps.
      $reserve = array_fill_keys(self::ARC, gmp_init(0));
      // The next nonce of this wallet on each network: read once, then
      // counted here (a node behind a load balancer may not yet see the last
      // transfer, and would hand the next one the same nonce).
      $nonces = [];
      $found = [];
      // The euros of every network first, then the dollars: the dollar's sweep
      // pays the gas of both, so it must know what is left to keep.
      foreach ([FALSE, TRUE] as $dollars) {
        foreach (self::ARC as $network) {
          foreach (Networks::currencies($network) as $currency) {
            if (($currency === Networks::USD) !== $dollars) {
              continue;
            }
            $token = Networks::token($network, $currency) + ['rpc' => Networks::get($network)['rpc']];
            $row = $this->one($from, $network, $token, $to, $min, $send, $dollars, $reserve[$network], $nonces[$network]);
            if ($row['balance'] !== '0' || $row['error']) {
              $found[$network][$currency] = $row;
            }
          }
        }
      }
      // Reported by network, the dollar first.
      foreach (self::ARC as $network) {
        foreach (Networks::currencies($network) as $currency) {
          if (isset($found[$network][$currency])) {
            $rows[] = $found[$network][$currency];
          }
        }
      }
    }
    return $rows;
  }

  /**
   * Sweeps one wallet's balance of one token on one network.
   *
   * @param \Quebracho\X402\Signer $from
   *   The wallet swept.
   * @param string $network
   *   Its CAIP-2 id.
   * @param array $token
   *   The token: asset, decimals, extra and the network's rpc.
   * @param string $to
   *   The cold wallet.
   * @param string $min
   *   The least worth moving, in atomic units.
   * @param bool $send
   *   FALSE: only say what would move.
   * @param bool $gasToken
   *   Whether this token is the one the gas is paid in (the dollar): the gas
   *   comes out of its amount. Otherwise the whole balance moves, and the
   *   gas is paid from the wallet's balance of the gas token, which must
   *   cover it.
   * @param \GMP $reserve
   *   The gas, in the gas token's units, of the transfers already made on
   *   this network by this wallet. The gas token's sweep keeps it; another
   *   token's adds its own to it.
   * @param \GMP|null $nonce
   *   The wallet's next transaction nonce on this network: NULL until the
   *   first transfer reads it, then counted up locally.
   */
  private function one(Signer $from, string $network, array $token, string $to, string $min, bool $send, bool $gasToken, \GMP &$reserve, ?\GMP &$nonce): array {
    $row = [
      'from' => $from->address(),
      'network' => $network,
      'token' => $token['asset'],
      'balance' => '0',
      'amount' => '0',
      'transaction' => NULL,
      'error' => NULL,
    ];
    try {
      $rpc = new Rpc($this->httpClient, $this->psr17, $this->psr17, $token['rpc']);
      $balanceOf = ['to' => $token['asset'], 'data' => '0x70a08231' . Rpc::word($from->address())];
      $balance = Rpc::number($rpc('eth_call', [$balanceOf, 'latest']));
      $row['balance'] = gmp_strval($balance);
      if (gmp_sign($balance) === 0) {
        return $row;
      }
      $gasPrice = Rpc::number($rpc('eth_gasPrice', []));
      // Twice today's price, so a busier block still takes it.
      $maxFee = gmp_mul($gasPrice, 2);
      $transfer = [
        'from' => $from->address(),
        'to' => $token['asset'],
        'data' => '0xa9059cbb' . Rpc::word($to) . Rpc::word(gmp_strval($balance, 16)),
      ];
      // Its estimate and a fifth more.
      $gas = gmp_div_q(gmp_mul(Rpc::number($rpc('eth_estimateGas', [$transfer])), 12), 10);
      // The most the gas can cost, in token units, rounded up.
      $fee = gmp_div_q(gmp_mul($gas, $maxFee), self::NATIVE_PER_ATOMIC, GMP_ROUND_PLUSINF);
      if ($gasToken) {
        $amount = gmp_sub($balance, gmp_add($fee, $reserve));
      }
      else {
        // The whole balance moves; the gas is paid in the gas token.
        $amount = $balance;
        if (gmp_cmp($amount, gmp_init($min)) < 0) {
          return $row;
        }
        $gasBalanceOf = ['to' => Networks::get($network)['asset'], 'data' => '0x70a08231' . Rpc::word($from->address())];
        $gasBalance = Rpc::number($rpc('eth_call', [$gasBalanceOf, 'latest']));
        if (gmp_cmp($gasBalance, gmp_add($fee, $reserve)) < 0) {
          throw new \RuntimeException(sprintf('Not enough USDC for gas: the transfer needs up to %s (atomic), the wallet has %s.', gmp_strval(gmp_add($fee, $reserve)), gmp_strval($gasBalance)));
        }
      }
      if (gmp_cmp($amount, gmp_init($min)) < 0) {
        return $row;
      }
      $row['amount'] = gmp_strval($amount);
      // Planned or sent, the gas of this transfer stays out of the later ones.
      $reserve = gmp_add($reserve, $fee);
      if (!$send) {
        return $row;
      }
      $nonce ??= Rpc::number($rpc('eth_getTransactionCount', [$from->address(), 'pending']));
      $raw = Transfer::sign($from, [
        'chainId' => explode(':', $network)[1],
        'nonce' => gmp_strval($nonce),
        'maxPriorityFeePerGas' => gmp_strval($gasPrice),
        'maxFeePerGas' => gmp_strval($maxFee),
        'gas' => gmp_strval($gas),
        'token' => $token['asset'],
        'to' => $to,
        'amount' => gmp_strval($amount),
      ]);
      $row['transaction'] = $rpc('eth_sendRawTransaction', [$raw]);
      // Sent: the next transfer of this wallet takes the next nonce.
      $nonce = gmp_add($nonce, 1);
      $this->logger->notice('Swept @amount (atomic) from @from to @to on @network: @tx', [
        '@amount' => $row['amount'],
        '@from' => $row['from'],
        '@to' => $to,
        '@network' => $network,
        '@tx' => $row['transaction'],
      ]);
    }
    catch (\Throwable $e) {
      $row['error'] = $e->getMessage();
      $this->logger->error('Sweep of @from on @network failed: @message', [
        '@from' => $row['from'],
        '@network' => $network,
        '@message' => $e->getMessage(),
      ]);
    }
    return $row;
  }

}
