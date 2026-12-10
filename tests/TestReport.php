<?php

// Collects every case LabTestCase::check() runs and writes them to a Markdown file, so the test-case
// table (ID, input, expected result, actual result, pass/fail) comes straight from a real run.
final class TestReport
{
    private static array $rows = [];

    public static function record(string $suite, string $id, string $case, string $input, mixed $expected, mixed $actual): void
    {
        self::$rows[] = [
            'suite'    => $suite,
            'id'       => $id,
            'case'     => $case,
            'input'    => $input,
            'expected' => self::format($expected),
            'actual'   => self::format($actual),
            'passed'   => $expected === $actual,
        ];
    }

    public static function write(string $file): void
    {
        if (!self::$rows) {
            return;
        }

        $rows = self::$rows;
        usort($rows, static fn ($a, $b) => strnatcmp($a['id'], $b['id']));
        $passed = count(array_filter($rows, static fn ($row) => $row['passed']));

        $lines = [
            '# Test cases',
            '',
            'Written by the last test run (`php tools/phpunit.phar`). Run the tests again rather than editing it.',
            'A run of only some tests lists only those.',
            '',
            '- Run: ' . date('D j M Y, H:i T'),
            '- PHP ' . PHP_VERSION . ', PHPUnit ' . \PHPUnit\Runner\Version::id(),
            sprintf('- %d cases: %d passed, %d failed', count($rows), $passed, count($rows) - $passed),
        ];

        foreach (['Unit' => 'Unit tests', 'Integration' => 'Integration tests'] as $suite => $title) {
            $suite_rows = array_filter($rows, static fn ($row) => $row['suite'] === $suite);
            if (!$suite_rows) {
                continue;
            }
            array_push($lines, '', "## {$title}", '',
                '| ID | Test case | Input | Expected result | Actual result | Status |',
                '|---|---|---|---|---|---|');
            foreach ($suite_rows as $row) {
                $cells   = array_map([self::class, 'cell'], [$row['id'], $row['case'], $row['input'], $row['expected'], $row['actual']]);
                $cells[] = $row['passed'] ? '✅ Pass' : '❌ Fail';
                $lines[] = '| ' . implode(' | ', $cells) . ' |';
            }
        }

        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, implode("\n", $lines) . "\n");
    }

    private static function format(mixed $value, bool $nested = false): string
    {
        if ($value === null) {
            return $nested ? '(none)' : 'No error';
        }
        if ($value === []) {
            return 'No errors';
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = (is_int($key) ? '' : "{$key}: ") . self::format($item, true);
            }
            return implode("\n", $parts);
        }
        return (string)$value;
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n"], ['\|', '<br>'], $text);
    }
}
