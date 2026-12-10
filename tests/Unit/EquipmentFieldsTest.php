<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

// The rules for adding and editing equipment: validate_equipment_fields() and normalize_asset_tag()
// in src/includes/validation.php, used by process_equipment.php.
final class EquipmentFieldsTest extends LabTestCase
{
    // A valid record. Each case below changes one field of it.
    private const VALID = [
        'name'      => 'Benchtop pH Meter',
        'asset_tag' => 'LAB-0100',
        'category'  => 'Analytical',
        'location'  => 'Lab B - Room 204',
        'status'    => 'Available',
    ];

    #[TestDox('UT-15 Valid equipment record')]
    public function testValidRecordHasNoErrors(): void
    {
        $this->check('name "Benchtop pH Meter", tag "LAB-0100", category "Analytical", location "Lab B - Room 204", status "Available"',
            [], self::validate([]));
    }

    #[TestDox('UT-18 Asset tag is trimmed and upper-cased')]
    public function testAssetTagIsNormalized(): void
    {
        $this->check('tag " lab-0100 "', 'LAB-0100', normalize_asset_tag(' lab-0100 '));
    }

    public static function fieldCases(): iterable
    {
        $tag_rule = 'Use up to 50 letters, numbers, dots, dashes, slashes or underscores.';

        yield 'UT-16 Name left empty'                => [['name' => ''], 'name', 'Enter the equipment name.'];
        yield 'UT-17 Name of 101 characters'         => [['name' => str_repeat('n', 101)], 'name', 'Use 100 characters or fewer.'];
        yield 'UT-19 Asset tag containing a space'   => [['asset_tag' => 'LAB 0100'], 'asset_tag', $tag_rule];
        yield 'UT-20 Asset tag starting with a dash' => [['asset_tag' => '-LAB0100'], 'asset_tag', $tag_rule];
        yield 'UT-21 Category of 51 characters'      => [['category' => str_repeat('c', 51)], 'category', 'Use 50 characters or fewer.'];
        yield 'UT-22 Location left empty'            => [['location' => ''], 'location', 'Enter where the equipment is kept.'];
        yield 'UT-23 Status that does not exist'     => [['status' => 'Broken'], 'status', 'Choose a status.'];
    }

    #[DataProvider('fieldCases')]
    #[TestDox('$_dataName')]
    public function testFieldRule(array $change, string $field, ?string $expected): void
    {
        $input = implode(', ', array_map(
            static fn ($key, $value) => $key . ' ' . self::show($value),
            array_keys($change), $change
        ));
        $this->check($input, $expected, self::validate($change)[$field] ?? null);
    }

    private static function validate(array $change): array
    {
        $values = $change + self::VALID;
        return validate_equipment_fields($values['name'], $values['asset_tag'], $values['category'], $values['location'], $values['status']);
    }
}
