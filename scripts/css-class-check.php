<?php

/**
 * @file
 * Reports USWDS classes that are used but not generated in the theme CSS.
 *
 * The theme trims USWDS utility output (see the comment at the top of
 * web/themes/custom/usagov/sass/_uswds-theme.scss). A class that isn't
 * generated does nothing, and the browser doesn't complain. This script finds
 * those classes.
 *
 * It only checks USWDS class names: usa-* components, utilities (bg-*,
 * margin-*, text-*, ...), the layout grid (grid-*), and anything with a
 * responsive or state prefix (tablet:, hover:, ...). Other custom classes are
 * often JS or analytics hooks with no CSS, so they're ignored.
 *
 * Two modes, picked automatically:
 *
 * - Code (plain PHP, no Drupal bootstrap). Scans theme templates, theme JS,
 *   custom modules, and config/sync. CI runs this after compiling the theme:
 *     php scripts/css-class-check.php
 *
 * - Content (run through drush). Scans HTML in text fields (CKEditor body
 *   content and similar), editor-entered class fields, and the uswds_colors
 *   taxonomy, which icon lists print as text-<term name>. Only published,
 *   rendered content is reported unless --include-unpublished is passed:
 *     drush php:script scripts/css-class-check.php
 *     drush php:script scripts/css-class-check.php -- --include-unpublished
 *   bin/css-class-check wraps both modes for the local Docker stack.
 *
 * Classes that are used on purpose without CSS go in
 * scripts/css-class-check.allowlist.
 *
 * Exit codes: 0 = nothing missing, 1 = missing classes found, 2 = error
 * (for example, the theme CSS hasn't been compiled).
 */

declare(strict_types=1);

use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;

/**
 * Returns a setting for the check.
 *
 * - html_field_types: text field types whose values are HTML.
 * - class_list_fields: fields whose plain-text value is printed into a class
 *   attribute.
 * - color_vocabularies: vocabularies whose term names are printed as a text
 *   color utility (paragraph--uswds-icon-list.html.twig: 'text-' ~ color),
 *   mapped to that prefix.
 * - pattern: class names this script checks, after any "prefix:" variants.
 *
 * @param string $name
 *   The setting name.
 *
 * @return mixed
 *   The setting value.
 */
function css_class_check_setting(string $name): mixed {
  return [
    'html_field_types' => ['text', 'text_long', 'text_with_summary'],
    'class_list_fields' => ['field_custom_classes'],
    'color_vocabularies' => ['uswds_colors' => 'text-'],
    'pattern' => '/^(?:usa-|grid-(?:row|col|gap|offset|container)|add-aspect-|add-list-reset$|bg-|border(?:$|-)|(?:top|bottom|left|right)-|circle-|square-|cursor-|display-|flex-|float-|font-|text-|height-|width-|(?:maxh|maxw|minh|minw)-|line-height-|measure-|margin-|padding-|opacity-|order-|outline-|overflow-|pin-|position-|radius-|shadow-|underline-|z-)/',
  ][$name];
}

css_class_check_main(isset($extra) && is_array($extra) ? $extra : array_slice($argv ?? [], 1));

/**
 * Runs the check and exits with the status code described in the file header.
 *
 * @param string[] $args
 *   Command-line arguments.
 */
function css_class_check_main(array $args): void {
  $root = dirname(__DIR__);
  $in_drupal = class_exists('\Drupal', FALSE) && \Drupal::hasContainer();

  if (in_array('--help', $args, TRUE) || in_array('-h', $args, TRUE)) {
    fwrite(STDOUT, "Usage:\n  php scripts/css-class-check.php                 Check code (templates, JS, modules, config)\n  drush php:script scripts/css-class-check.php [-- --include-unpublished]\n                                                   Check database content\n");
    exit(0);
  }

  $core_css = glob($root . '/web/core/modules/system/css/components/*.css') ?: [];
  if (!$core_css) {
    fwrite(STDERR, "WARNING: Drupal core isn't installed (no web/core), so classes defined only by core CSS, such as text-align-*, will be reported as missing. Run composer install first.\n");
  }
  $css_files = array_merge([$root . '/web/themes/custom/usagov/css/styles.css'], $core_css);
  if (!is_file($css_files[0])) {
    fwrite(STDERR, "ERROR: {$css_files[0]} not found. Compile the theme first (bin/npm run build, or npm run scss in the theme directory).\n");
    exit(2);
  }
  $defined = css_class_check_defined_classes($css_files);
  $allowlist = css_class_check_allowlist($root . '/scripts/css-class-check.allowlist');

  if ($in_drupal) {
    $mode = 'content';
    $usages = css_class_check_content_usages(in_array('--include-unpublished', $args, TRUE));
  }
  else {
    $mode = 'code';
    $usages = css_class_check_code_usages($root);
  }

  $missing = [];
  foreach ($usages as $class => $locations) {
    if (isset($defined[$class]) || css_class_check_is_allowed($class, $allowlist)) {
      continue;
    }
    $base = preg_replace('/^(?:[a-z0-9-]+:)+/', '', $class);
    if ($base !== $class || preg_match(css_class_check_setting('pattern'), $base)) {
      $missing[$class] = $locations;
    }
  }
  ksort($missing);

  if (!$missing) {
    fwrite(STDOUT, sprintf("css-class-check (%s): OK. %d USWDS-style classes checked, none missing.\n", $mode, count($usages)));
    exit(0);
  }

  fwrite(STDOUT, sprintf("css-class-check (%s): %d class(es) are used but not defined in the theme CSS:\n\n", $mode, count($missing)));
  foreach ($missing as $class => $locations) {
    fwrite(STDOUT, "  {$class}\n");
    foreach (array_slice(array_unique($locations), 0, 10) as $location) {
      fwrite(STDOUT, "      {$location}\n");
    }
    if (count(array_unique($locations)) > 10) {
      fwrite(STDOUT, sprintf("      ... and %d more\n", count(array_unique($locations)) - 10));
    }
  }
  fwrite(STDOUT, "\nThese classes have no effect on the page. For each one:\n"
    . "  - USWDS utility we stopped generating: turn it back on in\n"
    . "    web/themes/custom/usagov/sass/_uswds-theme.scss (see the comment at the top).\n"
    . "  - Typo, or a class USWDS doesn't have: fix the markup or content.\n"
    . "  - Intentionally CSS-less (JS hook, etc.): add it to scripts/css-class-check.allowlist.\n");
  exit(1);
}

/**
 * Returns the class names defined in the given stylesheets.
 *
 * @param string[] $files
 *   CSS file paths.
 *
 * @return array<string, true>
 *   Class names, unescaped (for example "tablet:grid-col-6"), as keys.
 */
function css_class_check_defined_classes(array $files): array {
  $defined = [];
  foreach ($files as $file) {
    $css = (string) file_get_contents($file);
    // Drop comments, strings, and url() values so "file.png" isn't a class.
    $css = preg_replace(['#/\*.*?\*/#s', '/url\([^)]*\)/i', '/"[^"]*"|\'[^\']*\'/'], '', $css);
    preg_match_all('/\.(-?[_a-zA-Z](?:\\\\.|[_a-zA-Z0-9-])*)/', (string) $css, $matches);
    foreach ($matches[1] as $name) {
      $defined[stripslashes($name)] = TRUE;
    }
  }
  return $defined;
}

/**
 * Loads the allowlist: one class per line, "#" comments, trailing "*" globs.
 *
 * @param string $file
 *   Allowlist path.
 *
 * @return string[]
 *   Allowlist entries.
 */
function css_class_check_allowlist(string $file): array {
  if (!is_file($file)) {
    return [];
  }
  $entries = [];
  foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
    $line = trim(preg_replace('/#.*/', '', $line));
    if ($line !== '') {
      $entries[] = $line;
    }
  }
  return $entries;
}

/**
 * Checks a class against the allowlist.
 *
 * @param string $class
 *   Class name.
 * @param string[] $allowlist
 *   Allowlist entries.
 *
 * @return bool
 *   TRUE if the class is allowlisted.
 */
function css_class_check_is_allowed(string $class, array $allowlist): bool {
  foreach ($allowlist as $entry) {
    if ($entry === $class || (str_ends_with($entry, '*') && str_starts_with($class, substr($entry, 0, -1)))) {
      return TRUE;
    }
  }
  return FALSE;
}

/**
 * Finds class names used in code.
 *
 * @param string $root
 *   Repository root.
 *
 * @return array<string, string[]>
 *   Locations ("path:line") keyed by class name.
 */
function css_class_check_code_usages(string $root): array {
  $theme = $root . '/web/themes/custom/usagov';
  $files = array_merge(
    css_class_check_find_files($theme . '/templates', ['twig']),
    css_class_check_find_files($theme . '/components', ['twig', 'js', 'yml']),
    [$theme . '/usagov.theme'],
    array_filter(
      css_class_check_find_files($theme . '/scripts', ['js']),
      // Skip vendor bundles; their markup is covered by the USWDS CSS.
      fn(string $f) => !preg_match('#/(uswds[^/]*|slick[^/]*|[^/]*\.min)\.js$#', $f)
    ),
    array_filter(
      css_class_check_find_files($root . '/web/modules/custom', ['php', 'module', 'inc', 'theme', 'twig', 'js', 'yml']),
      fn(string $f) => !preg_match('#/web/modules/custom/(tome|samlauth)/|/(tests|node_modules|vendor)/|\.min\.js$#', $f)
    ),
    css_class_check_find_files($root . '/config/sync', ['yml'])
  );

  $usages = [];
  foreach ($files as $file) {
    if (!is_file($file)) {
      continue;
    }
    $relative = substr($file, strlen($root) + 1);
    foreach (css_class_check_extract((string) file_get_contents($file), str_ends_with($file, '.yml')) as [$class, $line]) {
      $usages[$class][] = "{$relative}:{$line}";
    }
  }
  return $usages;
}

/**
 * Lists files under a directory with the given extensions.
 *
 * @param string $dir
 *   Directory to search.
 * @param string[] $extensions
 *   File extensions without the dot.
 *
 * @return string[]
 *   File paths, sorted.
 */
function css_class_check_find_files(string $dir, array $extensions): array {
  if (!is_dir($dir)) {
    return [];
  }
  $files = [];
  $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
  foreach ($iterator as $file) {
    if ($file->isFile() && in_array($file->getExtension(), $extensions, TRUE)) {
      $files[] = $file->getPathname();
    }
  }
  sort($files);
  return $files;
}

/**
 * Extracts class names from source text (HTML, Twig, PHP, JS, or YAML).
 *
 * Only literal class names are found. Names built at runtime (for example
 * 'text-' ~ color) can't be checked here; content mode covers the ones that
 * come from editor data.
 *
 * @param string $text
 *   Source text.
 * @param bool $is_yaml
 *   Whether to also read YAML "*class:" / "*classes:" keys.
 *
 * @return array<int, array{0: string, 1: int}>
 *   Pairs of [class name, line number].
 */
function css_class_check_extract(string $text, bool $is_yaml = FALSE): array {
  $found = [];
  $patterns = [
    // class="..." / class='...' / class=\"...\" and className = '...'.
    '/\bclass(?:Name)?\s*\+?=\s*(\\\\?["\'`])(.*?)\1/s',
    // addClass(), classList.add/toggle/replace(), setAttribute("class", ...).
    '/(?:addClass|toggleClass|classList\.(?:add|toggle|replace)|setAttribute)\s*\(((?:[^()]|\([^()]*\))*)\)/s',
    // 'class' => [...], {'class': [...]}, set classes = [...], *_classes = ...
    '/(?:["\']class["\']|\b[a-z_]*classes)\s*(?:=>|=|:)\s*(\[[^\]]*\]|\'[^\']*\'|"[^"]*")/s',
    // $variables['attributes']['class'][] = '...'.
    '/\[["\']class["\']\]\s*\[\s*\]\s*=\s*(\'[^\']*\'|"[^"]*")/',
  ];
  if ($is_yaml) {
    $patterns[] = '/^[ \t]*(?:[a-z_]*_)?class(?:es)?:[ \t]*(.+)$/m';
  }

  foreach ($patterns as $index => $pattern) {
    preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($matches as $match) {
      $value = end($match);
      $line = substr_count($text, "\n", 0, $match[0][1]) + 1;
      if ($index === 1 && str_starts_with($match[0][0], 'setAttribute') && !preg_match('/^\s*["\']class["\']\s*,/', $value[0])) {
        continue;
      }
      // Attribute values are the class list itself; everything else is code,
      // so only its quoted string literals count.
      $chunks = $index === 0 ? [$value[0]] : css_class_check_literals($value[0]);
      if ($is_yaml && $index === count($patterns) - 1) {
        $chunks = [trim($value[0], " \t'\"")];
      }
      foreach ($chunks as $chunk) {
        foreach (css_class_check_split($chunk) as $class) {
          $found[] = [$class, $line];
        }
      }
    }
  }
  return $found;
}

/**
 * Returns the contents of quoted string literals in a code fragment.
 *
 * @param string $code
 *   Code fragment.
 *
 * @return string[]
 *   Literal contents.
 */
function css_class_check_literals(string $code): array {
  preg_match_all('/\'((?:\\\\.|[^\'\\\\])*)\'|"((?:\\\\.|[^"\\\\])*)"|`([^`]*)`/s', $code, $matches, PREG_SET_ORDER);
  $literals = [];
  foreach ($matches as $match) {
    $literals[] = $match[3] ?? $match[2] ?? $match[1];
  }
  return $literals;
}

/**
 * Splits a class attribute value into literal class names.
 *
 * Template expressions ({{ }}, {% %}, ${ }, <?php ?>) are removed, but string
 * literals inside them are kept, so {{ x ? 'usa-foo' }} still yields usa-foo.
 *
 * @param string $value
 *   Attribute value.
 *
 * @return string[]
 *   Class names.
 */
function css_class_check_split(string $value): array {
  $value = preg_replace_callback(
    '/\{\{.*?\}\}|\{%.*?%\}|\$\{[^}]*\}|<\?php.*?\?>/s',
    fn(array $m) => ' ' . implode(' ', css_class_check_literals($m[0])) . ' ',
    $value
  );
  $classes = [];
  foreach (preg_split('/\s+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY) as $token) {
    // Keep plain names; drop stubs of concatenation ("text-") and code.
    if (preg_match('/^-?[A-Za-z_][A-Za-z0-9_:-]*$/', $token) && !preg_match('/[-_:]$/', $token)) {
      $classes[] = $token;
    }
  }
  return $classes;
}

/**
 * Finds class names used in database content.
 *
 * @param bool $include_unpublished
 *   Whether to report unpublished and unreferenced content too.
 *
 * @return array<string, string[]>
 *   Locations keyed by class name.
 */
function css_class_check_content_usages(bool $include_unpublished): array {
  $database = \Drupal::database();
  $usages = [];

  foreach (css_class_check_content_columns() as $source) {
    $query = $database->select($source['table'], 't')->fields('t', [$source['id_column'], $source['column']]);
    if ($source['is_html']) {
      $query->condition($source['column'], '%' . $database->escapeLike('class') . '%', 'LIKE');
    }
    else {
      $query->isNotNull($source['column']);
    }
    foreach ($query->execute() as $row) {
      $text = (string) $row->{$source['column']};
      $classes = $source['is_html']
        ? array_column(css_class_check_extract($text), 0)
        : css_class_check_split($text);
      foreach (array_unique($classes) as $class) {
        $usages[$class][] = [$source['entity_type'], (int) $row->{$source['id_column']}, $source['field']];
      }
    }
  }

  // Color terms become text-<name> through the icon list template.
  foreach (css_class_check_setting('color_vocabularies') as $vid => $prefix) {
    $terms = $database->select('taxonomy_term_field_data', 't')
      ->fields('t', ['tid', 'name'])
      ->condition('vid', $vid)
      ->execute();
    foreach ($terms as $term) {
      $usages[$prefix . trim($term->name)][] = [
        'taxonomy_term',
        (int) $term->tid,
        "{$vid} term, used as {$prefix}<name>",
      ];
    }
  }

  // Only describe (and filter) entities whose classes might be missing; that's
  // a short list, so loading them one by one is fine.
  $defined = css_class_check_defined_classes([dirname(__DIR__) . '/web/themes/custom/usagov/css/styles.css']);
  $result = [];
  foreach ($usages as $class => $hits) {
    if (isset($defined[$class])) {
      $result[$class] = [];
      continue;
    }
    foreach ($hits as [$type_id, $id, $field]) {
      $location = css_class_check_describe($type_id, $id, $field, $include_unpublished);
      if ($location !== NULL) {
        $result[$class][] = $location;
      }
    }
    if (empty($result[$class])) {
      unset($result[$class]);
    }
  }
  return $result;
}

/**
 * Lists the database columns content mode reads.
 *
 * @return array<int, array{entity_type: string, field: string, table: string, id_column: string, column: string, is_html: bool}>
 *   HTML text field columns and class-list field columns, current revisions
 *   only.
 */
function css_class_check_content_columns(): array {
  static $sources;
  if (isset($sources)) {
    return $sources;
  }
  $sources = [];
  $entity_type_manager = \Drupal::entityTypeManager();
  $field_manager = \Drupal::service('entity_field.manager');
  foreach ($entity_type_manager->getDefinitions() as $type_id => $definition) {
    if (!$definition->entityClassImplements(FieldableEntityInterface::class)) {
      continue;
    }
    $storage = $entity_type_manager->getStorage($type_id);
    if (!$storage instanceof SqlEntityStorageInterface) {
      continue;
    }
    $mapping = $storage->getTableMapping();
    if (!$mapping instanceof DefaultTableMapping) {
      continue;
    }
    foreach ($field_manager->getFieldStorageDefinitions($type_id) as $field_name => $field_storage) {
      $is_html = in_array($field_storage->getType(), css_class_check_setting('html_field_types'), TRUE);
      $is_class_list = in_array($field_name, css_class_check_setting('class_list_fields'), TRUE);
      if ((!$is_html && !$is_class_list) || $field_storage->hasCustomStorage()) {
        continue;
      }
      $properties = $field_storage->getType() === 'text_with_summary' ? ['value', 'summary'] : ['value'];
      foreach ($properties as $property) {
        $sources[] = [
          'entity_type' => $type_id,
          'field' => $field_name,
          'table' => $mapping->getFieldTableName($field_name),
          'id_column' => $mapping->requiresDedicatedTableStorage($field_storage) ? 'entity_id' : $definition->getKey('id'),
          'column' => $mapping->getFieldColumnName($field_storage, $property),
          'is_html' => $is_html,
        ];
      }
    }
  }
  return $sources;
}

/**
 * Finds the entities whose HTML embeds the given entity by UUID.
 *
 * Paragraphs embedded in CKEditor (<drupal-paragraph data-paragraph-id=...>)
 * live in an embedded_paragraphs entity with no page of its own; this finds
 * the node that shows them.
 *
 * @param string $uuid
 *   UUID of the embedded entity.
 *
 * @return string[]
 *   Descriptions such as "node/158 /some-path".
 */
function css_class_check_find_embedders(string $uuid): array {
  $database = \Drupal::database();
  $found = [];
  foreach (css_class_check_content_columns() as $source) {
    if (!$source['is_html']) {
      continue;
    }
    $ids = $database->select($source['table'], 't')
      ->fields('t', [$source['id_column']])
      ->condition($source['column'], '%' . $database->escapeLike($uuid) . '%', 'LIKE')
      ->distinct()
      ->execute()
      ->fetchCol();
    foreach ($ids as $id) {
      $entity = \Drupal::entityTypeManager()->getStorage($source['entity_type'])->load($id);
      if ($entity) {
        $found[] = css_class_check_entity_label($entity);
      }
    }
  }
  return array_unique($found);
}

/**
 * Returns "type/id /path" for an entity, without the path if it has none.
 *
 * @param \Drupal\Core\Entity\EntityInterface $entity
 *   The entity.
 *
 * @return string
 *   The label.
 */
function css_class_check_entity_label($entity): string {
  $label = $entity->getEntityTypeId() . '/' . $entity->id();
  try {
    if ($entity->hasLinkTemplate('canonical')) {
      $label .= ' ' . $entity->toUrl()->toString();
    }
  }
  catch (\Exception $e) {
    // No usable URL; the entity ID is enough.
  }
  return $label;
}

/**
 * Describes where a content usage lives, or returns NULL to skip it.
 *
 * Paragraphs are reported through their host entity. Unpublished hosts and
 * paragraphs the host no longer references (so they never render) are
 * skipped unless $include_unpublished is set.
 *
 * @param string $type_id
 *   Entity type ID.
 * @param int $id
 *   Entity ID.
 * @param string $field
 *   Field name or note.
 * @param bool $include_unpublished
 *   Whether to keep unpublished/unreferenced usages.
 *
 * @return string|null
 *   A description, or NULL to skip.
 */
function css_class_check_describe(string $type_id, int $id, string $field, bool $include_unpublished): ?string {
  $entity = \Drupal::entityTypeManager()->getStorage($type_id)->load($id);
  if (!$entity) {
    return NULL;
  }
  $via = [];
  $host = $entity;
  while ($host && $host->getEntityTypeId() === 'paragraph') {
    $parent = $host->getParentEntity();
    $parent_field = $host->get('parent_field_name')->value;
    $referenced = $parent && $parent_field && $parent->hasField($parent_field)
      && in_array($host->id(), array_column($parent->get($parent_field)->getValue(), 'target_id'));
    if (!$referenced && !$include_unpublished) {
      return NULL;
    }
    $via[] = "paragraph {$host->id()}" . ($referenced ? '' : ' (not referenced)');
    $host = $parent;
  }
  if (!$host) {
    return $include_unpublished ? "{$type_id}/{$id} {$field} (orphaned)" : NULL;
  }
  $unpublished = $host instanceof EntityPublishedInterface && !$host->isPublished();
  if ($unpublished && !$include_unpublished) {
    return NULL;
  }
  $label = css_class_check_entity_label($host);
  if (!$host->hasLinkTemplate('canonical') && $host->uuid()) {
    $embedders = css_class_check_find_embedders($host->uuid());
    if ($embedders) {
      $label = implode(', ', $embedders) . " (embeds {$label})";
    }
  }
  return $label . " {$field}"
    . ($via ? ' (via ' . implode(' > ', $via) . ')' : '')
    . ($unpublished ? ' (unpublished)' : '');
}
