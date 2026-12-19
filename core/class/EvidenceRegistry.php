<?php

namespace BankImport;

/**
 * Archive of bank files and register of reconcile-mode statements (docs/specs/tryb-uzgadniaj.md
 * §5, §11, §25.4 2C, §29; W-4, W-5, UZG-60, UZG-63). Krok 1: names of the tables and values the
 * schema fixes; the operations come in krok 2.
 */
final class EvidenceRegistry
{
    /** Table names without prefix. */
    public const EVIDENCE_TABLE = 'bankimport_evidence';
    public const SOURCE_TABLE = 'bankimport_stmt_source';
    public const HEADER_TABLE = 'bankimport_stmt_header';

    /** How a file arrived (`channel` column). */
    public const CHANNEL_UPLOAD = 'upload';
    public const CHANNEL_EBICS = 'ebics';
    public const CHANNELS = [self::CHANNEL_UPLOAD, self::CHANNEL_EBICS];
}
