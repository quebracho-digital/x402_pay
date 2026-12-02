<?php

declare(strict_types=1);

namespace Drupal\Tests\x402_pay\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\x402_pay\Routing\MarkdownFormatRouteFilter;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * A ".md" path asks for markdown only where a route can answer it.
 */
#[Group('x402_pay')]
final class MarkdownFormatRouteFilterTest extends UnitTestCase {

  /**
   * A collection of one route, with the given _format requirement if any.
   */
  private static function collection(?string $formats): RouteCollection {
    $route = new Route('/market');
    if ($formats !== NULL) {
      $route->setRequirement('_format', $formats);
    }
    $collection = new RouteCollection();
    $collection->add('a_route', $route);
    return $collection;
  }

  /**
   * A route that declares markdown gets the request in that format.
   */
  public function testRouteThatReadsMarkdownGetsTheMarkdownFormat(): void {
    $request = Request::create('/terms.md');
    (new MarkdownFormatRouteFilter())->filter(self::collection('markdown'), $request);
    $this->assertSame('markdown', $request->getRequestFormat(NULL));
  }

  /**
   * One format among several is enough.
   */
  public function testMarkdownAmongOtherFormatsCounts(): void {
    $request = Request::create('/terms.md');
    (new MarkdownFormatRouteFilter())->filter(self::collection('json|markdown'), $request);
    $this->assertSame('markdown', $request->getRequestFormat(NULL));
  }

  /**
   * A page that is not declared for markdown (a view) is left as HTML.
   *
   * Forcing the format there made core answer 406 for /market.md.
   */
  public function testPageWithoutMarkdownKeepsItsFormat(): void {
    foreach ([NULL, 'html', 'json'] as $formats) {
      $request = Request::create('/market.md');
      (new MarkdownFormatRouteFilter())->filter(self::collection($formats), $request);
      $this->assertNull($request->getRequestFormat(NULL), (string) $formats);
    }
  }

  /**
   * A path that does not end in .md is not touched.
   */
  public function testPathWithoutMdIsNotTouched(): void {
    $request = Request::create('/terms');
    (new MarkdownFormatRouteFilter())->filter(self::collection('markdown'), $request);
    $this->assertNull($request->getRequestFormat(NULL));
  }

  /**
   * A format already chosen is kept.
   */
  public function testFormatAlreadySetIsKept(): void {
    $request = Request::create('/terms.md');
    $request->setRequestFormat('json');
    (new MarkdownFormatRouteFilter())->filter(self::collection('markdown'), $request);
    $this->assertSame('json', $request->getRequestFormat(NULL));
  }

}
