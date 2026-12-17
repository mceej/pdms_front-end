<?php

/**
 * Gives older DRMD targets the program type they always had: ECT.
 *
 * Early DRMD targets were saved without one. The server now keeps a target's
 * program type fixed once saved, so it is written down here once.
 *
 * Run it from the project root:
 *   php scripts/backfill-target-program-type.php           # shows what it would change
 *   php scripts/backfill-target-program-type.php --apply   # changes it
 */

require_once __DIR__ . '/../src/FirebaseAdmin.php';

$apply = in_array('--apply', $argv, true);
$admin = new FirebaseAdmin((require __DIR__ . '/../config.php')['firebase']);
$changes = [];

foreach ($admin->read('targets') ?: [] as $id => $target) {
    if (($target['section'] ?? '') === 'DRMD' && trim((string) ($target['programType'] ?? '')) === '') {
        // Only this one field is written; the rest of the target is left alone.
        $changes[$id . '/programType'] = 'ECT';
        echo "$id: programType will be ECT\n";
    }
}

printf("\n%d DRMD targets have no program type.\n", count($changes));

if ($changes === [] || ! $apply) {
    exit($changes === [] ? "Nothing to do.\n" : "Nothing was written. Add --apply to change them.\n");
}

$admin->patch('targets', $changes);

echo "Done.\n";
