<?php

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

// Base class for every test. check() asserts like assertSame(), and also records the case for the
// test-case table that TestReport writes after each run.
//
// A case's label, such as "UT-05 Username of exactly 50 characters", is its data set name, or the
// method's #[TestDox] text when it has no data provider. The label's first word is the test-case ID.
abstract class LabTestCase extends TestCase
{
    protected function check(string $input, mixed $expected, mixed $actual): void
    {
        [$id, $case] = array_pad(explode(' ', $this->caseLabel(), 2), 2, '');
        $file  = (string)(new ReflectionClass($this))->getFileName();
        $suite = str_contains($file, DIRECTORY_SEPARATOR . 'Integration' . DIRECTORY_SEPARATOR) ? 'Integration' : 'Unit';

        TestReport::record($suite, $id, $case, $input, $expected, $actual);
        $this->assertSame($expected, $actual, "{$id} {$case}");
    }

    // A short, readable form of a test input: long runs of one character show as "a" × 51.
    protected static function show(string $value): string
    {
        $length = mb_strlen($value);
        if ($length <= 24) {
            return '"' . $value . '"';
        }
        $first = mb_substr($value, 0, 1);
        if (str_repeat($first, $length) === $value) {
            return sprintf('"%s" × %d', $first, $length);
        }
        return sprintf('"%s…" (%d characters)', mb_substr($value, 0, 20), $length);
    }

    private function caseLabel(): string
    {
        $data = $this->dataName();
        if (is_string($data) && $data !== '') {
            return $data;
        }
        foreach ((new ReflectionMethod($this, $this->name()))->getAttributes(TestDox::class) as $attribute) {
            return $attribute->getArguments()[0];
        }
        return $this->name();
    }
}
