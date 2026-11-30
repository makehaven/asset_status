<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_status\Kernel;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Render\Element;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Where a tool sits, and Gone tools left out of a zone's list.
 *
 * Reported 2026-11-30: a zone page listed "Jig Saw (gone)" and a dozen other
 * tools that left years ago, and tool pages never said which zone they were in.
 *
 * @group asset_status
 */
class AssetPlacementTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'asset_status',
    'node',
    'system',
    'user',
    'taxonomy',
    'text',
    'field',
    'datetime',
    'options',
    'workflows',
    'file',
    'image',
  ];

  /**
   * Status terms keyed by label.
   *
   * @var \Drupal\taxonomy\Entity\Term[]
   */
  private array $status = [];

  /**
   * Category terms keyed by label.
   *
   * @var \Drupal\taxonomy\Entity\Term[]
   */
  private array $category = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('file');
    $this->installEntitySchema('asset_log_entry');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['asset_status', 'node', 'system', 'user']);
    $this->setUpCurrentUser([], ['access content']);

    Vocabulary::create(['vid' => 'item_status', 'name' => 'Item Status'])->save();
    Vocabulary::create(['vid' => 'item_category', 'name' => 'Item Category'])->save();
    NodeType::create(['type' => 'item', 'name' => 'Item'])->save();

    foreach (['field_item_status' => 'item_status', 'field_item_category' => 'item_category'] as $field => $vid) {
      FieldStorageConfig::create([
        'field_name' => $field,
        'entity_type' => 'node',
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'taxonomy_term'],
      ])->save();
      FieldConfig::create([
        'field_name' => $field,
        'entity_type' => 'node',
        'bundle' => 'item',
        'settings' => ['handler_settings' => ['target_bundles' => [$vid => $vid]]],
      ])->save();
    }
    FieldStorageConfig::create([
      'field_name' => 'field_item_location',
      'entity_type' => 'node',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_item_location',
      'entity_type' => 'node',
      'bundle' => 'item',
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_item_set',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_item_set',
      'entity_type' => 'node',
      'bundle' => 'item',
      'settings' => ['handler_settings' => ['target_bundles' => ['item' => 'item']]],
    ])->save();

    EntityViewDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => 'item',
      'mode' => 'default',
      'status' => TRUE,
    ])
      ->setComponent('field_item_location', ['type' => 'string', 'weight' => 1])
      ->setComponent('field_item_set', ['type' => 'entity_reference_label', 'weight' => 10])
      ->save();

    foreach (['Operational', 'Gone'] as $label) {
      $this->status[$label] = Term::create(['vid' => 'item_status', 'name' => $label]);
      $this->status[$label]->save();
    }
    foreach (['Room', 'Zone', 'Portable Equipment'] as $label) {
      $this->category[$label] = Term::create(['vid' => 'item_category', 'name' => $label]);
      $this->category[$label]->save();
    }
  }

  /**
   * Creates an item node.
   */
  private function item(string $title, string $category, array $children = [], string $status = 'Operational', string $location = ''): Node {
    $node = Node::create([
      'type' => 'item',
      'title' => $title,
      'status' => 1,
      'field_item_status' => $this->status[$status]->id(),
      'field_item_category' => $this->category[$category]->id(),
      'field_item_location' => $location,
      'field_item_set' => array_map(fn(Node $n) => $n->id(), $children),
    ]);
    $node->save();
    return $node;
  }

  /**
   * Builds the full page of a node, through hook_node_view.
   */
  private function page(Node $node): array {
    $builder = $this->container->get('entity_type.manager')->getViewBuilder('node');
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    return $builder->build($builder->view(Node::load($node->id()), 'full'));
  }

  /**
   * The trail is outermost first; the most specific trail wins.
   */
  public function testTrail(): void {
    $placement = $this->container->get('asset_status.placement');
    $jigsaw = $this->item('Jig Saw', 'Portable Equipment');
    $shelves = $this->item('Woodworking Portable Power Tools', 'Zone', [$jigsaw]);
    $shop = $this->item('Wood Shop', 'Room', [$shelves]);
    // A second, shallower listing of the same tool loses to the deeper one.
    $this->item('Metal Shop', 'Room', [$jigsaw]);

    $labels = array_map(fn($n) => $n->label(), $placement->trail(Node::load($jigsaw->id())));
    $this->assertSame(['Wood Shop', 'Woodworking Portable Power Tools'], $labels);
    $this->assertSame([], $placement->trail(Node::load($shop->id())));
  }

  /**
   * A zone marked Gone is skipped, and a set that loops back stops.
   */
  public function testRetiredContainerAndLoop(): void {
    $placement = $this->container->get('asset_status.placement');
    $vise = $this->item('Moxon Vise', 'Portable Equipment');
    $this->item('Hanging Handtools', 'Zone', [$vise], 'Gone');
    $this->assertSame([], $placement->trail(Node::load($vise->id())));

    $a = $this->item('A', 'Zone');
    $b = $this->item('B', 'Zone', [$a]);
    $a->set('field_item_set', [$b->id()])->save();
    $labels = array_map(fn($n) => $n->label(), $placement->trail(Node::load($a->id())));
    $this->assertSame(['B'], $labels);
  }

  /**
   * A zone's list leaves Gone tools out; the set itself keeps them.
   */
  public function testZonePageHidesGoneTools(): void {
    $old = $this->item('Jig Saw (gone)', 'Portable Equipment', [], 'Gone');
    $vac = $this->item('Shop Vacs', 'Portable Equipment');
    $zone = $this->item('Woodworking Portable Power Tools', 'Zone', [$old, $vac]);

    $build = $this->page($zone);
    $shown = [];
    foreach (Element::children($build['field_item_set']) as $delta) {
      $shown[] = (string) $build['field_item_set'][$delta]['#title'];
    }
    $this->assertSame(['Shop Vacs'], $shown);
    $this->assertCount(2, Node::load($zone->id())->get('field_item_set'));
    // The gone tool is delta 0. The field template stops at the first missing
    // delta, so check the HTML, not only the render array.
    $html = (string) $this->container->get('renderer')->renderInIsolation($build['field_item_set']);
    $this->assertStringContainsString('Shop Vacs', $html);
    $this->assertStringNotContainsString('Jig Saw', $html);

    // Every listed tool gone: the list is not shown at all.
    $empty = $this->item('Hand Tools', 'Zone', [$old]);
    $build = $this->page($empty);
    $this->assertFalse($build['field_item_set']['#access']);
  }

  /**
   * A tool page names its room and zone, then the exact spot.
   */
  public function testToolPageSaysWhere(): void {
    $jigsaw = $this->item('Jig Saw', 'Portable Equipment', [], 'Operational', 'Second shelf, left');
    $shelves = $this->item('Woodworking Portable Power Tools', 'Zone', [$jigsaw]);
    $this->item('Wood Shop', 'Room', [$shelves]);

    $build = $this->page($jigsaw);
    $this->assertArrayHasKey('asset_status_placement', $build);
    $this->assertArrayNotHasKey('field_item_location', $build);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build['asset_status_placement']);
    $this->assertStringContainsString('Wood Shop', $html);
    $this->assertStringContainsString('Woodworking Portable Power Tools', $html);
    $this->assertStringContainsString('Second shelf, left', $html);
    $this->assertLessThan(strpos($html, 'Woodworking Portable'), strpos($html, 'Wood Shop'));

    // A tool no zone lists keeps its plain Location field.
    $loose = $this->item('Bottle Cutting Kit', 'Portable Equipment', [], 'Operational', 'Kit bin');
    $build = $this->page($loose);
    $this->assertArrayNotHasKey('asset_status_placement', $build);
    $this->assertArrayHasKey('field_item_location', $build);
  }

}
