<?php

namespace Drupal\usagov_log_stdout\Logger;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\log_stdout\Logger\Stdout;

/**
 * Writes log_stdout entries with every value escaped for a JSON string.
 *
 * Our log_stdout format (config/sync/log_stdout.settings.yml) is JSON-shaped:
 * [drupal "key":"@placeholder",...]. The logshipper (cg-logshipper, Fluent
 * Bit) extracts everything between "[drupal " and the first "]", wraps it in
 * braces, and New Relic parses the result as JSON into drupal.* attributes.
 * log_stdout fills the placeholders with strtr() and escapes nothing, so a
 * double quote (attacker-controlled referers, paths) or a backslash (PHP class
 * names in exception messages) breaks the JSON. New Relic then keeps only the
 * fields before the error, and drupal.message, the last field, is lost.
 *
 * This class:
 * - JSON-escapes every value, which also folds multi-line messages onto one
 *   line, since PHP-FPM splits worker output on newlines;
 * - writes "]" as \u005d so the logshipper's regex finds the real closing
 *   bracket;
 * - caps the entry at MAX_ENTRY_BYTES, so New Relic doesn't cut the drupal
 *   attribute mid-JSON. Its attribute values are limited to 4094 characters.
 *   PHP-FPM's log_limit is raised above this cap in php-fpm.conf.
 *
 * NIST 800-53: AU-3 - Content of Audit Records
 * NIST 800-53: AU-9 - Protection of Audit Information (request data written to
 * the log can't change the record's structure)
 */
class JsonEscapedStdout extends Stdout {

  /**
   * Largest entry written, in bytes, before the line ending.
   */
  public const MAX_ENTRY_BYTES = 4000;

  /**
   * Largest escaped value for each request-supplied field, in bytes.
   *
   * The message gets whatever is left of MAX_ENTRY_BYTES.
   */
  public const MAX_FIELD_BYTES = 1024;

  /**
   * Appended to a value that was shortened to fit.
   */
  public const TRUNCATION_MARKER = ' (truncated)';

  /**
   * Writes a log entry in the configured format with escaped values.
   *
   * @param mixed $level
   *   The RFC log level.
   * @param string|\Stringable $message
   *   The message, which may contain placeholders.
   * @param array<string, mixed> $context
   *   The placeholder values and the request details from LoggerChannel.
   */
  public function log($level, $message, array $context = []): void {
    global $base_url;

    $fmt = $this->config->get('format');
    if (empty($fmt)) {
      // log_stdout's default format is plain text; escaping doesn't apply.
      parent::log($level, $message, $context);
      return;
    }

    if ($level > $this->config->get('severity_level')) {
      // Severity level is above the ones we want to log.
      return;
    }

    // Populate the message placeholders and then replace them in the message.
    $variables = $this->parser->parseMessagePlaceholders($message, $context);
    $message = empty($variables) ? (string) $message : strtr((string) $message, $variables);

    $timestamp = (int) ($context['timestamp'] ?? time());
    $values = [
      '@base_url'    => (string) $base_url,
      '@timestamp'   => (string) $timestamp,
      '@severity'    => strtoupper((string) RfcLogLevel::getLevels()[$level]),
      '@type'        => (string) ($context['channel'] ?? ''),
      '@uid'         => (string) ($context['uid'] ?? ''),
      '@request_uri' => (string) ($context['request_uri'] ?? ''),
      '@referer'     => (string) ($context['referer'] ?? ''),
      '@ip'          => (string) ($context['ip'] ?? ''),
      '@link'        => strip_tags((string) ($context['link'] ?? '')),
      '@date'        => date('Y-m-d\TH:i:s', $timestamp),
    ];
    $replacements = array_map(
      fn (string $value): string => static::escape($value, self::MAX_FIELD_BYTES),
      $values,
    );

    // Give the message whatever room the other fields leave.
    $budget = self::MAX_ENTRY_BYTES - strlen(strtr($fmt, $replacements + ['@message' => '']));
    $replacements['@message'] = static::escape(strip_tags($message), max(0, $budget));

    $output = ($this->config->get('use_stderr') == '1' && $level <= RfcLogLevel::WARNING)
      ? fopen('php://stderr', 'w')
      : fopen('php://stdout', 'w');
    fwrite($output, strtr($fmt, $replacements) . "\r\n");
    fclose($output);
  }

  /**
   * Escapes a value for a JSON string and shortens it to fit.
   *
   * @param string $value
   *   The raw value.
   * @param int $max_bytes
   *   The longest the escaped value may be, in bytes.
   *
   * @return string
   *   The escaped value without surrounding quotes, at most $max_bytes long.
   */
  public static function escape(string $value, int $max_bytes): string {
    $escaped = static::jsonString($value);
    if (strlen($escaped) <= $max_bytes) {
      return $escaped;
    }
    // Start by keeping the same share of the raw value as the share of the
    // escaped value that fits, then tighten until it fits.
    $keep = intdiv(strlen($value) * $max_bytes, strlen($escaped)) - strlen(self::TRUNCATION_MARKER);
    while ($keep > 0) {
      $escaped = static::jsonString(mb_strcut($value, 0, $keep, 'UTF-8') . self::TRUNCATION_MARKER);
      $overflow = strlen($escaped) - $max_bytes;
      if ($overflow <= 0) {
        return $escaped;
      }
      // Each raw byte dropped shortens the escaped text by at least one byte.
      $keep -= $overflow;
    }
    return '';
  }

  /**
   * Encodes a value as the inside of a JSON string.
   *
   * @param string $value
   *   The raw value.
   *
   * @return string
   *   The JSON-escaped value without surrounding quotes, with "]" written as
   *   \u005d so the logshipper's "[drupal ...]" regex isn't cut short.
   */
  protected static function jsonString(string $value): string {
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    return str_replace(']', '\u005d', substr($json, 1, -1));
  }

}
