<?php

require_once __DIR__ . '/GeographyIndex.php';

/**
 * The rules a payout target has to pass before it is saved.
 *
 * Each rule is its own small function, named for the acceptance criterion it
 * answers, so a rule can be found and changed without reading the others.
 * Every problem is collected, not just the first, so the person sees all of
 * them at once.
 */
class TargetRules
{
    /** Which program types each section may target. */
    public const PROGRAM_TYPES = [
        'CIS' => ['AICS', 'AICS-Uplift', 'AKAP'],
        'DRMD' => ['ECT'],
    ];

    /** Which types of assistance each section may target. */
    public const ASSISTANCE_TYPES = [
        'CIS' => ['Cash Assistance', 'Cash Relief Assistance', 'Food Assistance', 'Educational Assistance'],
        'DRMD' => ['Food Assistance', 'Cash Relief Assistance', 'Educational Assistance'],
    ];

    /** The program each section's targets are paid under. */
    private const PAYOUT_TYPE = ['CIS' => 'AICS', 'DRMD' => 'ECT'];

    /** @var array<int, string> */
    private array $problems = [];

    /**
     * @param array<string, mixed> $targets every target in the database, keyed by id
     */
    public function __construct(private GeographyIndex $geographies, private array $targets)
    {
    }

    /**
     * Who may add or change a section's targets: an administrator, or the
     * RDV Focal of that section. MANCOM only reads.
     *
     * @param array<string, mixed> $profile
     */
    public static function canWrite(array $profile, string $section): bool
    {
        return ($profile['role'] ?? '') === 'ADMIN'
            || (($profile['role'] ?? '') === 'RDV Focal' && ($profile['section'] ?? '') === $section);
    }

    /**
     * Who may see a section's targets: an administrator or MANCOM sees every
     * section, an RDV Focal sees their own.
     *
     * @param array<string, mixed> $profile
     */
    public static function canRead(array $profile, string $section): bool
    {
        return in_array($profile['role'] ?? '', ['ADMIN', 'MANCOM'], true)
            || (($profile['role'] ?? '') === 'RDV Focal' && ($profile['section'] ?? '') === $section);
    }

    /**
     * Check what was sent and turn it into the record to save.
     *
     * @param array<string, mixed> $input what the form sent
     * @param array<string, mixed>|null $existing the stored target when editing, null when adding
     *
     * @return array<string, mixed> the fields to save
     *
     * @throws InvalidArgumentException listing every problem found
     */
    public function check(array $input, string $section, ?array $existing, ?string $id): array
    {
        $this->problems = [];

        $programType = $this->programType($input, $section, $existing);
        $assistanceType = $this->assistanceType($input, $section, $existing);
        $beneficiaries = $this->beneficiaries($input['targetBeneficiary'] ?? null);
        $disbursement = $this->disbursement($input['targetDisbursement'] ?? ($existing['targetDisbursement'] ?? 0));
        [$dateStart, $dateEnd] = $this->dates($input['dateStart'] ?? '', $input['dateEnd'] ?? '');
        $place = $this->place($input);

        if ($this->problems === [] && $place !== null) {
            $this->noDuplicate($section, $programType, $assistanceType, $place, $dateStart, $dateEnd, $id);
        }

        if ($this->problems !== []) {
            throw new InvalidArgumentException(implode(' ', $this->problems));
        }

        $record = $place + [
            'section' => $section,
            'payoutType' => self::PAYOUT_TYPE[$section],
            'programType' => $programType,
            'assistanceType' => $assistanceType,
            'targetBeneficiary' => $beneficiaries,
            'targetDisbursement' => $disbursement,
            'dateStart' => $dateStart,
            'dateEnd' => $dateEnd,
        ];

        // Optional text the older forms used, kept when sent.
        foreach (['payoutSite', 'disasterName'] as $field) {
            $value = trim((string) ($input[$field] ?? ($existing[$field] ?? '')));

            if ($value !== '') {
                $record[$field] = substr($value, 0, 200);
            }
        }

        return $record;
    }

    /**
     * Scenario 2 and 3: the program type belongs to the section, and an
     * existing target keeps the one it was created with.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $existing
     */
    private function programType(array $input, string $section, ?array $existing): string
    {
        $sent = trim((string) ($input['programType'] ?? ''));

        if ($existing !== null) {
            // Older DRMD targets were saved without one; they were always ECT.
            $kept = (string) ($existing['programType'] ?? ($section === 'DRMD' ? 'ECT' : ''));

            if ($kept !== '') {
                if ($sent !== '' && $sent !== $kept) {
                    $this->problems[] = "The program type of a target cannot be changed (it is $kept).";
                }

                return $kept;
            }
        }

        if (! in_array($sent, self::PROGRAM_TYPES[$section], true)) {
            $this->problems[] = 'Choose a program type: ' . implode(', ', self::PROGRAM_TYPES[$section]) . '.';
        }

        return $sent;
    }

    /**
     * Scenario 2: the type of assistance is one the section offers. A target
     * saved before the list existed may keep its old value.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $existing
     */
    private function assistanceType(array $input, string $section, ?array $existing): string
    {
        $sent = trim((string) ($input['assistanceType'] ?? ''));

        if ($existing !== null && $sent !== '' && $sent === ($existing['assistanceType'] ?? null)) {
            return $sent;
        }

        if (! in_array($sent, self::ASSISTANCE_TYPES[$section], true)) {
            $this->problems[] = 'Choose a type of assistance: ' . implode(', ', self::ASSISTANCE_TYPES[$section]) . '.';
        }

        return $sent;
    }

    /**
     * Scenario 4: target beneficiaries are a positive whole number.
     */
    private function beneficiaries(mixed $value): int
    {
        $number = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($number === false) {
            $this->problems[] = 'Target beneficiaries must be a whole number of 1 or more.';

            return 0;
        }

        return $number;
    }

    /**
     * The target amount is a number of zero or more.
     */
    private function disbursement(mixed $value): float
    {
        if (! is_numeric($value) || (float) $value < 0) {
            $this->problems[] = 'The target disbursement must be a number of zero or more.';

            return 0.0;
        }

        return (float) $value;
    }

    /**
     * Scenario 4: both dates are real dates, and the end is not before the start.
     *
     * @return array{0: string, 1: string}
     */
    private function dates(mixed $start, mixed $end): array
    {
        $start = trim((string) $start);
        $end = trim((string) $end);

        foreach (['Start Date' => $start, 'End Date' => $end] as $name => $date) {
            if (! $this->isDate($date)) {
                $this->problems[] = "$name must be a real date.";
            }
        }

        if ($this->isDate($start) && $this->isDate($end) && $end < $start) {
            $this->problems[] = 'End Date cannot be earlier than Start Date.';
        }

        return [$start, $end];
    }

    private function isDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $part) === 1
            && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);
    }

    /**
     * Scenario 4: the province, city/municipality and barangay are real PSGC
     * places, each inside the one above it.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, string>|null the ids and names, as stored
     */
    private function place(array $input): ?array
    {
        $province = trim((string) ($input['province'] ?? ''));
        $city = trim((string) ($input['city'] ?? ''));
        $barangay = trim((string) ($input['barangay'] ?? ''));

        if ($province === '' || $city === '' || $barangay === '') {
            $this->problems[] = 'Fill in Province, City/Municipality and Barangay.';

            return null;
        }

        $place = $this->geographies->resolve($province, $city, $barangay);

        if ($place === null) {
            $this->problems[] = "$barangay, $city, $province is not a barangay of that city/municipality and province.";
        }

        return $place;
    }

    /**
     * Scenario 5: no other target of the same section, program type and type
     * of assistance covers the same barangay on overlapping dates. The same
     * site on different days is allowed.
     *
     * @param array<string, string> $place
     */
    private function noDuplicate(
        string $section,
        string $programType,
        string $assistanceType,
        array $place,
        string $dateStart,
        string $dateEnd,
        ?string $id
    ): void {
        foreach ($this->targets as $otherId => $other) {
            if (! is_array($other) || (string) $otherId === $id || ($other['section'] ?? '') !== $section) {
                continue;
            }

            $otherType = (string) ($other['programType'] ?? ($section === 'DRMD' ? 'ECT' : ''));

            if ($otherType !== $programType
                || strcasecmp((string) ($other['assistanceType'] ?? ''), $assistanceType) !== 0) {
                continue;
            }

            $otherPlace = $this->geographies->resolve(
                (string) ($other['provinceName'] ?? ''),
                (string) ($other['municipalityName'] ?? ''),
                (string) ($other['barangayName'] ?? '')
            );

            $otherStart = (string) ($other['dateStart'] ?? '');
            $otherEnd = (string) ($other['dateEnd'] ?? '');

            if ($otherPlace !== null
                && $otherPlace['barangayId'] === $place['barangayId']
                && $dateStart <= $otherEnd
                && $otherStart <= $dateEnd) {
                $this->problems[] = sprintf(
                    'This duplicates a target already set for %s, %s: %s, %s, %s to %s.',
                    $place['barangayName'],
                    $place['municipalityName'],
                    $programType,
                    $assistanceType,
                    $otherStart,
                    $otherEnd
                );

                return;
            }
        }
    }
}
