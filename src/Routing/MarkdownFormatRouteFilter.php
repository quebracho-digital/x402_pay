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
   * A page that does not (a view, a node) is read as HTML and converted by
   * the gate: asking core for markdown there would only end in a 406.
   */
  private static function someRouteReadsMarkdown(RouteCollection $collection): bool {
    foreach ($collection as $route) {
      $formats = $route->getRequirement('_format');
      if (is_string($formats) && in_array('markdown', array_map('trim', explode('|', $formats)), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
