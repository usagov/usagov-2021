<?php

/**
 * @file
 * Post update functions for the USAGov Extra Functions module.
 */

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\Sql\DefaultTableMapping;

/**
 * Remove the defunct Crazy Egg script tag from "Header HTML" fields.
 *
 * USAGOV-1254: script.crazyegg.com now answers with an empty body, so the tag
 * is only an extra connection and request on every page that has it.
 *
 * The field tables are edited directly instead of saving entities. An entity
 * save would bump the "changed" timestamp, which page.html.twig shows as
 * "Last updated" on pages without a public modified date. Only the default
 * revision and a newer pending draft are cleaned; older history is left as is.
 */
function usagov_extra_functions_post_update_remove_crazyegg_header_html(): string {
  $database = \Drupal::database();
  $entity_type_manager = \Drupal::entityTypeManager();
  $field_name = 'field_header_html';
  $value_column = $field_name . '_value';
  $pattern = '#[ \t]*<script\b[^>]*\bsrc=["\'][^"\']*crazyegg\.com[^"\']*["\'][^>]*>\s*</script>[ \t]*(\r?\n)?#i';
  $messages = [];

  foreach (['node', 'taxonomy_term'] as $entity_type_id) {
    $storage = $entity_type_manager->getStorage($entity_type_id);
    $field_storage = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions($entity_type_id)[$field_name] ?? NULL;
    $mapping = $storage->getTableMapping();
    if (!$field_storage || !$mapping instanceof DefaultTableMapping) {
      continue;
    }
    $entity_type = $storage->getEntityType();
    $data_table = $mapping->getDedicatedDataTableName($field_storage);
    $revision_table = $mapping->getDedicatedRevisionTableName($field_storage);
    $id_key = (string) $entity_type->getKey('id');
    $revision_key = (string) $entity_type->getKey('revision');

    // Revisions to clean: every default revision that has the tag, plus the
    // latest revision of each entity when it's a newer pending draft.
    $revision_ids = $database->select($data_table, 'f')
      ->fields('f', ['revision_id'])
      ->condition($value_column, '%' . $database->escapeLike('crazyegg.com') . '%', 'LIKE')
      ->execute()
      ->fetchCol();
    $latest = $database->select((string) $entity_type->getRevisionTable(), 'r');
    $latest->addExpression("MAX(r.$revision_key)", 'latest');
    $latest->groupBy("r.$id_key");
    $revision_ids = array_unique(array_merge($revision_ids, $latest->execute()->fetchCol()));

    $entity_ids = [];
    $rows_changed = 0;
    foreach (array_chunk($revision_ids, 500) as $chunk) {
      $rows = $database->select($revision_table, 'f')
        ->fields('f', ['entity_id', 'revision_id', 'langcode', 'delta', $value_column])
        ->condition('revision_id', $chunk, 'IN')
        ->condition($value_column, '%' . $database->escapeLike('crazyegg.com') . '%', 'LIKE')
        ->execute()
        ->fetchAll();
      foreach ($rows as $row) {
        $new_value = preg_replace($pattern, '', $row->{$value_column});
        if ($new_value === NULL || $new_value === $row->{$value_column}) {
          continue;
        }
        foreach ([$data_table, $revision_table] as $table) {
          // The data table only holds default revisions, so this is a no-op
          // there for a pending draft.
          $database->update($table)
            ->fields([$value_column => $new_value])
            ->condition('revision_id', $row->revision_id)
            ->condition('langcode', $row->langcode)
            ->condition('delta', $row->delta)
            ->execute();
        }
        $entity_ids[$row->entity_id] = $row->entity_id;
        $rows_changed++;
      }
    }

    if ($entity_ids) {
      $storage->resetCache(array_values($entity_ids));
      Cache::invalidateTags(array_map(fn($id) => "$entity_type_id:$id", array_values($entity_ids)));
    }
    $messages[] = sprintf('%s: removed the Crazy Egg tag from %d field rows on %d entities.', $entity_type_id, $rows_changed, count($entity_ids));
  }

  return implode(' ', $messages);
}
