<?php

namespace BankImport\Tests\Integration;

use BankImport\EbicsInbox;
use BankImport\EvidenceRegistry;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\ContainerPolicy;
use BankImport\Reconcile\PackageCheck;
use BankImport\Reconcile\StatementFingerprint;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\EbicsSpool;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\InstanceSnapshot;
use BankImport\Tests\Support\Integration\LedgerFixture;
use PHPUnit\Framework\TestCase;

/**
 * D6-3 on the disposable Dolibarr (docs/specs/odbior-ebics.md §7, §21; EB-09…EB-16, EB-20, EB-22,
 * EB-23): packages handed over into `incoming/` are checked, registered for the reconcile-mode
 * accounts of the EBICS user, kept as module state, and reprocessed from the local copy. Every
 * account, number, file and amount is fictitious.
 */
final class EbicsInboxTest extends TestCase
{
    private static function inbox(): EbicsInbox
    {
        global $db;
        return new EbicsInbox($db);
    }

    /** A reconcile-mode account with its own fictitious IBAN (unique per run) and currency. */
    private static function account(string $mode = AccountModePolicy::MODE_RECONCILE, ?string $currency = null): array
    {
        global $db, $user;
        $iban = CamtFixtureBuilder::fictionalIban();
        $id = LedgerFixture::account($db, $user, $iban);
        if ($currency !== null && !$db->query('UPDATE ' . MAIN_DB_PREFIX . "bank_account SET currency_code = '" . $db->escape($currency) . "' WHERE rowid = " . $id)) {
            throw new \RuntimeException($db->lasterror());
        }
        AccountModeFixture::set($db, $id, $mode);
        return [$id, $iban, $currency ?? LedgerFixture::currency($db, $id)];
    }

    /** One camt.053 file with one statement of $iban; ids unique per run. */
    private static function file(string $iban, string $currency, array $overrides = []): string
    {
        $statement = $overrides + [
            'id' => 'STMT-D63-' . bin2hex(random_bytes(4)), 'seq' => '7', 'iban' => $iban, 'currency' => $currency,
            'from' => '2026-04-01', 'to' => '2026-04-30', 'opening' => '800.00',
            'entries' => [['amount' => '25.00', 'cd' => 'CRDT', 'ref' => 'D63-' . bin2hex(random_bytes(4)), 'bookingDate' => '2026-04-03']],
        ];
        return (new CamtFixtureBuilder())->messageId('MSG-D63-' . bin2hex(random_bytes(4)))->statement($statement)->toXml();
    }

    /** @return array<string, string>|null the package row */
    private static function package(string $sha): ?array
    {
        $rows = self::rows(EbicsInbox::PACKAGE_TABLE, "sha256 = '" . $sha . "'");
        return $rows[0] ?? null;
    }

    /** @return list<array<string, string>> */
    private static function entries(string $sha): array
    {
        $package = self::package($sha);
        return $package === null ? [] : self::rows(EbicsInbox::ENTRY_TABLE, 'fk_package = ' . (int) $package['rowid'], 'entry_index');
    }

    /** @return list<array<string, string|null>> */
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

    private static function processNew(): array
    {
        global $user;
        return self::inbox()->processNew($user);
    }

    /** EB-09, EB-22: two accounts, two currencies, two files; each registered for its account; nothing outside the module changes. */
    public function test_d63_1_d63_6_complete_package_registers_every_file_for_its_accounts(): void
    {
        global $db;
        [$chf, $chfIban, $chfCurrency] = self::account();
        [$eur, $eurIban] = self::account(AccountModePolicy::MODE_RECONCILE, 'EUR');
        $spool = new EbicsSpool();
        $chfFile = self::file($chfIban, $chfCurrency);
        $eurFile = self::file($eurIban, 'EUR');
        $sha = $spool->put(['chf.xml' => $chfFile, 'eur.xml' => $eurFile]);
        $incoming = EbicsSpool::listing($spool->incoming);
        $before = InstanceSnapshot::capture($db);

        $spool->with([$chf, $eur], function () use ($sha, &$result, &$notForImport): void {
            $result = self::processNew();
            $notForImport = self::inbox()->entryForImport($sha, 0);
        });
        $this->assertSame(EbicsInbox::REFUSED_NOT_FOR_IMPORT, $notForImport, 'a reconcile-mode file is not offered for the ordinary import');

        $this->assertNull($result['refusal']);
        $this->assertSame([['sha256' => $sha, 'state' => PackageCheck::STATE_COMPLETE, 'reason' => null]], $result['processed']);
        $package = self::package($sha);
        $this->assertSame([PackageCheck::STATE_COMPLETE, null, null], [$package['state'], $package['reason'], $package['date_claim']]);
        $entries = self::entries($sha);
        $this->assertCount(2, $entries);
        foreach ([[$chfFile, $chf], [$eurFile, $eur]] as $i => [$content, $account]) {
            $this->assertSame([hash('sha256', $content), PackageCheck::OUTCOME_OK, '0', '1'], [$entries[$i]['sha256'], $entries[$i]['outcome'], $entries[$i]['manual_import'], $entries[$i]['statement_count']]);
            $evidence = self::rows(EvidenceRegistry::EVIDENCE_TABLE, 'rowid = ' . (int) $entries[$i]['fk_evidence']);
            $this->assertSame([hash('sha256', $content), EvidenceRegistry::CHANNEL_EBICS], [$evidence[0]['sha256'], $evidence[0]['channel']]);
            $this->assertCount(1, self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $account . ' AND fk_evidence = ' . (int) $entries[$i]['fk_evidence']));
            $this->assertSame($content, file_get_contents(self::archive() . '/' . hash('sha256', $content)), 'file archived byte for byte');
        }
        $this->assertSame($incoming, EbicsSpool::listing($spool->incoming), 'incoming/ is never changed by the module');
        $this->assertSame([], $before->changesOutsideTheModule(InstanceSnapshot::capture($db)), 'EB-22: only module tables and directory');
    }

    /** EB-09, D63-b: one bad file — no file of the package is registered. */
    public function test_d63_1_one_bad_file_registers_nothing(): void
    {
        [$account, $iban, $currency] = self::account();
        $spool = new EbicsSpool();
        $good = self::file($iban, $currency);
        $sha = $spool->put(['a.xml' => $good, 'b.xml' => self::file($iban, $currency, ['closing' => '1.00'])]);

        $spool->with([$account], function (): void {
            self::processNew();
        });

        $package = self::package($sha);
        $this->assertSame([PackageCheck::STATE_INCOMPLETE, PackageCheck::STATEMENT_CHECKS_BLOCKING, '1'], [$package['state'], $package['reason'], $package['reason_entry']]);
        $this->assertSame([null, null], array_column(self::entries($sha), 'fk_evidence'));
        $this->assertSame([], self::rows(EvidenceRegistry::EVIDENCE_TABLE, "sha256 = '" . hash('sha256', $good) . "'"));
        $this->assertSame([], self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $account));
    }

    /** EB-11: unassigned account and wrong currency — incomplete with reason; no IBAN in tables or debug log. */
    public function test_d63_2_unknown_account_and_currency_mismatch_without_account_numbers(): void
    {
        [$account, $iban] = self::account();
        $stranger = CamtFixtureBuilder::fictionalIban();
        $spool = new EbicsSpool();
        $unknown = $spool->put(['x.xml' => self::file($stranger, 'CHF')]);
        $currency = $spool->put(['y.xml' => self::file($iban, 'USD')]);

        $log = LedgerFixture::debugLog(function () use ($spool, $account): void {
            $spool->with([$account], function (): void {
                self::processNew();
            });
        });

        $this->assertSame([PackageCheck::STATE_INCOMPLETE, PackageCheck::ACCOUNT_UNKNOWN, '0'], array_values(array_intersect_key(self::package($unknown), array_flip(['state', 'reason', 'reason_entry']))));
        $this->assertSame([PackageCheck::STATE_INCOMPLETE, PackageCheck::CURRENCY_MISMATCH], [self::package($currency)['state'], self::package($currency)['reason']]);
        $stored = json_encode([self::rows(EbicsInbox::PACKAGE_TABLE, '1 = 1'), self::rows(EbicsInbox::ENTRY_TABLE, '1 = 1')]);
        foreach ([$stranger, $iban] as $number) {
            foreach ([$number, CamtFixtureBuilder::compact($number), substr($number, 4)] as $form) {
                $this->assertStringNotContainsString($form, $stored, 'tables');
                $this->assertStringNotContainsString($form, $log, 'debug log');
            }
        }
    }

    /** EB-12: parse_failed stays and is reprocessed from the local copy; an incomplete package becomes complete once its account is assigned. */
    public function test_d63_3_reprocess_uses_the_local_copy_only(): void
    {
        global $user;
        [$account, $iban, $currency] = self::account();
        [$later, $laterIban, $laterCurrency] = self::account();
        $spool = new EbicsSpool();
        $broken = $spool->put(['broken.xml' => '<?xml version="1.0"?><Document><Nothing/><!-- ' . bin2hex(random_bytes(6)) . ' --></Document>']);
        $waiting = $spool->put(['later.xml' => self::file($laterIban, $laterCurrency)]);

        $spool->with([$account], function () use ($user, $broken, $waiting, &$again, &$notYet): void {
            self::processNew();
            $again = self::inbox()->reprocess($broken, $user);
            $notYet = self::inbox()->reprocess($waiting, $user);
        });
        $this->assertSame(PackageCheck::STATE_PARSE_FAILED, self::package($broken)['state']);
        $this->assertSame(['sha256' => $broken, 'state' => PackageCheck::STATE_PARSE_FAILED, 'reason' => PackageCheck::PARSE_FAILED], $again);
        $this->assertSame(PackageCheck::STATE_INCOMPLETE, $notYet['state']);

        $spool->with([$account, $later], function () use ($user, $waiting, &$done, &$twice): void {
            $done = self::inbox()->reprocess($waiting, $user);
            $twice = self::inbox()->reprocess($waiting, $user);
        });
        $this->assertSame(PackageCheck::STATE_COMPLETE, $done['state']);
        $this->assertSame(EbicsInbox::REFUSED_NOT_REPROCESSABLE, $twice, 'a complete package is final');
        $this->assertCount(1, self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $later));
        $this->assertSame([], $spool->requestFiles(), 'no request: the bank is never asked');
    }

    /**
     * EB-16: a gap between a statement loaded from a file and one from a package is visible. Continuity is
     * the balance chain (CLBD of one statement = OPBD of the next, StatementContinuity, 0.0.17): a missing
     * statement shows as a break; sequence numbers only order the chain.
     */
    public function test_d63_4_continuity_gap_between_upload_and_package_is_visible(): void
    {
        global $user;
        [$account, $iban, $currency] = self::account();
        $first = self::file($iban, $currency, ['seq' => '1', 'from' => '2026-04-01', 'to' => '2026-04-01', 'opening' => '100.00',
            'entries' => [['amount' => '10.00', 'cd' => 'CRDT', 'ref' => 'GAP-1-' . $account, 'bookingDate' => '2026-04-01']]]);
        $this->assertNull((new EvidenceRegistry($GLOBALS['db']))->ingest($account, $first, EvidenceRegistry::CHANNEL_UPLOAD, $user)['refusal']);
        $spool = new EbicsSpool();
        $spool->put(['third.xml' => self::file($iban, $currency, ['seq' => '3', 'from' => '2026-04-03', 'to' => '2026-04-03', 'opening' => '150.00',
            'entries' => [['amount' => '5.00', 'cd' => 'CRDT', 'ref' => 'GAP-3-' . $account, 'bookingDate' => '2026-04-03']]])]);

        $spool->with([$account], function (): void {
            self::processNew();
        });

        $continuity = (new EvidenceRegistry($GLOBALS['db']))->continuity($account);
        $this->assertIsArray($continuity);
        $this->assertContains('mismatch', array_column($continuity, 'status'), 'statement 2 missing: closing 110 of 1 ≠ opening 150 of 3');
        $this->assertSame([], (new EvidenceRegistry($GLOBALS['db']))->conflicts($account));
    }

    /** EB-20 (harness part): incoming/ read-only, the receiver's archive unreadable — the module needs neither write nor archive. */
    public function test_d63_5_works_with_a_read_only_incoming_and_without_the_receiver_archive(): void
    {
        [$account, $iban, $currency] = self::account();
        $spool = new EbicsSpool();
        $sha = $spool->put(['ro.xml' => self::file($iban, $currency)]);
        $archive = $spool->root . '/archive';
        mkdir($archive, 0700);
        file_put_contents($archive . '/' . $sha . '.zip', (string) file_get_contents($spool->incoming . '/' . $sha . '.zip'));
        chmod($archive, 0000);
        chmod($spool->incoming . '/' . $sha . '.zip', 0444);
        chmod($spool->incoming, 0555);
        $listing = EbicsSpool::listing($spool->incoming);
        try {
            $this->assertFalse(is_writable($spool->incoming), 'precondition: incoming/ is read-only for the web server user');
            $this->assertFalse(is_readable($archive), 'precondition: the receiver archive is unreadable');
            $spool->with([$account], function (): void {
                self::processNew();
            });
            $this->assertSame(PackageCheck::STATE_COMPLETE, self::package($sha)['state']);
            $this->assertSame($listing, EbicsSpool::listing($spool->incoming));
        } finally {
            chmod($spool->incoming, 0775);
            chmod($archive, 0700);
        }
    }

    /** EB-23: import-mode account — nothing registered, no line written; the file is offered for the ordinary import. */
    public function test_d63_7_import_mode_account_gets_the_file_for_manual_import_only(): void
    {
        global $db;
        [$account, $iban, $currency] = self::account(AccountModePolicy::MODE_IMPORT);
        $spool = new EbicsSpool();
        $file = self::file($iban, $currency);
        $sha = $spool->put(['import.xml' => $file]);
        $financial = FinancialSnapshot::capture($db);

        $spool->with([$account], function () use ($sha, &$offered, &$notOffered): void {
            self::processNew();
            $offered = self::inbox()->entryForImport($sha, 0);
            $notOffered = self::inbox()->entryForImport($sha, 1);
        });

        $this->assertSame(PackageCheck::STATE_COMPLETE, self::package($sha)['state']);
        $entry = self::entries($sha)[0];
        $this->assertSame(['1', null], [$entry['manual_import'], $entry['fk_evidence']]);
        $this->assertSame([], self::rows(EvidenceRegistry::EVIDENCE_TABLE, "sha256 = '" . hash('sha256', $file) . "'"));
        $this->assertSame([], $financial->diff(FinancialSnapshot::capture($db)), 'no automatic writePlan() (§9)');
        $this->assertSame(['content' => $file, 'sha256' => hash('sha256', $file)], $offered);
        $this->assertSame(EbicsInbox::REFUSED_NOT_FOR_IMPORT, $notOffered);
    }

    /** EB-10 through the glue: every malicious container is rejected whole, without entries, nothing written. */
    public function test_d63_10_malicious_containers_are_rejected_whole(): void
    {
        [$account, $iban, $currency] = self::account();
        $spool = new EbicsSpool();
        $file = self::file($iban, $currency);
        $cases = [
            ContainerPolicy::UNSAFE_NAME             => $spool->put(['../evil.xml' => $file]),
            ContainerPolicy::TOO_MANY_ENTRIES        => $spool->put(['a.xml' => $file, 'b.xml' => $file . ' ', 'c.xml' => $file . '  ']),
            ContainerPolicy::COMPRESSION_RATIO       => $spool->put(['bomb.xml' => $file . str_repeat(' ', 2000000)]),
            ContainerPolicy::NOT_XML                 => $spool->put(['readme.txt' => 'text ' . bin2hex(random_bytes(6))]),
            EbicsInbox::REJECTED_HASH_MISMATCH       => $spool->handOver($spool->zip(['h.xml' => $file]), hash('sha256', 'not-its-content-' . bin2hex(random_bytes(6)))),
            EbicsInbox::REJECTED_UNREADABLE          => $spool->handOver('not a zip ' . bin2hex(random_bytes(8))),
            EbicsInbox::REJECTED_ENTRY_ENCRYPTED     => $spool->put(['secret.xml' => $file], static function (\ZipArchive $zip): void {
                $zip->setEncryptionName('secret.xml', \ZipArchive::EM_AES_256, 'fictitious-password');
            }),
        ];
        $archive = EbicsSpool::listing(self::archive());

        $spool->with([$account], function (): void {
            self::processNew();
        }, [EbicsInbox::SETTING_MAX_ENTRIES => '2']);

        foreach ($cases as $reason => $sha) {
            $package = self::package($sha);
            $this->assertSame([EbicsInbox::STATE_REJECTED, $reason], [$package['state'], $package['reason']], $reason);
            $this->assertSame([], self::entries($sha), $reason . ': no entry rows');
        }
        $this->assertSame($archive, EbicsSpool::listing(self::archive()), 'nothing archived');
        $this->assertSame([], self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $account));
    }

    /** EB-13, EB-15 through a package: DUPL 999 becomes a second source; same period other content a conflict. */
    public function test_d63_11_reprint_and_content_conflict_through_a_package(): void
    {
        global $user;
        [$account, $iban, $currency] = self::account();
        $original = self::file($iban, $currency, ['id' => 'STMT-ORIG-' . $account, 'seq' => '4',
            'entries' => [['amount' => '25.00', 'cd' => 'CRDT', 'ref' => 'R-' . $account, 'bookingDate' => '2026-04-03']]]);
        $this->assertNull((new EvidenceRegistry($GLOBALS['db']))->ingest($account, $original, EvidenceRegistry::CHANNEL_UPLOAD, $user)['refusal']);
        $reprint = self::file($iban, $currency, ['id' => 'STMT-DUPL-' . $account, 'seq' => '999', 'copyDuplicate' => 'DUPL',
            'entries' => [['amount' => '25.00', 'cd' => 'CRDT', 'ref' => 'R-' . $account, 'bookingDate' => '2026-04-03']]]);
        $other = self::file($iban, $currency, ['id' => 'STMT-OTHER-' . $account, 'seq' => '4',
            'entries' => [['amount' => '26.00', 'cd' => 'CRDT', 'ref' => 'R-' . $account, 'bookingDate' => '2026-04-03']]]);
        $spool = new EbicsSpool();
        $spool->put(['dupl.xml' => $reprint]);
        $spool->put(['other.xml' => $other]);

        $spool->with([$account], function () use (&$result): void {
            $result = self::processNew();
        });

        $this->assertSame([PackageCheck::STATE_COMPLETE, PackageCheck::STATE_COMPLETE], array_column($result['processed'], 'state'));
        $this->assertCount(3, self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $account), 'three sources');
        $this->assertCount(2, self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account), 'reprint adds no header; conflict adds one');
        $conflicts = (new EvidenceRegistry($GLOBALS['db']))->conflicts($account);
        $this->assertCount(1, $conflicts);
        $this->assertCount(2, $conflicts[0]['headers']);
        $this->assertSame(StatementFingerprint::RECIPE, self::rows(EvidenceRegistry::HEADER_TABLE, 'fk_account = ' . $account)[0]['fingerprint_recipe']);
    }

    /** D63-12: processing twice adds nothing; a package held by a fresh run is skipped; an interrupted run is finished. */
    public function test_d63_12_idempotent_claimed_and_interrupted(): void
    {
        global $db, $user, $conf;
        [$account, $iban, $currency] = self::account();
        $spool = new EbicsSpool();
        $done = $spool->put(['done.xml' => self::file($iban, $currency)]);
        // An interrupted run that had already registered its file, but stored no entry rows (G2D63-8b).
        $partialFile = self::file($iban, $currency, ['from' => '2026-07-01', 'to' => '2026-07-31']);
        $partial = $spool->put(['partial.xml' => $partialFile]);
        $this->assertNull((new EvidenceRegistry($db))->ingest($account, $partialFile, EvidenceRegistry::CHANNEL_EBICS, $user)['refusal']);
        $held = $spool->put(['held.xml' => self::file($iban, $currency, ['from' => '2026-05-01', 'to' => '2026-05-31'])]);
        $old = $spool->put(['old.xml' => self::file($iban, $currency, ['from' => '2026-06-01', 'to' => '2026-06-30'])]);
        foreach ([[$held, 'NOW()'], [$old, "'2000-01-01 00:00:00'"], [$partial, "'2000-01-01 00:00:00'"]] as [$sha, $claim]) {
            $this->assertNotFalse($db->query('INSERT INTO ' . MAIN_DB_PREFIX . EbicsInbox::PACKAGE_TABLE
                . ' (entity, sha256, filesize, state, date_claim, date_creation, fk_user_creat) VALUES (' . (int) $conf->entity . ", '" . $sha . "', 1, '"
                . EbicsInbox::STATE_PROCESSING . "', " . $claim . ', NOW(), ' . (int) $user->id . ')'), (string) $db->lasterror());
        }

        $spool->with([$account], function () use ($user, $held, $old, $partial, &$first, &$second, &$busy, &$finished, &$completed): void {
            $first = self::processNew();
            $second = self::processNew();
            $busy = self::inbox()->reprocess($held, $user);
            $finished = self::inbox()->reprocess($old, $user);
            $completed = self::inbox()->reprocess($partial, $user);
        });

        $this->assertSame([$done], array_column($first['processed'], 'sha256'), 'rows already there are not new');
        $this->assertSame([], $second['processed']);
        $this->assertSame(EbicsInbox::REFUSED_BUSY, $busy);
        $this->assertSame(EbicsInbox::STATE_PROCESSING, self::package($held)['state']);
        $this->assertSame(PackageCheck::STATE_COMPLETE, $finished['state']);
        $this->assertSame(PackageCheck::STATE_COMPLETE, $completed['state'], 'the interrupted run is finished');
        $entry = self::entries($partial)[0];
        $evidence = self::rows(EvidenceRegistry::EVIDENCE_TABLE, "sha256 = '" . hash('sha256', $partialFile) . "'");
        $this->assertSame([$evidence[0]['rowid']], [$entry['fk_evidence']], 'linked to the evidence registered before the interruption');
        $this->assertCount(3, self::rows(EvidenceRegistry::SOURCE_TABLE, 'fk_account = ' . $account), 'no source registered twice');
        $packages = self::inbox();
        $spool->with([$account], function () use ($packages, $held, &$listed): void {
            $listed = $packages->packages();
        });
        $this->assertFalse(array_values(array_filter($listed, static fn(array $p): bool => $p['sha256'] === $held))[0]['stale']);
    }

    /** EB-24 (class part): "Fetch" writes one request file with entity, user and time — and nothing else. */
    public function test_d63_8_fetch_writes_only_a_request_file(): void
    {
        global $db, $user, $conf;
        $spool = new EbicsSpool();
        $before = InstanceSnapshot::capture($db);

        $spool->with([], function () use ($user, &$refusal, &$pending): void {
            $refusal = self::inbox()->requestFetch($user);
            $pending = self::inbox()->pendingRequests();
        });

        $this->assertNull($refusal);
        $requests = $spool->requestFiles();
        $this->assertCount(1, $requests);
        $request = array_values($requests)[0];
        $this->assertSame([(int) $conf->entity, (int) $user->id], [$request['entity'], $request['user']]);
        $this->assertArrayHasKey('requested_at', $request);
        $this->assertMatchesRegularExpression('/\A\d{8}T\d{6}-[0-9a-f]{12}\.json\z/', array_keys($requests)[0]);
        $this->assertSame(['count' => 1, 'oldestHours' => 0, 'warn' => false], $pending);
        $after = InstanceSnapshot::capture($db);
        $this->assertSame([], $before->changesOutsideTheModule($after));
        $this->assertSame([], $before->changesInsideTheModule($after), 'no table written');

        chmod($spool->requests, 0555);
        try {
            $spool->with([], function () use ($user, &$refused): void {
                $refused = self::inbox()->requestFetch($user);
            });
        } finally {
            chmod($spool->requests, 0775);
        }
        $this->assertSame(EbicsInbox::REFUSED_REQUESTS_UNWRITABLE, $refused);
        $this->assertCount(1, $spool->requestFiles());
    }

    /** D63-13: the receiver's journal is read, ack_uncertain of a package kept. */
    public function test_d63_13_journal_of_the_receiver_is_read(): void
    {
        $spool = new EbicsSpool();
        $sha = str_repeat('c', 64);
        file_put_contents($spool->journal, json_encode(['time' => '2026-04-02T06:00:00+02:00', 'run' => 'r', 'event' => 'ack_uncertain', 'sha256' => $sha]) . "\n"
            . json_encode(['time' => '2026-04-02T06:00:01+02:00', 'run' => 'r', 'event' => 'run_finished', 'stored' => 1, 'uncertain' => true, 'failed' => false]) . "\n");

        $spool->with([], function () use (&$journal): void {
            $journal = self::inbox()->journal();
        });

        $this->assertSame('ack_uncertain', $journal['packages'][$sha]['receipt']);
        $this->assertSame('run_finished', $journal['lastRun']['event']);
    }

    private static function archive(): string
    {
        global $db;
        return (new EvidenceRegistry($db))->archiveDirectory();
    }
}
