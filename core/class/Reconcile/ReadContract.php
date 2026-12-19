<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ReconcileOutcome.php';

/**
 * Kontrakt odczytu dla innych modułów (docs/specs/tryb-uzgadniaj.md §35, W1; K1 §4a, kolumna B → P):
 * pozycje banku jednego przeliczenia z faktami z pliku tylko w pamięci (opis, rachunek kontrahenta,
 * kod operacji) i liniami Dolibarra ich pary. Czysta projekcja ReconcileOutcome; prawo, rachunek
 * i zakres sprawdza fasada (Api\ReconcileReadApi). Wynik nie jest nigdzie utrwalany ani logowany.
 *
 * VERSION rośnie przy każdej zmianie niezgodnej (usunięcie pola, zmiana znaczenia albo typu);
 * nowe pole jej nie zmienia.
 *
 * `refusal` (wtedy bez pozycji): `no_right` (fasada), kody DolibarrLedger::open() i AccountModeStore
 * (`account_unavailable`, `not_reconcile_mode`, `unreadable`), kody EvidenceRegistry (np.
 * `unknown_evidence`, `archive_mismatch`, `register_rebuild_needed`) i odmowy przeliczenia
 * ReconcileService. Pozycja wyjaśniona decyzją bez linii ma, jak pozycja bez pary, puste
 * `ledgerLineIds` i `pairState` null (DH2-h).
 */
final class ReadContract
{
    public const VERSION = 1;

    /**
     * @return array{contractVersion: int, refusal: ?string, positions: list<array{
     *     bankIdentity: string, level: string, amountMinor: int, currency: string, bookingDate: string,
     *     counterpartyName: string, remittanceText: string,
     *     counterpartyAccount: ?array{iban: ?string, otherId: ?string},
     *     bankTransactionCode: ?array{domain: ?string, family: ?string, subFamily: ?string, proprietary: ?string, proprietaryIssuer: ?string},
     *     ledgerLineIds: list<int>, pairState: ?string}>}
     */
    public static function of(ReconcileOutcome $outcome): array
    {
        if ($outcome->status !== ReconcileOutcome::STATUS_COMPUTED || $outcome->positions === null || $outcome->match === null) {
            return self::envelope((string) $outcome->refusal, []);
        }
        $pairs = [];
        foreach ($outcome->match->pairs as $pair) {
            $pairs[$pair['bankIdentity']]['lines'][] = $pair['ledgerLineId'];
            $pairs[$pair['bankIdentity']]['state'] = $pairs[$pair['bankIdentity']]['state'] ?? $pair['state'];
        }

        $positions = [];
        foreach ($outcome->positions->all() as $position) {
            $identity = $position['identity'];
            $facts = $outcome->positions->facts($identity);
            $positions[] = [
                'bankIdentity'        => $identity,
                'level'               => $position['level'],
                'amountMinor'         => $position['amountMinor'],
                'currency'            => $position['currency'],
                'bookingDate'         => $position['bookingDate'],
                'counterpartyName'    => $facts['name'],
                'remittanceText'      => $facts['text'],
                'counterpartyAccount' => $facts['counterpartyAccount'] === null ? null : $facts['counterpartyAccount']->toArray(),
                'bankTransactionCode' => $facts['bankTransactionCode'] === null ? null : $facts['bankTransactionCode']->toArray(),
                'ledgerLineIds'       => $pairs[$identity]['lines'] ?? [],
                'pairState'           => $pairs[$identity]['state'] ?? null,
            ];
        }
        return self::envelope(null, $positions);
    }

    /**
     * Rachunek bez wczytanych plików: nic do pokazania, bez odmowy.
     *
     * @return array{contractVersion: int, refusal: null, positions: array{}}
     */
    public static function withoutPositions(): array
    {
        return self::envelope(null, []);
    }

    /** @return array{contractVersion: int, refusal: string, positions: array{}} */
    public static function refused(string $refusal): array
    {
        return self::envelope($refusal, []);
    }

    /**
     * @param list<array<string, mixed>> $positions
     * @return array{contractVersion: int, refusal: ?string, positions: list<array<string, mixed>>}
     */
    private static function envelope(?string $refusal, array $positions): array
    {
        return ['contractVersion' => self::VERSION, 'refusal' => $refusal, 'positions' => $positions];
    }
}
