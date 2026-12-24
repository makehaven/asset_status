<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_status\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;

/**
 * The file the Makerspace Network reads.
 *
 * @group asset_status
 */
class ToolProfileTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'asset_status', 'node', 'system', 'user', 'taxonomy', 'text', 'field',
    'datetime', 'options', 'workflows', 'file', 'image',
  ];

  /**
   * The update adds fields; only public tools with a process are published.
   */
  public function testFile(): void {
    foreach (['user', 'node', 'taxonomy_term', 'file', 'asset_log_entry'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['asset_status', 'node', 'system', 'user']);
    NodeType::create(['type' => 'item', 'name' => 'Item'])->save();
    Vocabulary::create(['vid' => 'item_status', 'name' => 'Item Status'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_item_status',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_item_status', 'entity_type' => 'node', 'bundle' => 'item'])->save();
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access content')->save();

    $this->container->get('module_handler')->loadInclude('asset_status', 'install');
    _asset_status_add_tool_profile_fields();
    $this->assertStringContainsString('already there', _asset_status_add_tool_profile_fields());

    $operational = Term::create(['vid' => 'item_status', 'name' => 'Operational']);
    $operational->save();
    $gone = Term::create(['vid' => 'item_status', 'name' => 'Gone']);
    $gone->save();
    $base = ['type' => 'item', 'status' => 1, 'field_item_capability' => 'laser_cutting', 'field_item_status' => $operational->id()];
    $laser = Node::create([
      'title' => 'Laser',
      'field_item_work_x' => 30,
      'field_item_work_y' => 18,
      'field_item_materials' => ['acrylic'],
      'field_item_materials_banned' => ['pvc'],
      'field_item_max_thickness' => ['acrylic: 0.5'],
    ] + $base);
    $this->assertCount(0, $laser->validate());
    $laser->save();
    Node::create(['title' => 'Unpublished', 'status' => 0] + $base)->save();
    Node::create(['title' => 'Retired', 'field_item_status' => $gone->id()] + $base)->save();
    Node::create(['title' => 'Kitchen', 'field_item_capability' => NULL] + $base)->save();

    $file = $this->container->get('asset_status.tool_profile')->build(new CacheableMetadata());
    $this->assertSame(['Laser'], array_column($file['tools'], 'name'));
    $tool = $file['tools'][0];
    $this->assertSame('item-' . $laser->id(), $tool['id']);
    $this->assertSame(['x' => 30.0, 'y' => 18.0, 'unit' => 'in'], $tool['work_area']);
    $this->assertSame(['pvc'], $tool['materials_prohibited']);
    $this->assertSame('usable', $tool['status']['state']);
  }

}
