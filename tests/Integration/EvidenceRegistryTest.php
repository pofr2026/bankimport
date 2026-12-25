<?php

namespace BankImport\Tests\Integration;

use BankImport\AccountModeStore;
use BankImport\DolibarrLedger;
use BankImport\EvidenceRegistry;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\StatementFingerprint;
use BankImport\Reconcile\StatementRegister;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportRunner;
use BankImport\Tests\Support\Integration\LedgerFixture;
use BankImport\Tests\Support\Integration\SetupPage;
use PHPUnit\Framework\TestCase;

/**
 * Przyrost 2C na jednorazowym Dolibarrze (docs/specs/tryb-uzgadniaj.md §25.4, §29; UZG-60,
 * UZG-63, P12, W-4, W-5): archiwum pliku bajt w bajt, dowód, źródła i nagłówki wyciągów,
 * wczytanie idempotentne, konflikt treści, przebudowa nagłówków z archiwum, ciągłość z rejestru.
 * Wszystkie rachunki, numery i kwoty fikcyjne.
 */
final class EvidenceRegistryTest extends TestCase
{
    /** Tabele modułu zapisywane przez rejestr. */
    private const REGISTER_TABLES = [EvidenceRegistry::EVIDENCE_TABLE, EvidenceRegistry::SOURCE_TABLE, EvidenceRegistry::HEADER_TABLE];

    /** Tabele modułu trybu `import` i trybu rachunku: rejestr ich nie zmienia (2C-6). */
    private const OTHER_MODULE_TABLES = ['bankimport_statement', 'bankimport_line_ref', AccountModeStore::TABLE, AccountModeStore::LOG_TABLE];

    private static function registry(): EvidenceRegistry
    {
        global $db;
        return new EvidenceRegistry($db);
    }

    /** @param array<string, mixed> $overrides */
    private static function month(string $currency, array $overrides = [], string $messageId = 'MSG-2C-1'): string
    {
        return (new CamtFixtureBuilder())->messageId($messageId)->statement(self::statement($currency, $overrides))->toXml();
    }

    /** @param array<string, mixed> $overrides */
    private static function statement(string $currency, array $overrides = []): array
    {
        return $overrides + [
            'id' => 'STMT-2026-01', 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31', 'currency' => $currency,
            'opening' => '1000.00',
            'entries' => [
                ['amount' => '120.00', 'cd' => 'CRDT', 'ref' => 'B-1', 'bookingDate' => '2026-01-05'],
                ['amount' => '30.50', 'cd' => 'DBIT', 'ref' => 'B-2', 'bookingDate' => '2026-01-12'],
            ],
        ];
    }

    private static function account(): int
    {
        global $db, $user;
        return LedgerFixture::reconcileAccount($db, $user);
    }

    private static function currency(int $account): string
    {
        global $db;
        return LedgerFixture::currency($db, $account);
    }

    private static function ingest(int $account, string $content): array
    {
        global $user;
        return self::registry()->ingest($account, $content, EvidenceRegistry::CHANNEL_UPLOAD, $user);
    }

    /** @return list<array<string, string|null>> wiersze tabeli rejestru danego rachunku albo dowodu */
    private static function rows(string $table, string $where, string $order = 'rowid'): array
    {
        global $db;
        $resql = $db->query('SELECT * FROM ' . MAIN_DB_PREFIX . $table . ' WHERE ' . $where . ' ORDER BY ' . $order);
        self::assertNotFalse($resql, (string) $db->lasterror());
        $rows = [];
        while ($row = $db->fetch_array($resql)) {
            $rows[] = array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY);
        }
        return $rows;
    }

    private static function evidenceOf(string $content): array
    {
        return self::rows(EvidenceRegistry::EVIDENCE_TABLE, "sha256 = '" . hash('sha256', $content) . "'");
    }

    /** Pliki archiwum (nazwa => treść); pusta lista, gdy katalogu jeszcze nie ma. */
    private static function archiveFiles(): array
    {
        $files = [];
        foreach (glob(self::registry()->archiveDirectory() . '/*') ?: [] as $file) {
            $files[basename($file)] = hash_file('sha256', $file);
        }
        ksort($files);
        return $files;
    }

    private static function registerState(): array
    {
        global $db;
        return [FinancialSnapshot::tableChecksums($db, self::REGISTER_TABLES), self::archiveFiles()];
    }

    /** UZG-60, 2C-1: plik bajt w bajt pod nazwą ze skrótu; ponowne wczytanie nie dodaje wierszy ani plików. */
    public function test_2c1_file_is_archived_byte_for_byte_and_reloading_adds_nothing(): void
    {
        $account = self::account();
        // Content unique to this run, so the write and the evidence row are really exercised.
        $content = self::month(self::currency($account), ['id' => 'STMT-2C1-' . $account]);

        $first = self::ingest($account, $content);

        $this->assertNull($first['refusal']);
        $sha = hash('sha256', $content);
        $evidence = self::evidenceOf($content);
        $this->assertCount(1, $evidence);
        $this->assertSame([(string) strlen($content), 'camt.053', '08', EvidenceRegistry::CHANNEL_UPLOAD], [
            $evidence[0]['filesize'], $evidence[0]['message_type'], $evidence[0]['message_version'], $evidence[0]['channel'],
        ]);
        $this->assertSame((int) $evidence[0]['rowid'], $first['evidence']);
        $path = self::registry()->archiveDirectory() . '/' . $sha;
        $this->assertFileExists($path);
        $this->assertSame($content, file_get_contents($path), 'byte for byte');
        $this->assertSame($sha, hash_file('sha256', $path), 'UZG-60: SHA-256 of the archive equals the stored one');
        $this->assertSame([[
            'index' => 0, 'messageType' => 'camt.053', 'statementId' => 'STMT-2C1-' . $account,
            'classification' => StatementFingerprint::NEW, 'registered' => true,
        ]], $first['statements']);
        $this->assertCount(1, self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $account));
        $this->assertCount(1, self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account));

        $before = self::registerState();
        $again = self::ingest($account, $content);

        $this->assertNull($again['refusal']);
        $this->assertSame([StatementFingerprint::DUPLICATE], array_column($again['statements'], 'classification'));
        $this->assertSame([false], array_column($again['statements'], 'registered'));
        $this->assertSame($before, self::registerState(), 'no new rows, no new files');
    }

    /** 2C-2: ten sam wyciąg z innego pliku jest drugim źródłem tego samego nagłówka. */
    public function test_2c2_same_statement_from_another_file_is_an_additional_source(): void
    {
        $account = self::account();
        $currency = self::currency($account);
        self::ingest($account, self::month($currency));

        $reprint = self::month($currency, ['id' => 'STMT-DUPL', 'seq' => '999', 'copyDuplicate' => 'DUPL'], 'MSG-2C-REPRINT');
        $result = self::ingest($account, $reprint);

        $this->assertSame([StatementFingerprint::DUPLICATE], array_column($result['statements'], 'classification'));
        $this->assertSame([true], array_column($result['statements'], 'registered'), 'a new source');
        $this->assertCount(1, self::evidenceOf($reprint));
        $this->assertCount(2, self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $account));
        $headers = self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account);
        $this->assertCount(1, $headers, 'no new statement');
        $this->assertSame(['STMT-2026-01', '1', null], [$headers[0]['statement_id'], $headers[0]['electronic_seq_nb'], $headers[0]['copy_duplicate']], 'values of the first source');
        $this->assertSame([], self::registry()->conflicts($account));
    }

    /** 2C-2: ten sam rachunek i okres z inną treścią to konflikt; nic nie jest nadpisane. */
    public function test_2c2_same_period_with_other_content_is_a_conflict_and_nothing_is_overwritten(): void
    {
        $account = self::account();
        $currency = self::currency($account);
        self::ingest($account, self::month($currency));
        $first = self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account);

        $result = self::ingest($account, self::month($currency, ['opening' => '999.00'], 'MSG-2C-OTHER'));

        $this->assertSame([StatementFingerprint::CONTENT_CONFLICT], array_column($result['statements'], 'classification'));
        $headers = self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account);
        $this->assertCount(2, $headers);
        $this->assertSame($first[0], $headers[0], 'the known statement is unchanged');
        $this->assertSame('99900', $headers[1]['opening_balance']);
        $this->assertSame([[
            'currency' => $currency, 'date_from' => '2026-01-01', 'date_to' => '2026-01-31',
            'headers' => [(int) $headers[0]['rowid'], (int) $headers[1]['rowid']],
        ]], self::registry()->conflicts($account));
        // Which version is right is open: neither is a link of the balance chain.
        $this->assertSame(['skipped'], array_column(self::registry()->continuity($account), 'status'));
    }

    /** 2C-3: przerwanie między zapisem pliku a wierszami; ponowne wczytanie daje stan jak bez przerwy. */
    public function test_2c3_load_interrupted_after_the_file_completes_on_reload(): void
    {
        global $db;
        $account = self::account();
        $reference = self::account();
        $currency = self::currency($account);
        $content = self::month($currency, ['id' => 'STMT-2C3-' . $account]);
        $sha = hash('sha256', $content);
        $path = self::registry()->archiveDirectory() . '/' . $sha;

        $source = MAIN_DB_PREFIX . EvidenceRegistry::SOURCE_TABLE;
        $this->assertTrue((bool) $db->query('RENAME TABLE ' . $source . ' TO ' . $source . '_hidden'));
        try {
            $broken = self::ingest($account, $content);
        } finally {
            if (!$db->query('RENAME TABLE ' . $source . '_hidden TO ' . $source)) {
                throw new \RuntimeException('Source table not restored: ' . $db->lasterror());
            }
        }

        $this->assertSame(AccountModeStore::UNREADABLE, $broken['refusal']);
        $this->assertFileExists($path, 'the file was written before the rows');
        $this->assertSame([], self::evidenceOf($content), 'rows rolled back');
        $this->assertSame([], self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account));
        // Leftover of an interrupted write next to the file: harmless.
        file_put_contents($path . '.tmp-interrupted', substr($content, 0, 10));

        $this->assertNull(self::ingest($account, $content)['refusal']);
        $this->assertNull(self::ingest($reference, $content)['refusal']);

        $this->assertCount(1, self::evidenceOf($content));
        $this->assertSame($content, file_get_contents($path));
        $comparable = static fn(int $id): array => array_map(
            static fn(array $row): array => array_diff_key($row, array_flip(['rowid', 'fk_account', 'fingerprint', 'period_key'])),
            self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $id)
        );
        $this->assertSame($comparable($reference), $comparable($account));
        $this->assertCount(1, self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $account));
        @unlink($path . '.tmp-interrupted');
    }

    /** §39.3: bez pliku na dysku nie ma wiersza, który go wymienia. */
    public function test_a_file_that_cannot_be_archived_is_not_registered(): void
    {
        $account = self::account();
        $content = self::month(self::currency($account), ['id' => 'STMT-UNWRITABLE-' . $account]);
        dol_mkdir(self::registry()->archiveDirectory(), DOL_DATA_ROOT);
        $directory = self::registry()->archiveDirectory();
        $mode = fileperms($directory) & 0777;
        $before = self::registerState();
        chmod($directory, 0555);
        try {
            $result = self::ingest($account, $content);
        } finally {
            chmod($directory, $mode);
        }
        $this->assertSame(EvidenceRegistry::REFUSED_ARCHIVE_UNWRITABLE, $result['refusal']);
        $this->assertSame($before, self::registerState());
    }

    /** UZG-60: plik w archiwum, który nie zgadza się ze swoją nazwą, nie jest nadpisywany; nic nie jest zapisane. */
    public function test_archived_file_that_does_not_match_its_name_is_never_overwritten(): void
    {
        $account = self::account();
        $content = self::month(self::currency($account), ['id' => 'STMT-TAMPER-' . $account]);
        $path = self::registry()->archiveDirectory() . '/' . hash('sha256', $content);
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, 'tampered');

        try {
            $result = self::ingest($account, $content);
            $this->assertSame(EvidenceRegistry::REFUSED_ARCHIVE_MISMATCH, $result['refusal']);
            $this->assertSame('tampered', file_get_contents($path));
            $this->assertSame([], self::evidenceOf($content));
        } finally {
            @unlink($path);
        }
    }

    /**
     * Procedura z INSTALL.md („Beschädigte Archivdatei”): wyzerowany plik archiwum blokuje wczytanie i zostaje
     * nietknięty; po odłożeniu go na bok ten sam wyciąg wczytuje się ponownie, a rejestr się nie zmienia.
     */
    public function test_zeroed_archive_file_blocks_loading_until_it_is_moved_aside(): void
    {
        $account = self::account();
        $content = self::month(self::currency($account), ['id' => 'STMT-ZERO-' . $account]);
        $this->assertNull(self::ingest($account, $content)['refusal']);
        $path = self::registry()->archiveDirectory() . '/' . hash('sha256', $content);
        $headers = self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account);
        $evidence = self::evidenceOf($content);
        file_put_contents($path, '');

        $this->assertSame(EvidenceRegistry::REFUSED_ARCHIVE_MISMATCH, self::ingest($account, $content)['refusal']);
        clearstatcache();
        $this->assertSame(0, filesize($path), 'never overwritten by the module');

        $aside = $path . '.damaged';
        rename($path, $aside);
        try {
            $this->assertNull(self::ingest($account, $content)['refusal']);
            $this->assertSame($content, file_get_contents($path));
            $this->assertNull(self::registry()->rebuild($account));
            $this->assertCount(count($headers), self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account));
            $this->assertSame($evidence, self::evidenceOf($content));
        } finally {
            @unlink($aside);
        }
    }

    /** 2C-4: nagłówki to dane pochodne; po usunięciu przebudowa z archiwum odtwarza je co do wartości. */
    public function test_2c4_headers_are_rebuilt_from_the_archive(): void
    {
        global $db;
        $account = self::account();
        $currency = self::currency($account);
        self::ingest($account, self::month($currency));
        self::ingest($account, self::month($currency, ['id' => 'STMT-DUPL', 'copyDuplicate' => 'DUPL'], 'MSG-2C4-REPRINT'));
        self::ingest($account, self::month($currency, ['opening' => '999.00'], 'MSG-2C4-OTHER'));
        self::ingest($account, (new CamtFixtureBuilder('camt.054'))->messageId('MSG-2C4-NTF')->statement([
            'id' => 'NTF-1', 'currency' => $currency,
            'entries' => [['amount' => '120.00', 'cd' => 'CRDT', 'ref' => 'B-1', 'bookingDate' => '2026-01-05']],
        ])->toXml());
        $withoutRowid = static fn(array $rows): array => array_map(static fn(array $row): array => array_diff_key($row, ['rowid' => true]), $rows);
        $headers = $withoutRowid(self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account));
        $sources = self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $account);
        $this->assertCount(3, $headers);
        $this->assertCount(4, $sources);

        $this->assertTrue((bool) $db->query('DELETE FROM ' . MAIN_DB_PREFIX . EvidenceRegistry::HEADER_TABLE . ' WHERE fk_account = ' . $account));
        // A stale fingerprint (e.g. from an older recipe) is recomputed from the archive.
        $this->assertTrue((bool) $db->query('UPDATE ' . MAIN_DB_PREFIX . EvidenceRegistry::SOURCE_TABLE . " SET fingerprint = '" . str_repeat('0', 64) . "' WHERE fk_account = " . $account));

        $this->assertNull(self::registry()->rebuild($account));

        $this->assertSame($headers, $withoutRowid(self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account)));
        $this->assertSame($sources, self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $account));
    }

    /** 2C-4: przebudowa bez pliku w archiwum odmawia i niczego nie zmienia. */
    public function test_2c4_rebuild_without_the_archived_file_refuses_and_keeps_the_headers(): void
    {
        $account = self::account();
        $content = self::month(self::currency($account), ['id' => 'STMT-GONE-' . $account]);
        self::ingest($account, $content);
        $path = self::registry()->archiveDirectory() . '/' . hash('sha256', $content);
        $before = self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account);
        rename($path, $path . '.away');
        try {
            $this->assertSame(EvidenceRegistry::REFUSED_ARCHIVE_MISMATCH, self::registry()->rebuild($account));
        } finally {
            rename($path . '.away', $path);
        }
        $this->assertSame($before, self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account));
    }

    /** 2C-4: plik, który po zmianie IBAN rachunku w Dolibarrze nie daje już pozycji rachunku: odmowa, nic nie zmienione. */
    public function test_2c4_rebuild_refuses_a_source_the_account_no_longer_matches(): void
    {
        global $db;
        $account = self::account();
        self::ingest($account, self::month(self::currency($account), ['id' => 'STMT-MOVED-' . $account]));
        $before = self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account);
        $this->assertTrue((bool) $db->query('UPDATE ' . MAIN_DB_PREFIX . "bank_account SET iban_prefix = '" . CamtFixtureBuilder::OTHER_IBAN . "' WHERE rowid = " . $account));

        $this->assertSame(EvidenceRegistry::REFUSED_SOURCE_UNMATCHED, self::registry()->rebuild($account));
        $this->assertSame($before, self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account));
    }

    /** 2C-5, P12: ciągłość z rejestru; przerwa w jednej walucie nie wpływa na drugą. */
    public function test_2c5_continuity_comes_from_the_register_per_currency(): void
    {
        global $db;
        $chf = self::account();
        $other = self::account();
        $currency = self::currency($chf);
        $otherCurrency = $currency === 'EUR' ? 'CHF' : 'EUR';
        $this->assertTrue((bool) $db->query('UPDATE ' . MAIN_DB_PREFIX . "bank_account SET currency_code = '" . $otherCurrency . "' WHERE rowid = " . $other));
        // One multi-currency export per month (ISO 20022 allows one Stmt per currency).
        $file = static fn(string $month, string $seq, string $opening, string $otherOpening): string => (new CamtFixtureBuilder())
            ->messageId('MSG-2C5-' . $month)
            ->statement(['id' => 'A-' . $month, 'seq' => $seq, 'from' => $month . '-01', 'to' => $month . '-28', 'currency' => $currency, 'opening' => $opening, 'entries' => []])
            ->statement(['id' => 'B-' . $month, 'seq' => $seq, 'from' => $month . '-01', 'to' => $month . '-28', 'currency' => $otherCurrency, 'opening' => $otherOpening, 'entries' => []])
            ->toXml();
        foreach ([$file('2026-01', '1', '100.00', '50.00'), $file('2026-02', '2', '100.00', '40.00')] as $content) {
            $this->assertNull(self::ingest($chf, $content)['refusal']);
            $this->assertNull(self::ingest($other, $content)['refusal']);
        }

        $this->assertSame(['ok'], array_column(self::registry()->continuity($chf), 'status'));
        $this->assertSame([[
            'check' => 'continuity', 'stmt' => 'B-2026-02', 'status' => 'mismatch', 'ref' => $otherCurrency,
            'expected' => 5000, 'actual' => 4000, 'detail' => 'from_stmt=B-2026-01',
        ]], self::registry()->continuity($other));
    }

    /** E-2: numer wyciągu zaczyna się co roku od 1, a łańcuch rejestru idzie po okresie. */
    public function test_continuity_survives_the_yearly_restart_of_statement_numbers(): void
    {
        $account = self::account();
        $day = fn(string $date, string $seq, string $opening): string => self::month(self::currency($account), [
            'id' => 'YEAR-' . $date, 'seq' => $seq, 'from' => $date, 'to' => $date, 'opening' => $opening, 'entries' => [],
        ], 'MSG-YEAR-' . $account . '-' . $date);
        foreach ([$day('2027-01-02', '1', '100.00'), $day('2026-12-30', '249', '100.00'), $day('2026-12-31', '250', '100.00')] as $content) {
            $this->assertNull(self::ingest($account, $content)['refusal']);
        }
        $this->assertSame(['ok'], array_column(self::registry()->continuity($account), 'status'));

        $this->assertNull(self::ingest($account, $day('2027-01-04', '3', '70.00'))['refusal']);
        $this->assertSame([[
            'check' => 'continuity', 'stmt' => 'YEAR-2027-01-04', 'status' => 'mismatch', 'ref' => self::currency($account),
            'expected' => 10000, 'actual' => 7000, 'detail' => 'from_stmt=YEAR-2027-01-02',
        ]], self::registry()->continuity($account));
    }

    /**
     * E-2, P12: pierwszy wyciąg rejestru to pierwszy w czasie, nie ten o najniższym numerze; po Nowym Roku
     * łańcuch nadal sięga do ostatniego wyciągu tabeli importu sprzed przejścia.
     */
    public function test_p12_predecessor_from_the_import_table_is_found_after_the_yearly_restart(): void
    {
        $account = self::accountSwitchedFromImport([['IMP-12', '12', '100.00', '20.00']]);
        $this->assertNull(self::ingest($account, self::reconcileStatement($account, '13', '110.00'))['refusal']);
        $this->assertNull(self::ingest($account, self::month(self::currency($account), [
            'id' => 'REC-NEXT-YEAR', 'seq' => '1', 'from' => '2027-01-02', 'to' => '2027-01-02', 'opening' => '110.00', 'entries' => [],
        ], 'MSG-P12-NEXT-' . $account))['refusal']);

        $this->assertSame([[
            'check' => 'continuity', 'stmt' => 'REC-13', 'status' => 'mismatch', 'ref' => self::currency($account),
            'expected' => 12000, 'actual' => 11000, 'detail' => 'from_stmt=IMP-12',
        ]], self::registry()->continuity($account));
    }

    /**
     * Rachunek, który w trybie `import` zaimportował wyciągi $statements (każdy: id, seq, saldo
     * otwarcia, jedna wpłata), a potem przeszedł w tryb `reconcile`.
     *
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $statements [id, seq, opening, credit]
     */
    private static function accountSwitchedFromImport(array $statements): int
    {
        global $db, $user;
        $account = HarnessFixtures::createBankAccount($db, $user);
        self::assertTrue((bool) $db->query('UPDATE ' . MAIN_DB_PREFIX . "bank_account SET iban_prefix = '" . CamtFixtureBuilder::IBAN . "' WHERE rowid = " . $account));
        AccountModeFixture::set($db, $account, AccountModePolicy::MODE_IMPORT);
        foreach ($statements as [$id, $seq, $opening, $credit]) {
            $file = tempnam(sys_get_temp_dir(), 'bi-2c-');
            file_put_contents($file, (new CamtFixtureBuilder())->messageId('MSG-P12-' . $account . '-' . $seq)->statement([
                'id' => $id, 'seq' => $seq, 'from' => '2026-01-' . str_pad($seq, 2, '0', STR_PAD_LEFT), 'to' => '2026-01-' . str_pad($seq, 2, '0', STR_PAD_LEFT),
                'currency' => self::currency($account), 'opening' => $opening,
                'entries' => [['amount' => $credit, 'cd' => 'CRDT', 'ref' => 'P12-' . $account . '-' . $seq, 'bookingDate' => '2026-01-' . str_pad($seq, 2, '0', STR_PAD_LEFT)]],
            ])->toXml());
            try {
                self::assertSame([], ImportRunner::importer($db, $account)->processFile($file)['errors']);
            } finally {
                @unlink($file);
            }
        }
        AccountModeFixture::set($db, $account, AccountModePolicy::MODE_RECONCILE);
        return $account;
    }

    /** Wyciąg trybu `reconcile` numer $seq (stycznia, dzień = numer) bez wpisów, z saldem otwarcia $opening. */
    private static function reconcileStatement(int $account, string $seq, string $opening): string
    {
        $day = '2026-01-' . str_pad($seq, 2, '0', STR_PAD_LEFT);
        return self::month(self::currency($account), [
            'id' => 'REC-' . $seq, 'seq' => $seq, 'from' => $day, 'to' => $day, 'opening' => $opening, 'entries' => [],
        ], 'MSG-P12-REC-' . $account . '-' . $seq);
    }

    /** P12, W-4: przy przejściu `import → reconcile` łańcuch zaczyna się od ostatniego wyciągu starej tabeli. */
    public function test_p12_chain_continues_from_the_import_table_after_switching_to_reconcile(): void
    {
        $continuous = self::accountSwitchedFromImport([['IMP-12', '12', '100.00', '20.00']]);
        $this->assertNull(self::ingest($continuous, self::reconcileStatement($continuous, '13', '120.00'))['refusal']);
        $this->assertSame(['ok'], array_column(self::registry()->continuity($continuous), 'status'), 'CLBD 120.00 of IMP-12 = OPBD of REC-13');

        // The old id carries the account number: the continuity record masks it like a header (UZG-63).
        $gap = self::accountSwitchedFromImport([[CamtFixtureBuilder::IBAN . '-12', '12', '100.00', '19.00']]);
        $this->assertNull(self::ingest($gap, self::reconcileStatement($gap, '13', '120.00'))['refusal']);
        $this->assertSame([[
            'check' => 'continuity', 'stmt' => 'REC-13', 'status' => 'mismatch', 'ref' => self::currency($gap),
            'expected' => 11900, 'actual' => 12000, 'detail' => 'from_stmt=' . StatementRegister::MASK . '-12',
        ]], self::registry()->continuity($gap));
    }

    /**
     * P12: ze starej tabeli wchodzi wyłącznie wyciąg o najwyższym numerze niższym niż pierwszy
     * zarejestrowany; starsze i nakładające się (ten sam numer po zmianie trybu) zostają poza łańcuchem.
     */
    public function test_p12_only_the_direct_predecessor_from_the_import_table_joins_the_chain(): void
    {
        $account = self::accountSwitchedFromImport([
            ['IMP-10', '10', '100.00', '10.00'],
            ['IMP-11', '11', '110.00', '20.00'],
            ['IMP-12', '12', '130.00', '5.00'],
        ]);
        // 12 registered again in reconcile mode, with other content than the imported one, then 13.
        $this->assertNull(self::ingest($account, self::reconcileStatement($account, '12', '130.00'))['refusal']);
        $this->assertNull(self::ingest($account, self::reconcileStatement($account, '13', '130.00'))['refusal']);

        $this->assertSame(['ok'], array_column(self::registry()->continuity($account), 'status'), 'IMP-11 (130.00) → REC-12 → REC-13');
    }

    /** UZG-63 dla 2C: numer rachunku z pliku (także wpisany w identyfikator wyciągu) nie trafia do tabel modułu ani do logu debug. */
    public function test_uzg63_no_account_number_from_the_file_in_any_module_table_or_the_debug_log(): void
    {
        global $db, $user;
        $iban = CamtFixtureBuilder::fictionalIban();
        $account = LedgerFixture::reconcileAccount($db, $user, $iban);
        $currency = self::currency($account);
        $spaced = trim(chunk_split($iban, 4, ' '));
        $content = (new CamtFixtureBuilder())->messageId('MSG-' . $iban)
            ->statement(self::statement($currency, ['iban' => $iban, 'id' => $iban . '-01']))
            ->toXml();
        $notification = (new CamtFixtureBuilder('camt.054'))->messageId('NTF-' . $iban)->statement([
            'id' => 'N ' . $spaced, 'iban' => $iban, 'currency' => $currency,
            'entries' => [['amount' => '120.00', 'cd' => 'CRDT', 'ref' => 'B-1', 'bookingDate' => '2026-01-05']],
        ])->toXml();

        $log = LedgerFixture::debugLog(function () use ($account, $content, $notification, &$results) {
            $results = [self::ingest($account, $content), self::ingest($account, $notification), self::registry()->rebuild($account), self::registry()->continuity($account)];
        });

        $this->assertNull($results[0]['refusal']);
        $this->assertNull($results[1]['refusal']);
        $this->assertStringContainsString(EvidenceRegistry::HEADER_TABLE, $log, 'the debug log captured the queries');
        $dump = '';
        foreach (array_merge(self::REGISTER_TABLES, self::OTHER_MODULE_TABLES) as $table) {
            $dump .= json_encode(self::rows($table, '1 = 1', '1'));
        }
        foreach (['tables' => $dump, 'debug log' => $log, 'results' => json_encode($results)] as $where => $text) {
            $this->assertStringNotContainsString(substr($iban, 4), CamtFixtureBuilder::compact($text), $where);
        }
        $this->assertSame(StatementRegister::MASK . '-01', self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account)[0]['statement_id']);
    }

    /** 2C-6: tabele finansowe Dolibarra i tabele modułu trybu `import` bez zmian. */
    public function test_2c6_financial_tables_and_import_tables_are_unchanged(): void
    {
        global $db;
        $account = self::account();
        $currency = self::currency($account);
        $before = FinancialSnapshot::capture($db);
        $moduleBefore = FinancialSnapshot::tableChecksums($db, self::OTHER_MODULE_TABLES);

        self::ingest($account, self::month($currency, ['id' => 'STMT-2C6']));
        self::ingest($account, self::month($currency, ['id' => 'STMT-2C6', 'opening' => '1.00'], 'MSG-2C6-OTHER'));
        self::registry()->rebuild($account);
        self::registry()->continuity($account);

        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
        $this->assertSame($moduleBefore, FinancialSnapshot::tableChecksums($db, self::OTHER_MODULE_TABLES));
    }

    /**
     * Dokument powtórny (DUPL, numer 999) wczytany przed oryginałem: nagłówek przejmuje wartości
     * oryginału, gdy ten dojdzie; dopóki jest tylko kopia, wyciąg nie jest ogniwem łańcucha.
     */
    public function test_reprint_loaded_first_gives_way_to_the_original_and_stays_out_of_the_chain(): void
    {
        $account = self::account();
        $currency = self::currency($account);
        $january = self::month($currency, ['id' => 'JAN', 'seq' => '1', 'entries' => []], 'MSG-RP-JAN');
        $february = ['id' => 'FEB', 'seq' => '2', 'from' => '2026-02-01', 'to' => '2026-02-28', 'entries' => []];
        $reprint = self::month($currency, ['id' => 'FEB-DUPL', 'seq' => '999', 'copyDuplicate' => 'DUPL'] + $february, 'MSG-RP-DUPL');
        self::ingest($account, $january);
        self::ingest($account, $reprint);

        $this->assertSame(['skipped'], array_column(self::registry()->continuity($account), 'status'), 'only the copy: no chain link');

        $result = self::ingest($account, self::month($currency, $february, 'MSG-RP-FEB'));

        $this->assertSame([StatementFingerprint::DUPLICATE], array_column($result['statements'], 'classification'));
        $headers = self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account);
        $this->assertSame(['JAN', 'FEB'], array_column($headers, 'statement_id'));
        $this->assertSame([null, null], array_column($headers, 'copy_duplicate'));
        $this->assertSame(['ok'], array_column(self::registry()->continuity($account), 'status'));
        // The rebuild applies the same preference.
        $withoutRowid = static fn(array $rows): array => array_map(static fn(array $row): array => array_diff_key($row, ['rowid' => true]), $rows);
        $this->assertNull(self::registry()->rebuild($account));
        $this->assertSame($withoutRowid($headers), $withoutRowid(self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account)));
    }

    /** Nagłówki liczone innym przepisem odcisku: wczytanie i konflikty czekają na przebudowę. */
    public function test_headers_of_an_older_fingerprint_recipe_require_a_rebuild(): void
    {
        global $db;
        $account = self::account();
        $content = self::month(self::currency($account), ['id' => 'STMT-RECIPE-' . $account]);
        self::ingest($account, $content);
        $this->assertTrue((bool) $db->query('UPDATE ' . MAIN_DB_PREFIX . EvidenceRegistry::HEADER_TABLE
            . " SET fingerprint_recipe = 'statement-fingerprint-0' WHERE fk_account = " . $account));

        $this->assertSame(EvidenceRegistry::REFUSED_REBUILD_NEEDED, self::ingest($account, $content)['refusal']);
        $this->assertSame(EvidenceRegistry::REFUSED_REBUILD_NEEDED, self::registry()->conflicts($account));

        $this->assertNull(self::registry()->rebuild($account));
        $this->assertSame([StatementFingerprint::RECIPE], array_column(self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account), 'fingerprint_recipe'));
        $this->assertNull(self::ingest($account, $content)['refusal']);
    }

    /** Wywołanie wewnątrz otwartej transakcji nie mogłoby wycofać swoich wierszy: odmowa, nic nie zapisane. */
    public function test_a_load_inside_an_open_transaction_is_refused(): void
    {
        global $db;
        $account = self::account();
        $content = self::month(self::currency($account), ['id' => 'STMT-TX-' . $account]);
        $before = self::registerState();
        $db->begin();
        try {
            $this->assertSame(EvidenceRegistry::REFUSED_INSIDE_TRANSACTION, self::ingest($account, $content)['refusal']);
            $this->assertSame(EvidenceRegistry::REFUSED_INSIDE_TRANSACTION, self::registry()->rebuild($account));
        } finally {
            $db->rollback();
        }
        $this->assertSame($before, self::registerState());
    }

    /** Odmowy: nic nie jest zapisane, ani wiersz, ani plik. */
    public function test_refusals_write_neither_rows_nor_files(): void
    {
        global $db, $user;
        $import = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $import, AccountModePolicy::MODE_IMPORT);
        $foreign = HarnessFixtures::createForeignBankAccount($db, $user);
        $account = self::account();
        $currency = self::currency($account);
        $own = self::month($currency, ['id' => 'STMT-REFUSE-' . $account]);
        $before = self::registerState();

        $cases = [
            'import mode'       => [$import, $own, EvidenceRegistry::CHANNEL_UPLOAD, DolibarrLedger::REFUSED_NOT_RECONCILE_MODE],
            'other entity'      => [$foreign, $own, EvidenceRegistry::CHANNEL_UPLOAD, AccountModeStore::ACCOUNT_UNAVAILABLE],
            'other account'     => [$account, self::month($currency, ['iban' => CamtFixtureBuilder::OTHER_IBAN]), EvidenceRegistry::CHANNEL_UPLOAD, EvidenceRegistry::REFUSED_NO_STATEMENT_OF_ACCOUNT],
            'other currency'    => [$account, self::month($currency === 'EUR' ? 'CHF' : 'EUR'), EvidenceRegistry::CHANNEL_UPLOAD, EvidenceRegistry::REFUSED_NO_STATEMENT_OF_ACCOUNT],
            'not camt'          => [$account, (string) file_get_contents(HarnessFixtures::fixturePath(HarnessFixtures::BROKEN_FILE)), EvidenceRegistry::CHANNEL_UPLOAD, EvidenceRegistry::REFUSED_FILE_UNREADABLE],
            'id too long'       => [$account, self::month($currency, ['id' => str_repeat('L', 36)]), EvidenceRegistry::CHANNEL_UPLOAD, StatementRegister::REFUSED_FIELD_TOO_LONG],
            'unknown channel'   => [$account, $own, 'carrier-pigeon', EvidenceRegistry::REFUSED_UNKNOWN_CHANNEL],
        ];
        foreach ($cases as $case => [$id, $content, $channel, $refusal]) {
            $this->assertSame($refusal, self::registry()->ingest($id, $content, $channel, $user)['refusal'], $case);
        }
        $this->assertSame($before, self::registerState());
        foreach (['continuity', 'conflicts', 'rebuild'] as $read) {
            $this->assertSame(DolibarrLedger::REFUSED_NOT_RECONCILE_MODE, self::registry()->$read($import), $read);
        }
    }

    /** Archiwum nie jest do pobrania przez document.php dla użytkownika bez uprawnień administratora. */
    public function test_archive_is_not_served_by_document_php_to_a_non_admin_user(): void
    {
        global $db, $user;
        $account = self::account();
        $marker = 'MSG-2C-PRIVATE-' . bin2hex(random_bytes(4));
        $content = self::month(self::currency($account), [], $marker);
        $this->assertNull(self::ingest($account, $content)['refusal']);
        [, $login, $password] = HarnessFixtures::createNonAdminUser($db, $user);

        $page = HttpSession::loginAs($login, $password)->get('/document.php?modulepart=bankimport&file=' . rawurlencode('evidence/' . hash('sha256', $content)));

        $this->assertTrue(SetupPage::isAccessForbidden($page), 'refused by the access check, not by chance');
        $this->assertStringNotContainsString($marker, $page);

        // Administratorowi Dolibarr wydaje pliki każdego modułu.
        $this->assertStringContainsString($marker, HttpSession::loginAsHarnessAdmin()->get('/document.php?modulepart=bankimport&file=' . rawurlencode('evidence/' . hash('sha256', $content))));
    }
}
