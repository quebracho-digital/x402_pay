<?php

declare(strict_types=1);

namespace Drupal\x402_pay_a2a\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\x402_pay_a2a\A2aGate;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The agent card (GET) and the JSON-RPC endpoint (POST) of the site.
 *
 * Both are the library's A2A server behind the x402 middleware; the routes
 * decide the methods, so anything else is a 405.
 */
final class A2aController implements ContainerInjectionInterface {

  public function __construct(private readonly A2aGate $gate) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('x402_pay_a2a.gate'));
  }

  /**
   * Answers the card or the call.
   */
  public function __invoke(Request $request): Response {
    return $this->gate->handle($request);
  }

}
