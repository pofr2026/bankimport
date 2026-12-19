<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/CanonicalStatement.php';
require_once __DIR__ . '/LedgerLine.php';
require_once __DIR__ . '/PriorAssignment.php';
require_once __DIR__ . '/MatchRules.php';

/**
 * Wejście ReconcileEngine::match() (docs/specs/tryb-uzgadniaj.md §12.6). Wszystko, co
 * silnik wie o świecie: nie czyta bazy, zegara ani konfiguracji.
 *
 * @property-read int    $entity          podmiot, dla którego wczytano dowód
 * @property-read int    $accountId       rachunek Dolibarra; jego tekst jest kluczem rachunku w EntryIdentity
 * @property-read string $accountCurrency
 * @property-read list<CanonicalStatement> $statements wyciągi camt.053 po CamtDetailLinker, tylko nieblokowane
 * @property-read list<LedgerLine>         $ledgerLines
 * @property-read list<PriorAssignment>    $assignments obowiązujące decyzje
 * @property-read MatchRules $rules
 * @property-read ?int   $ledgerBalanceMinor saldo Dolibarra na `rules.periodTo`; null wyłącza mostek
 */
final class MatchInput
{
    use ImmutableProperties;

    /** Kody wyjątku konstruktora (bez numeru rachunku). */
    public const MIXED_ACCOUNTS = 'mixed_accounts';
    public const DUPLICATE_LEDGER_LINE_ID = 'duplicate_ledger_line_id';

    private int $entity;
    private int $accountId;
    private string $accountCurrency;
    /** @var list<CanonicalStatement> */
    private array $statements;
    /** @var list<LedgerLine> */
    private array $ledgerLines;
    /** @var list<PriorAssignment> */
    private array $assignments;
    private MatchRules $rules;
    private ?int $ledgerBalanceMinor;

    /**
     * @param list<CanonicalStatement> $statements
     * @param list<LedgerLine>         $ledgerLines
     * @param list<PriorAssignment>    $assignments
     * @throws \InvalidArgumentException gdy identyfikator linii się powtarza albo wyciągi należą do różnych rachunków
     */
    public function __construct(
        int $entity,
        int $accountId,
        string $accountCurrency,
        array $statements,
        array $ledgerLines,
        array $assignments,
        MatchRules $rules,
        ?int $ledgerBalanceMinor = null
    ) {
        // Zgodność pliku z rachunkiem Dolibarra sprawdza klej (`account_match`); tu druga zapora:
        // jedno przeliczenie nie może mieszać wyciągów dwóch rachunków. Porównanie tylko w pamięci,
        // a kod błędu nie zawiera numeru rachunku.
        $statements = array_values($statements);
        foreach ($statements as $statement) {
            if (!$statement->sameAccountAs($statements[0])) {
                throw new \InvalidArgumentException(self::MIXED_ACCOUNTS);
            }
        }
        $seen = [];
        foreach ($ledgerLines as $line) {
            if (isset($seen[$line->id])) {
                throw new \InvalidArgumentException(self::DUPLICATE_LEDGER_LINE_ID);
            }
            $seen[$line->id] = true;
        }
        $this->entity = $entity;
        $this->accountId = $accountId;
        $this->accountCurrency = $accountCurrency;
        $this->statements = $statements;
        $this->ledgerLines = array_values($ledgerLines);
        $this->assignments = array_values($assignments);
        $this->rules = $rules;
        $this->ledgerBalanceMinor = $ledgerBalanceMinor;
    }
}
