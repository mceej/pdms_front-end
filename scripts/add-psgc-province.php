<?php

/**
 * Adds a province's real towns and barangays to the geographies branch,
 * taken from the public PSGC list (psgc.gitlab.io).
 *
 * It only adds places. Places already in the database are left alone.
 *
 * Run it from the project root:
 *   php scripts/add-psgc-province.php <PSGC province code> <province id in the database>
 *   php scripts/add-psgc-province.php 112500000 g22            # shows what it would add
 *   php scripts/add-psgc-province.php 112500000 g22 --apply    # adds it
 */

require_once __DIR__ . '/../src/FirebaseAdmin.php';

const PSGC = 'https://psgc.gitlab.io/api';

$provinceCode = $argv[1] ?? '';
$provinceId = $argv[2] ?? '';
$apply = in_array('--apply', $argv, true);

if ($provinceCode === '' || $provinceId === '') {
    exit("Usage: php scripts/add-psgc-province.php <PSGC province code> <province id> [--apply]\n");
}

/**
 * Read one list from the PSGC site.
 *
 * @return array<int, array<string, mixed>>
 */
function psgc(string $path): array
{
    $list = json_decode((string) @file_get_contents(PSGC . '/' . $path . '.json'), true);

    if (! is_array($list)) {
        exit('Could not read ' . PSGC . '/' . $path . "\n");
    }

    return $list;
}

$admin = new FirebaseAdmin((require __DIR__ . '/../config.php')['firebase']);
$existing = $admin->read('geographies') ?: [];

if (($existing[$provinceId]['level'] ?? '') !== 'province') {
    exit("$provinceId is not a province in the database.\n");
}

$new = [];

foreach (psgc('provinces/' . $provinceCode . '/cities-municipalities') as $town) {
    $townId = 'psgc-' . $town['code'];

    $new[$townId] = [
        'level' => 'municipality',
        'name' => $town['name'],
        'parentId' => $provinceId,
        'psgcCode' => $town['code'],
    ];

    foreach (psgc('cities-municipalities/' . $town['code'] . '/barangays') as $barangay) {
        $new['psgc-' . $barangay['code']] = [
            'level' => 'barangay',
            'name' => $barangay['name'],
            'parentId' => $townId,
            'psgcCode' => $barangay['code'],
        ];
    }

    printf("%-22s %d barangays\n", $town['name'], count(array_filter(
        $new,
        static fn (array $place): bool => $place['parentId'] === $townId
    )));
}

// Never overwrite a place that is already there.
$new = array_diff_key($new, $existing);

printf("\n%d places to add under %s (%s).\n", count($new), $existing[$provinceId]['name'], $provinceId);

if (! $apply) {
    exit("Nothing was written. Add --apply to add them.\n");
}

$admin->patch('geographies', $new);

echo "Added.\n";
