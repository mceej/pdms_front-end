<?php

/**
 * Runs every payout-target rule against good and bad input, with made-up
 * places and targets. It never touches the database.
 *
 * Run it from the project root:  php scripts/check-target-rules.php
 */

require_once __DIR__ . '/../src/TargetRules.php';

$geographies = new GeographyIndex([
    'p1' => ['level' => 'province', 'name' => 'Davao Oriental'],
    'm1' => ['level' => 'municipality', 'name' => 'Lupon', 'parentId' => 'p1'],
    'm2' => ['level' => 'municipality', 'name' => 'Manay', 'parentId' => 'p1'],
    'b1' => ['level' => 'barangay', 'name' => 'Calapagan', 'parentId' => 'm1'],
    'b2' => ['level' => 'barangay', 'name' => 'Lambog', 'parentId' => 'm2'],
]);

$stored = [
    't1' => [
        'section' => 'CIS', 'programType' => 'AICS', 'assistanceType' => 'Cash Assistance',
        'provinceName' => 'Davao Oriental', 'municipalityName' => 'Lupon', 'barangayName' => 'Calapagan',
        'dateStart' => '2026-12-01', 'dateEnd' => '2026-12-05', 'targetBeneficiary' => 100,
    ],
    't2' => [
        'section' => 'DRMD', 'assistanceType' => 'Food Assistance',
        'provinceName' => 'Davao Oriental', 'municipalityName' => 'Manay', 'barangayName' => 'Lambog',
        'dateStart' => '2026-12-01', 'dateEnd' => '2026-12-01', 'targetBeneficiary' => 50,
    ],
];

$good = [
    'programType' => 'AKAP', 'assistanceType' => 'Cash Assistance', 'targetBeneficiary' => 25,
    'province' => 'Davao Oriental', 'city' => 'Lupon', 'barangay' => 'Calapagan',
    'dateStart' => '2026-12-10', 'dateEnd' => '2026-12-12',
];

// [what is being tried, section, changes to $good, existing id or null, should it pass?]
$cases = [
    ['a complete new CIS target', 'CIS', [], null, true],
    ['0 beneficiaries', 'CIS', ['targetBeneficiary' => 0], null, false],
    ['2.5 beneficiaries', 'CIS', ['targetBeneficiary' => 2.5], null, false],
    ['negative beneficiaries', 'CIS', ['targetBeneficiary' => -3], null, false],
    ['beneficiaries as text "25"', 'CIS', ['targetBeneficiary' => '25'], null, true],
    ['End Date before Start Date', 'CIS', ['dateStart' => '2026-12-12', 'dateEnd' => '2026-12-10'], null, false],
    ['a date that does not exist', 'CIS', ['dateEnd' => '2026-02-30'], null, false],
    ['barangay from another town', 'CIS', ['barangay' => 'Lambog'], null, false],
    ['town from another province', 'CIS', ['province' => 'Davao del Norte'], null, false],
    ['no barangay', 'CIS', ['barangay' => ''], null, false],
    ['ECT program type under CIS', 'CIS', ['programType' => 'ECT'], null, false],
    ['unknown type of assistance', 'CIS', ['assistanceType' => 'Free Lunch'], null, false],
    ['duplicate: same site, overlapping dates', 'CIS', ['programType' => 'AICS', 'dateStart' => '2026-12-04', 'dateEnd' => '2026-12-08'], null, false],
    ['same site on different days', 'CIS', ['programType' => 'AICS', 'dateStart' => '2026-12-06', 'dateEnd' => '2026-12-08'], null, true],
    ['same site and dates, other program type', 'CIS', ['dateStart' => '2026-12-01', 'dateEnd' => '2026-12-05'], null, true],
    ['editing t1 without changes is not its own duplicate', 'CIS', ['programType' => 'AICS', 'dateStart' => '2026-12-01', 'dateEnd' => '2026-12-05'], 't1', true],
    ['editing t1 to change its program type', 'CIS', ['programType' => 'AKAP'], 't1', false],
    ['editing an old DRMD target with no program type', 'DRMD', ['programType' => 'ECT', 'assistanceType' => 'Food Assistance', 'city' => 'Manay', 'barangay' => 'Lambog'], 't2', true],
    ['editing that DRMD target to AICS', 'DRMD', ['programType' => 'AICS', 'assistanceType' => 'Food Assistance', 'city' => 'Manay', 'barangay' => 'Lambog'], 't2', false],
];

$failures = 0;

foreach ($cases as [$name, $section, $changes, $existingId, $shouldPass]) {
    $rules = new TargetRules($geographies, $stored);

    try {
        $record = $rules->check(array_merge($good, $changes), $section, $existingId ? $stored[$existingId] : null, $existingId);
        $passed = true;
        $said = 'saved as ' . $record['programType'] . ' in ' . $record['barangayName'];
    } catch (InvalidArgumentException $problem) {
        $passed = false;
        $said = $problem->getMessage();
    }

    $ok = $passed === $shouldPass;
    $failures += $ok ? 0 : 1;
    printf("%s  %-52s %s\n", $ok ? 'ok  ' : 'FAIL', $name, $said);
}

$roles = [
    ['ADMIN', '', 'CIS', true, true], ['ADMIN', '', 'DRMD', true, true],
    ['MANCOM', '', 'CIS', true, false],
    ['RDV Focal', 'CIS', 'CIS', true, true], ['RDV Focal', 'CIS', 'DRMD', false, false],
    ['RDV Focal', 'DRMD', 'DRMD', true, true],
];

foreach ($roles as [$role, $own, $section, $read, $write]) {
    $profile = ['role' => $role, 'section' => $own];
    $ok = TargetRules::canRead($profile, $section) === $read && TargetRules::canWrite($profile, $section) === $write;
    $failures += $ok ? 0 : 1;
    printf("%s  %-52s read %s, write %s\n", $ok ? 'ok  ' : 'FAIL', trim("$role $own") . " on $section", $read ? 'yes' : 'no', $write ? 'yes' : 'no');
}

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures checks failed.\n";
exit($failures === 0 ? 0 : 1);
