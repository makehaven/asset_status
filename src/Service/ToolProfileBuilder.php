<?php

declare(strict_types=1);

namespace Drupal\asset_status\Service;

use Drupal\asset_status\ToolProfile;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\NodeInterface;

/**
 * Collects tool pages into the file the Makerspace Network reads.
 *
 * Everything here is checked as an anonymous visitor, whoever asks: this file
 * must never hold more than the public tool pages do.
 */
final class ToolProfileBuilder {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly UnitManager $units,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * The whole file.
   *
   * @return array<string, mixed>
   *   Ready to encode.
   */
  public function build(CacheableMetadata $cache): array {
    $config = $this->configFactory->get('asset_status.settings');
    $cache->addCacheableDependency($config);
    $cache->addCacheTags(['node_list:item', 'taxonomy_term_list']);

    $storage = $this->entityTypeManager->getStorage('node');
    $tools = [];
    $probe = $this->entityTypeManager->getStorage('field_storage_config')->load('node.field_item_capability');
    if ($probe) {
      $nids = $storage->getQuery()->accessCheck(FALSE)
        ->condition('type', 'item')->condition('status', 1)
        ->exists('field_item_capability')->sort('nid')->execute();
      $visitor = new AnonymousUserSession();
      foreach (array_chunk($nids, 50) as $chunk) {
        foreach ($storage->loadMultiple($chunk) as $node) {
          if ($node instanceof NodeInterface && $node->access('view', $visitor)
            && !$this->units->isUnit($node) && !$this->units->isRetired($node)
            && ($tool = ToolProfile::tool($this->values($node, $visitor)))) {
            $tools[] = $tool;
          }
        }
        $storage->resetCache($chunk);
      }
    }
    return [
      'schema' => ToolProfile::SCHEMA,
      'host' => (string) ($config->get('tool_profile_host') ?: 'makehaven'),
      'updated' => gmdate('Y-m-d\TH:i:s\Z'),
      'license' => 'CC BY-SA 4.0',
      'tools' => $tools,
    ];
  }

  /**
   * One tool page as plain values.
   *
   * @return array<string, mixed>
   *   Input for ToolProfile::tool().
   */
  private function values(NodeInterface $node, AnonymousUserSession $visitor): array {
    $visible = fn(string $f) => $node->hasField($f) && !$node->get($f)->isEmpty() && $node->get($f)->access('view', $visitor);
    $one = fn(string $f) => $visible($f) ? $node->get($f)->value : NULL;
    $many = fn(string $f) => $visible($f) ? array_column($node->get($f)->getValue(), 'value') : [];

    $badges = [];
    foreach (['field_member_badges', 'field_additional_badges'] as $field) {
      if ($visible($field) && method_exists($node->get($field), 'referencedEntities')) {
        foreach ($node->get($field)->referencedEntities() as $badge) {
          if ($badge->access('view', $visitor)) {
            $badges[] = (string) $badge->label();
          }
        }
      }
    }

    // With several machines, the tool works if any one of them does.
    $status = $this->units->statusLabel($node);
    $units = $this->units->summary($node);
    if ($units['total']) {
      foreach ($units['units'] as $unit) {
        $status = $unit['status'];
        if ($unit['usable']) {
          break;
        }
      }
    }
    return [
      'nid' => $node->id(),
      'title' => $node->label(),
      'capability' => $one('field_item_capability'),
      'url' => $node->toUrl('canonical', ['absolute' => TRUE])->toString(TRUE)->getGeneratedUrl(),
      'count' => $units['total'],
      'x' => $one('field_item_work_x'),
      'y' => $one('field_item_work_y'),
      'z' => $one('field_item_work_z'),
      'unit' => $one('field_item_work_unit'),
      'materials' => $many('field_item_materials'),
      'banned' => $many('field_item_materials_banned'),
      'materials_note' => $one('field_item_materials_note'),
      'thickness' => $many('field_item_max_thickness'),
      'tolerance' => $one('field_item_tolerance'),
      'formats' => $many('field_item_file_formats'),
      'badges' => $badges,
      'status' => $status,
      // The site knows the status now, so it is current as of this file.
      'status_date' => gmdate('Y-m-d\TH:i:s\Z'),
      'checked' => $one('field_item_limits_checked'),
      'confirmed_by' => $one('field_item_limits_checked') ? 'MakeHaven staff' : NULL,
    ];
  }

}
