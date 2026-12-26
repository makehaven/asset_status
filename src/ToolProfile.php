<?php

declare(strict_types=1);

namespace Drupal\asset_status;

/**
 * Turns one tool's plain values into a Makerspace Network tool profile entry.
 *
 * The format is https://makerspace.network/schema/tool-profile/0.1.0.json. No
 * Drupal in here, so the mapping can be tested on its own. An empty value is
 * left out: in this format a missing field means "not known", and must never
 * be sent as zero, "no" or an empty string.
 */
final class ToolProfile {

  public const SCHEMA = 'https://makerspace.network/schema/tool-profile/0.1.0.json';

  /**
   * Status term label => network state.
   *
   * Any label not here is sent as "unknown", with the label kept.
   */
  private const STATES = [
    'Operational' => 'usable',
    'Active' => 'usable',
    'Reported Concern' => 'reported_problem',
    'Degraded' => 'reported_problem',
    'Offline for Maintenance' => 'down',
    'Offline - Initial Setup' => 'down',
    'Out of Service' => 'down',
    'Setup / Training Only' => 'down',
    'Storage' => 'down',
  ];

  /**
   * Materials the network knows (MaterialClass in its enums.json).
   */
  public const MATERIALS = [
    'wood' => 'Wood and plywood',
    'paper_card' => 'Paper and cardboard',
    'textile' => 'Fabric',
    'leather' => 'Leather',
    'rubber' => 'Rubber',
    'foam' => 'Foam',
    'stone' => 'Stone',
    'glass' => 'Glass',
    'ceramic' => 'Ceramic and clay',
    'metal' => 'Metal, any',
    'aluminum' => 'Aluminum',
    'steel' => 'Steel',
    'stainless_steel' => 'Stainless steel',
    'copper_alloy' => 'Copper, brass and bronze',
    'precious_metal' => 'Silver and gold',
    'plastic' => 'Plastic, any',
    'acrylic' => 'Acrylic',
    'polycarbonate' => 'Polycarbonate',
    'pvc' => 'PVC and vinyl',
    'abs' => 'ABS',
    'acetal' => 'Acetal (Delrin)',
    'hdpe' => 'HDPE',
    'polystyrene' => 'Polystyrene',
    'polypropylene' => 'Polypropylene',
    'pla' => 'PLA',
    'petg' => 'PETG',
    'nylon' => 'Nylon',
    'photopolymer' => 'UV-cured resin',
    'fiberglass' => 'Fiberglass',
    'carbon_fiber' => 'Carbon fiber',
  ];

  /**
   * One tool, or NULL when it has no process set and so is not listed.
   *
   * @param array<string, mixed> $v
   *   Keys: nid, title, capability, url, count, x, y, z, unit, materials,
   *   banned, materials_note, thickness (lines "acrylic: 0.5"), tolerance,
   *   formats, badges, status, status_date (Y-m-d), checked (Y-m-d),
   *   confirmed_by.
   *
   * @return array<string, mixed>|null
   *   The entry.
   */
  public static function tool(array $v): ?array {
    if (empty($v['capability']) || empty($v['nid']) || trim((string) ($v['title'] ?? '')) === '') {
      return NULL;
    }
    $unit = ($v['unit'] ?? '') === 'mm' ? 'mm' : 'in';
    $tool = [
      // Matches the id the network used when it first copied this list, so its
      // copy and ours line up. Titles change; node ids do not.
      'id' => 'item-' . (int) $v['nid'],
      'name' => trim((string) $v['title']),
      'capability' => (string) $v['capability'],
    ];
    if (!empty($v['url'])) {
      $tool['url'] = (string) $v['url'];
    }
    if (!empty($v['count']) && (int) $v['count'] > 1) {
      $tool['count'] = (int) $v['count'];
    }

    $area = [];
    foreach (['x', 'y', 'z'] as $axis) {
      if (isset($v[$axis]) && (float) $v[$axis] > 0) {
        $area[$axis] = (float) $v[$axis];
      }
    }
    if ($area) {
      $tool['work_area'] = $area + ['unit' => $unit];
    }

    $known = fn($list) => array_values(array_unique(array_filter((array) $list, fn($m) => isset(self::MATERIALS[$m]))));
    $banned = $known($v['banned'] ?? []);
    // If someone ticks a material in both lists, the ban wins.
    if ($materials = array_values(array_diff($known($v['materials'] ?? []), $banned))) {
      $tool['materials'] = $materials;
    }
    if ($banned) {
      $tool['materials_prohibited'] = $banned;
    }
    if (!empty($v['materials_note'])) {
      $tool['materials_note'] = trim((string) $v['materials_note']);
    }

    $limits = [];
    foreach ((array) ($v['thickness'] ?? []) as $line) {
      if ($limit = self::thickness((string) $line, $unit)) {
        $limits[] = $limit;
      }
    }
    if ($limits) {
      $tool['max_thickness'] = $limits;
    }
    if (!empty($v['tolerance']) && (float) $v['tolerance'] > 0) {
      $tool['tolerance'] = ['value' => (float) $v['tolerance'], 'unit' => $unit];
    }
    if ($formats = array_values(array_filter(array_map('trim', (array) ($v['formats'] ?? []))))) {
      $tool['file_formats'] = $formats;
    }

    $badges = array_values(array_filter(array_map('trim', (array) ($v['badges'] ?? []))));
    if ($badges) {
      $tool['requires'] = ['badge' => implode(' and ', $badges)];
    }
    if (!empty($v['status'])) {
      $tool['status'] = [
        'state' => self::STATES[$v['status']] ?? 'unknown',
        'label' => (string) $v['status'],
      ];
      if (!empty($v['status_date'])) {
        $tool['status']['as_of'] = (string) $v['status_date'];
      }
    }
    foreach (['checked', 'confirmed_by'] as $key) {
      if (!empty($v[$key])) {
        $tool[$key] = (string) $v[$key];
      }
    }
    return $tool;
  }

  /**
   * Reads "acrylic: 0.5", "acrylic: 0.5 in" or "acrylic: 12 mm, two passes".
   *
   * @return array<string, mixed>|null
   *   The limit, or NULL when the line cannot be read with certainty.
   */
  public static function thickness(string $line, string $default_unit): ?array {
    if (!preg_match('/^\s*([a-z_]+)\s*:\s*(\d*\.?\d+)\s*(in|mm)?\s*(?:,\s*(.+))?$/i', $line, $m)) {
      return NULL;
    }
    $material = strtolower($m[1]);
    if (!isset(self::MATERIALS[$material]) || (float) $m[2] <= 0) {
      return NULL;
    }
    $limit = ['material' => $material, 'value' => (float) $m[2], 'unit' => strtolower($m[3] ?? '') ?: $default_unit];
    if (!empty($m[4])) {
      $limit['note'] = trim($m[4]);
    }
    return $limit;
  }

  /**
   * The reverse: a profile entry as item field values, to fill in new fields.
   *
   * @param array<string, mixed> $tool
   *   An entry from a tool profile file.
   *
   * @return array<string, mixed>
   *   Field name => value, only for facts the entry has.
   */
  public static function fields(array $tool): array {
    $out = ['field_item_capability' => $tool['capability'] ?? NULL];
    $area = $tool['work_area'] ?? [];
    foreach (['x', 'y', 'z'] as $axis) {
      $out['field_item_work_' . $axis] = $area[$axis] ?? NULL;
    }
    $out['field_item_work_unit'] = $area['unit'] ?? NULL;
    $out['field_item_materials'] = $tool['materials'] ?? NULL;
    $out['field_item_materials_banned'] = $tool['materials_prohibited'] ?? NULL;
    // The note field holds 255 characters; a longer one is left for a person.
    $note = $tool['materials_note'] ?? NULL;
    $out['field_item_materials_note'] = $note !== NULL && mb_strlen($note) <= 255 ? $note : NULL;
    $out['field_item_max_thickness'] = array_map(
      fn($l) => $l['material'] . ': ' . $l['value'] . ' ' . $l['unit'] . (isset($l['note']) ? ', ' . $l['note'] : ''),
      $tool['max_thickness'] ?? [],
    );
    $out['field_item_file_formats'] = $tool['file_formats'] ?? NULL;
    return array_filter($out, fn($v) => $v !== NULL && $v !== []);
  }

}
