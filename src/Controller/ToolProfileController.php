<?php

declare(strict_types=1);

namespace Drupal\asset_status\Controller;

use Drupal\asset_status\Service\ToolProfileBuilder;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\RendererInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Publishes /makerspace-tools.json for the Makerspace Network.
 */
final class ToolProfileController extends ControllerBase {

  public function __construct(
    private readonly ToolProfileBuilder $builder,
    private readonly RendererInterface $renderer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('asset_status.tool_profile'), $container->get('renderer'));
  }

  /**
   * The file.
   */
  public function file(): CacheableJsonResponse {
    $cache = (new CacheableMetadata())->setCacheMaxAge(900);
    // Building links can bubble render metadata; a JSON response has to catch it.
    $data = $this->renderer->executeInRenderContext(new RenderContext(), fn() => $this->builder->build($cache));
    $response = new CacheableJsonResponse($data);
    $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $response->setData($data);
    $response->addCacheableDependency($cache);
    // The file says when each status was read, so an old copy must not be served
    // as new. Drupal's page cache goes by Expires, not by max-age.
    $response->setExpires(new \DateTimeImmutable('+15 minutes'));
    $response->headers->set('Access-Control-Allow-Origin', '*');
    return $response;
  }

}
