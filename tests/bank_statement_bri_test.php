<?php
declare(strict_types=1);

if (!function_exists('mb_strlen')) {
    function mb_strlen(string $value, ?string $encoding = null): int
    {
        return strlen($value);
    }
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'bank_statements.php';

function bank_statement_test_expect(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

bank_statement_test_expect(bank_statement_amount_minor('398000.00') === 39800000,
    'BRI rupiah .00 should convert to minor units.');
bank_statement_test_expect(bank_statement_amount_minor('120000.00') === 12000000,
    'BRI debit should convert to minor units.');

echo "bank_statement_bri_test: OK\n";
