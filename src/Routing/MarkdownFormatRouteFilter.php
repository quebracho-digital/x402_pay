<?php

declare(strict_types=1);

namespace Drupal\x402_pay\Routing;

use Drupal\Core\Routing\FilterInterface;
use Drupal\x402_pay\PathProcessor\MarkdownPathProcessor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;

/**
 * A ".md" path asks for the markdown format, as Markdownify reads it.
 *
 * So a module answers its own page's ".md" the way it would with
 * Markdownify: the same path, required in the markdown format. Without
 * Markdownify only (X402PayServiceProvider): it does this itself.
 */
final class MarkdownFormatRouteFilter implements FilterInterface {

  /**
   * {@inheritdoc}
   */
  public function filter(RouteCollection $collection, Request $request): RouteCollection {
    if (MarkdownPathProcessor::asked($request) && $request->getRequestFormat(NULL) === NULL && self::someRouteReadsMarkdown($collection)) {
      $request->setRequestFormat('markdown');
    }
    return $collection;
  }

  /**
   * Whether any candidate route says it answers the markdown format.
   *
   * A route that does not (a View, any HTML-only page) is not asked for
   * markdown here: core would drop it and answer 406 before anything could
   * run. It stays an HTML route, and the gate then answers a ".md" under its
   * name: the entity's page converted, a response another subscriber gave,
   * or 404, never the HTML page under a ".md" name.
   */
  private static function someRouteReadsMarkdown(RouteCollection $collection): bool {
    foreach ($collection as $route) {
      if (MarkdownPathProcessor::routeReadsMarkdown($route)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
