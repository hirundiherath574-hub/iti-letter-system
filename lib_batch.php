<?php
/*
 * lib_batch.php - helpers for batches (import groups), archive and "last printed".
 * Used by: print_letters.php, recipients.php, log.php
 * Safe to include many times. It only changes the database when a column is missing.
 */

if (!function_exists('ensure_batch_cols')) {
  // Adds batch / imported_at / archived / last_printed to `recipients` if they do not exist yet.
  function ensure_batch_cols($pdo) {
    static $done = false;
    if ($done) return;              // check only once per page load
    $done = true;

    $cols = [
      'batch'        => "VARCHAR(120) NOT NULL DEFAULT ''",
      'imported_at'  => 'DATETIME NULL',
      'archived'     => 'TINYINT(1) NOT NULL DEFAULT 0',
      'last_printed' => 'DATETIME NULL',
    ];

    try {
      $have = [];
      foreach ($pdo->query("SHOW COLUMNS FROM recipients")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $have[strtolower($c['Field'])] = true;
      }
    } catch (Throwable $e) {
      error_log('lib_batch: cannot read recipients columns: ' . $e->getMessage());
      return;
    }

    $addedBatch = false; $addedLast = false;
    foreach ($cols as $name => $def) {
      if (isset($have[$name])) continue;
      try {
        $pdo->exec("ALTER TABLE recipients ADD COLUMN `$name` $def");
        if ($name === 'batch')        $addedBatch = true;
        if ($name === 'last_printed') $addedLast  = true;
      } catch (Throwable $e) {
        error_log('lib_batch: could not add column ' . $name . ': ' . $e->getMessage());
      }
    }

    // Faster batch filtering
    if ($addedBatch) {
      try { $pdo->exec("ALTER TABLE recipients ADD INDEX idx_batch (batch)"); } catch (Throwable $e) { /* ignore */ }
    }
    // If the column is new, fill it from the existing print history
    if ($addedLast) backfill_last_printed($pdo);
  }
}

if (!function_exists('backfill_last_printed')) {
  // Sets recipients.last_printed from print_log (the latest print of each person).
  function backfill_last_printed($pdo) {
    try {
      $pdo->exec("UPDATE recipients r
                  SET r.last_printed = (SELECT MAX(l.printed_at) FROM print_log l WHERE l.recipient_id = r.id)
                  WHERE EXISTS (SELECT 1 FROM print_log l WHERE l.recipient_id = r.id)");
    } catch (Throwable $e) {
      error_log('lib_batch: backfill failed: ' . $e->getMessage());
    }
  }
}

if (!function_exists('mark_printed')) {
  // Call this after letters are printed: mark_printed($pdo, [1, 2, 3]);
  function mark_printed($pdo, $ids) {
    ensure_batch_cols($pdo);
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)$ids))));
    if (!$ids) return;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare("UPDATE recipients SET last_printed = NOW() WHERE id IN ($in)")->execute($ids);
  }
}

if (!function_exists('batch_clip')) {
  // Batch names are limited to 120 characters (the column size).
  function batch_clip($name) {
    $name = trim((string)$name);
    return function_exists('mb_substr') ? mb_substr($name, 0, 120) : substr($name, 0, 120);
  }
}