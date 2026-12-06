<?php
/**
 * Datei: inc/app/history/ReadSnapshot.php
 * Zweck: Explizit konsistente Lesesicht der History-Lesepfade (H3b, docs/ARCHITECTURE_HISTORY.md Abschnitt 5n, E180).
 *
 * Jeder Lesevorgang läuft in genau einer Transaktion
 *   SET TRANSACTION ISOLATION LEVEL REPEATABLE READ;            -- nur für die nächste Transaktion
 *   START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT;      -- MVCC-Lesesicht ab hier
 *   … nur nicht sperrende SELECT …
 *   COMMIT
 * Damit sehen alle Anweisungen eines Lesevorgangs denselben bestätigten Stand – auch wenn die Sitzung READ COMMITTED
 * verwendet. Die Sitzungseinstellung bleibt unverändert. Nicht sperrende Lesevorgänge erzeugen keine Sperren, warten
 * auf keine Schreibtransaktion und können keinen Fehler 1020 auslösen. Schreibpfade sind nicht betroffen.
 *
 * Ist auf der Verbindung bereits eine Transaktion offen, wird LogicException geworfen (kein stilles Einhängen in eine
 * Schreibtransaktion). Der optionale Haken (nur Tests) wird nach Beginn der Lesesicht und an benannten Lesephasen
 * aufgerufen, um nebenläufige Änderungen deterministisch einzuschieben.
 */

final class ReadSnapshot
{
    private bool $active = false;

    public function __construct(private readonly PDO $pdo, private readonly ?Closure $hook = null)
    {
    }

    /**
     * @template T
     * @param Closure(ReadSnapshot): T $fn
     * @return T
     *
     * @throws LogicException bei bereits offener Transaktion oder verschachteltem Aufruf
     */
    public function run(Closure $fn): mixed
    {
        if ($this->active || $this->pdo->inTransaction() || (int)$this->pdo->query('SELECT @@in_transaction')->fetchColumn() !== 0) {
            throw new LogicException('Lesesicht erfordert eine Verbindung ohne offene Transaktion.');
        }
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->exec('START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT');
        $this->active = true;
        try {
            $this->phase('snapshot');
            $result = $fn($this);
            $this->pdo->exec('COMMIT');
            $this->active = false;

            return $result;
        } catch (Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // Verbindung unbrauchbar: ursprünglichen Fehler weitergeben
            }
            $this->active = false;
            throw $e;
        }
    }

    /** Benannte Lesephase (Haken für deterministische Nebenläufigkeitstests) */
    public function phase(string $name): void
    {
        if ($this->hook !== null) {
            ($this->hook)($name);
        }
    }

    /** Läuft gerade eine Lesesicht? */
    public function isActive(): bool
    {
        return $this->active;
    }

    /** Gehört diese Lesesicht zur angegebenen Verbindung? */
    public function usesConnection(PDO $pdo): bool
    {
        return $this->pdo === $pdo;
    }

    /**
     * Interner Vertrag der Ereignisquellen (HistoryEventSource::fetchEvents, Review PR #114, B3): Eine Quelle liest nur
     * innerhalb dieser aktiven Lesesicht und nur über dieselbe Verbindung. Zusätzlich muss die Datenbank für diese
     * Verbindung eine offene Transaktion melden (keine Lesesicht ohne Transaktion, kein Lesen außerhalb).
     *
     * @throws LogicException ohne aktive Lesesicht, bei fremder Verbindung oder ohne offene Datenbanktransaktion
     */
    public function assertActiveOn(PDO $pdo): void
    {
        if (!$this->active || $this->pdo !== $pdo || (int)$pdo->query('SELECT @@in_transaction')->fetchColumn() !== 1) {
            throw new LogicException('Ereignisquelle erfordert die aktive Lesesicht derselben Verbindung.');
        }
    }
}
