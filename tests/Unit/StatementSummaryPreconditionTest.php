<?php

namespace BankImport\Tests\Unit;

use BankImport\StatementSummary;
use PHPUnit\Framework\TestCase;

/**
 * When the check after an import cannot be trusted, one record says so instead of a list of entries
 * reported as missing: the read-back of the lines failed ('error'), or the statement has no <Id>, so
 * its lines cannot be told from others ('skipped'). The record has the fields of every verify() record.
 */
class StatementSummaryPreconditionTest extends TestCase
{
    public function test_a_failed_query_is_an_error_whatever_the_scope(): void
    {
        foreach ([false, true] as $scopeEmpty) {
            $record = StatementSummary::verificationPrecondition('stmt-fixture', true, $scopeEmpty);
            $this->assertSame(['verification', 'stmt-fixture', 'error', null], [$record['check'], $record['stmt'], $record['status'], $record['ref']]);
            $this->assertNotSame('', $record['detail']);
        }
    }

    public function test_a_statement_without_an_id_is_skipped(): void
    {
        $record = StatementSummary::verificationPrecondition('', false, true);
        $this->assertSame(['verification', 'skipped'], [$record['check'], $record['status']]);
        $this->assertNotSame('', $record['detail']);
    }

    public function test_otherwise_the_statement_is_checked(): void
    {
        $this->assertNull(StatementSummary::verificationPrecondition('stmt-fixture', false, false));
    }
}
