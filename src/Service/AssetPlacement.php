<?php

declare(strict_types=1);

namespace Drupal\asset_status\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Where an item sits: the rooms and zones whose set lists it.
 *
 * Rooms and zones are item nodes that list what is inside them in
 * `field_item_set` (parent → children), the same direction multi-unit tools
 * use. A zone answers "where is it"; interest areas answer "what is it for".
 * Members browse by interest area, so the tool search leaves zones out, and a
 * tool page says which room and zone it sits in, followed by the free-text
 * Location for the exact spot (a drawer, a shelf, a cabinet).
 *
 * A tool marked Gone stays in its zone's set (the history and the booking
 * hierarchy keep working) but is never shown to members as if it were there.
 */
final class AssetPlacement {

  /**
   * Label of the item_category term for a zone (an area inside a room).
   */
  public const ZONE_CATEGORY_LABEL = 'Zone';

  /**
   * Label of the item_category term for a room.
   */
  public const ROOM_CATEGORY_LABEL = 'Room';

  /**
   * Deepest trail followed; guards against a set that loops back on itself.
   */
  private const MAX_DEPTH = 6;

  /**
   * Per-request cache of term ids by vocabulary and label (0 = none).
   *
   * @var array<string, int>
   */
  private array $termIds = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
  ) {}

  /**
   * The tid of a term by vocabulary and exact name, or NULL.
   */
  public function termId(string $vid, string $name): ?int {
    $key = $vid . ':' . $name;
    if (!isset($this->termIds[$key])) {
      $tid = $this->database->select('taxonomy_term_field_data', 't')
        ->fields('t', ['tid'])
        ->condition('t.vid', $vid)
        ->condition('t.name', $name)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      $this->termIds[$key] = $tid ? (int) $tid : 0;
    }
    return $this->termIds[$key] ?: NULL;
  }

  /**
   * Term ids of the statuses that mean the item is no longer here.
   *
   * @return int[]
   *   Possibly empty.
   */
  public function retiredStatusIds(): array {
    $ids = [];
    foreach (UnitManager::RETIRED_STATUSES as $label) {
      if ($tid = $this->termId('item_status', $label)) {
        $ids[] = $tid;
      }
    }
    return $ids;
  }

  /**
   * TRUE when the item is gone: unpublished, or its status is a retired one.
   */
  public function isRetired(NodeInterface $node): bool {
    if (!$node->isPublished()) {
      return TRUE;
    }
    if (!$node->hasField('field_item_status') || $node->get('field_item_status')->isEmpty()) {
      return FALSE;
    }
    return in_array((int) $node->get('field_item_status')->target_id, $this->retiredStatusIds(), TRUE);
  }

  /**
   * The rooms and zones an item sits in, outermost first.
   *
   * When several sets list the item (a welder listed by both the Welding Area
   * and the Metal Shop), the longest trail wins: it is the most specific.
   * Retired containers are skipped, so a zone marked Gone never appears.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Outermost container first, immediate container last. Empty when no
   *   live set lists the item.
   */
  public function trail(NodeInterface $node): array {
    $nid = (int) $node->id();
    return $nid ? $this->trailFrom($nid, [$nid => TRUE], 0) : [];
  }

  /**
   * Recursive helper for trail().
   *
   * @param int $nid
   *   The item whose containers are wanted.
   * @param array<int, true> $seen
   *   Nids already on the path, to stop at a loop.
   * @param int $depth
   *   Levels walked so far.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Outermost first.
   */
  private function trailFrom(int $nid, array $seen, int $depth): array {
    if ($depth >= self::MAX_DEPTH) {
      return [];
    }
    $parent_nids = $this->database->select('node__field_item_set', 's')
      ->fields('s', ['entity_id'])
      ->condition('s.field_item_set_target_id', $nid)
      ->condition('s.deleted', 0)
      ->orderBy('s.entity_id')
      ->execute()
      ->fetchCol();
    $best = [];
    $parents = $parent_nids ? $this->entityTypeManager->getStorage('node')->loadMultiple(array_map('intval', $parent_nids)) : [];
    foreach ($parents as $parent_nid => $parent) {
      $parent_nid = (int) $parent_nid;
      if (isset($seen[$parent_nid]) || !$parent instanceof NodeInterface || $parent->bundle() !== 'item' || $this->isRetired($parent)) {
        continue;
      }
      $candidate = $this->trailFrom($parent_nid, $seen + [$parent_nid => TRUE], $depth + 1);
      $candidate[] = $parent;
      if (count($candidate) > count($best)) {
        $best = $candidate;
      }
    }
    return $best;
  }

}
