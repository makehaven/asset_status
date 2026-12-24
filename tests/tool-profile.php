<?php

/**
 * @file
 * Checks the tool profile conversion without Drupal: php tests/tool-profile.php.
 *
 * With --round-trip FILE, reads a profile, converts each entry to field values
 * and back, and prints the result as a profile.
 */

declare(strict_types=1);

require __DIR__ . '/../src/ToolProfile.php';

use Drupal\asset_status\ToolProfile;

/**
 * Field values back to the input ToolProfile::tool() takes.
 */
function values(array $f, array $tool): array {
  return [
    'nid' => (int) substr($tool['id'], 5), 'title' => $tool['name'], 'url' => $tool['url'] ?? NULL,
    'capability' => $f['field_item_capability'] ?? NULL,
    'x' => $f['field_item_work_x'] ?? NULL, 'y' => $f['field_item_work_y'] ?? NULL, 'z' => $f['field_item_work_z'] ?? NULL,
    'unit' => $f['field_item_work_unit'] ?? NULL,
    'materials' => $f['field_item_materials'] ?? [], 'banned' => $f['field_item_materials_banned'] ?? [],
    'materials_note' => $f['field_item_materials_note'] ?? NULL,
    'thickness' => $f['field_item_max_thickness'] ?? [], 'formats' => $f['field_item_file_formats'] ?? [],
    'badges' => array_filter([$tool['requires']['badge'] ?? NULL]),
    'status' => $tool['status']['label'] ?? NULL, 'status_date' => '2026-12-24T12:00:00Z',
  ];
}

if (($argv[1] ?? '') === '--round-trip') {
  $in = json_decode(file_get_contents($argv[2]), TRUE);
  $tools = array_map(fn($t) => ToolProfile::tool(values(ToolProfile::fields($t), $t)), $in['tools']);
  echo json_encode(['schema' => ToolProfile::SCHEMA, 'host' => $in['host'], 'updated' => '2026-12-24', 'tools' => $tools]);
  exit(0);
}

$fail = 0;
$is = function (mixed $got, mixed $want, string $what) use (&$fail): void {
  if ($got !== $want) {
    $fail++;
    echo "FAIL $what: " . json_encode($got) . ' is not ' . json_encode($want) . "\n";
  }
};
$is(ToolProfile::tool(['nid' => 1, 'title' => 'Kitchen']), NULL, 'no process, not listed');
$t = ToolProfile::tool(['nid' => 2, 'title' => 'Laser', 'capability' => 'laser_cutting', 'x' => '30', 'y' => '0', 'materials' => ['pvc', 'acrylic', 'cheese'], 'banned' => ['pvc'], 'status' => 'Something new', 'tolerance' => '']);
$is($t['work_area'], ['x' => 30.0, 'unit' => 'in'], 'zero is not a size');
$is($t['materials'], ['acrylic'], 'a ban wins, and unknown words are dropped');
$is($t['materials_prohibited'], ['pvc'], 'ban kept');
$is($t['status'], ['state' => 'unknown', 'label' => 'Something new'], 'an unfamiliar status is unknown');
$is(array_key_exists('tolerance', $t), FALSE, 'empty is left out');
$is(ToolProfile::thickness('acrylic: 0.5', 'in'), ['material' => 'acrylic', 'value' => 0.5, 'unit' => 'in'], 'plain limit');
$is(ToolProfile::thickness('Wood: 6 mm, two passes', 'in'), ['material' => 'wood', 'value' => 6.0, 'unit' => 'mm', 'note' => 'two passes'], 'unit and note');
$is(ToolProfile::thickness('wood: 1/4', 'in'), NULL, 'a fraction is refused, not misread as 1');
$is(ToolProfile::thickness('oak: 1', 'in'), NULL, 'unknown material');
echo $fail ? "$fail failed\n" : "ok\n";
exit($fail ? 1 : 0);
