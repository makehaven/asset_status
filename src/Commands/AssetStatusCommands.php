<?php

declare(strict_types=1);

namespace Drupal\asset_status\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\asset_status\Service\StaleStatusMonitor;
use Drupal\asset_status\ToolProfile;
use Drupal\node\NodeInterface;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for asset status operations.
 */
final class AssetStatusCommands extends DrushCommands {

  /**
   * The entity type manager.
   */
  private EntityTypeManagerInterface $entityTypeManager;

  /**
   * Constructs the commands service.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    private StaleStatusMonitor $staleMonitor,
  ) {
    parent::__construct();
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * Lists tools stuck in a non-operational status; optionally nudges Slack.
   *
   * Without --send this is read-only: the table plus the exact messages the
   * next cron run would post. --send posts them now (live only; other
   * environments log instead) and records the nudge, ignoring the daily gate.
   *
   * @command asset-status:stale
   * @option send Post the nudges now instead of only listing them.
   * @usage drush asset-status:stale
   * @usage drush asset-status:stale --send
   */
  public function stale(array $options = ['send' => FALSE]): void {
    $stale = $this->staleMonitor->findStale();
    if (!$stale) {
      $this->output()->writeln('No tools are past their stale threshold.');
      return;
    }
    $rows = [];
    foreach ($stale as $item) {
      $rows[] = [
        $item['nid'],
        $item['title'],
        $item['status'],
        $item['days'] . 'd (>' . $item['threshold'] . ')',
        $item['expected_back'] ? ($item['expected_back'] . ($item['overdue'] ? ' OVERDUE' : '')) : '-',
        $item['last_nudged'] ? date('Y-m-d', $item['last_nudged']) : 'never',
        $item['due'] ? 'yes' : 'no',
      ];
    }
    $this->io()->table(['nid', 'Tool', 'Status', 'In status', 'Expected back', 'Last nudged', 'Due'], $rows);

    $messages = $this->staleMonitor->nudge(!$options['send']);
    $this->output()->writeln(($options['send'] ? 'Posted ' : 'Would post ') . count($messages) . ' nudge(s):');
    foreach ($messages as $nid => $message) {
      $this->output()->writeln('  [' . $nid . '] ' . implode(' ', $this->staleMonitor->channelsFor((int) $nid)) . ' — ' . strtok($message, "\n"));
    }
  }

  /**
   * Audits Slack channel routing coverage for item nodes.
   *
   * @command asset-status:slack-audit
   * @option limit Number of uncovered tools to show in detail.
   * @option show-covered Also print covered tool rows.
   * @usage drush asset-status:slack-audit
   * @usage drush asset-status:slack-audit --limit=100
   * @usage drush asset-status:slack-audit --show-covered=1
   */
  public function slackAudit(array $options = [
    'limit' => 50,
    'show-covered' => FALSE,
  ]): void {
    $limit = max(1, (int) ($options['limit'] ?? 50));
    $show_covered = !empty($options['show-covered']);

    $node_storage = $this->entityTypeManager->getStorage('node');

    $nids = $node_storage->getQuery()
      ->condition('type', 'item')
      ->accessCheck(FALSE)
      ->execute();

    if (empty($nids)) {
      $this->logger()->warning('No item nodes were found.');
      return;
    }

    $nodes = $node_storage->loadMultiple($nids);

    $covered_rows = [];
    $uncovered_rows = [];

    foreach ($nodes as $node) {
      $channel = '';
      $source = '';

      if ($node->hasField('field_item_slack_channel') && !$node->get('field_item_slack_channel')->isEmpty()) {
        $channel = trim((string) $node->get('field_item_slack_channel')->value);
        if ($channel !== '') {
          $source = 'item';
        }
      }

      if ($channel === '' && $node->hasField('field_item_area_interest') && !$node->get('field_item_area_interest')->isEmpty()) {
        $terms = $node->get('field_item_area_interest')->referencedEntities();
        foreach ($terms as $term) {
          if ($term->hasField('field_interest_slack_channel') && !$term->get('field_interest_slack_channel')->isEmpty()) {
            $term_channel = trim((string) $term->get('field_interest_slack_channel')->value);
            if ($term_channel !== '') {
              $channel = $term_channel;
              $source = 'area_interest';
              break;
            }
          }
        }
      }

      $row = [
        'nid' => (int) $node->id(),
        'label' => (string) $node->label(),
        'channel' => $channel !== '' ? $channel : '-',
        'source' => $source !== '' ? $source : '-',
      ];

      if ($channel === '') {
        $uncovered_rows[] = $row;
      }
      else {
        $covered_rows[] = $row;
      }
    }

    $total = count($nodes);
    $covered = count($covered_rows);
    $uncovered = count($uncovered_rows);
    $coverage_pct = $total > 0 ? round(($covered / $total) * 100, 1) : 0;

    $this->logger()->notice('Item nodes: {total}', ['total' => $total]);
    $this->logger()->notice('Covered by Slack routing: {covered} ({pct}%)', [
      'covered' => $covered,
      'pct' => $coverage_pct,
    ]);
    $this->logger()->notice('Missing Slack routing: {uncovered}', ['uncovered' => $uncovered]);

    if ($uncovered > 0) {
      $this->io()->title('Uncovered item nodes (sample)');
      $this->io()->table(
        ['nid', 'label', 'channel', 'source'],
        array_slice($uncovered_rows, 0, $limit)
      );
    }

    if ($show_covered && $covered > 0) {
      $this->io()->title('Covered item nodes (sample)');
      $this->io()->table(
        ['nid', 'label', 'channel', 'source'],
        array_slice($covered_rows, 0, $limit)
      );
    }
  }

  /**
   * Fills empty tool profile fields from a tool profile file.
   *
   * For the first run: the Makerspace Network already copied these facts from
   * the public tool pages. Never overwrites a field that has a value, and never
   * marks limits as checked, because nobody has checked them.
   *
   * @param string $file
   *   Path to the JSON file, such as data/tools/makehaven.json from
   *   makehaven/makerspace-network.
   *
   * @command asset-status:import-tool-profile
   * @option save Save the values instead of only listing them.
   * @usage drush asset-status:import-tool-profile makehaven.json
   * @usage drush asset-status:import-tool-profile makehaven.json --save
   */
  public function importToolProfile(string $file, array $options = ['save' => FALSE]): void {
    $data = is_readable($file) ? json_decode((string) file_get_contents($file), TRUE) : NULL;
    if (!is_array($data) || ($data['schema'] ?? '') !== ToolProfile::SCHEMA) {
      throw new \InvalidArgumentException('Not a tool profile file: ' . $file);
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $changed = 0;
    foreach ($data['tools'] ?? [] as $tool) {
      if (!preg_match('/^item-(\d+)$/', $tool['id'] ?? '', $m)) {
        continue;
      }
      $node = $storage->load((int) $m[1]);
      if (!$node instanceof NodeInterface || $node->bundle() !== 'item') {
        $this->logger()->warning('No tool page for ' . $tool['id'] . ' (' . ($tool['name'] ?? '') . ')');
        continue;
      }
      $set = [];
      foreach (ToolProfile::fields($tool) as $field => $value) {
        if ($node->hasField($field) && $node->get($field)->isEmpty()) {
          $node->set($field, $value);
          $set[] = $field;
        }
      }
      if ($set) {
        $changed++;
        $this->output()->writeln($node->label() . ': ' . implode(', ', $set));
        if ($options['save']) {
          $node->save();
        }
      }
    }
    $this->output()->writeln(($options['save'] ? 'Saved ' : 'Would change ') . $changed . ' tool(s).');
  }

}
