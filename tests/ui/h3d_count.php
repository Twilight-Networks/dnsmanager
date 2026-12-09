<?php
/**
 * Datei: tests/ui/h3d_count.php
 * Zweck: Zählung der Datenbankanweisungen je Request für den Performance-Nachweis H3d (HH01–HH03) und H3e (EH01–EH04). Nur in der
 *        isolierten Testkopie: run.sh (Modus h3d) stellt AppBootstrap::createPdo() der Testkopie so um, dass es diese
 *        Klasse verwendet, wenn sie geladen ist; geladen wird sie ausschließlich per auto_prepend_file über eine
 *        zusätzliche ini-Datei (PHP_INI_SCAN_DIR) für einzelne Mess-Requests. Ohne diese Datei läuft die Testkopie
 *        unverändert mit PDO.
 *
 * Je Anweisung (prepare, query, exec, beginTransaction, commit, rollBack): aufrufende Klasse, Einstiegsmethode der
 * History-Dienste (äußerster Rahmen) und Anweisungsart (lesend, schreibend, Sperre). Ergebnis als JSON in die Datei
 * aus der Umgebungsvariable H3D_COUNT_FILE.
 */

final class H3dCountingPDO extends PDO
{
    /** @var list<array{caller: string, entry: ?string, kind: string, sql: string}> */
    public static array $log = [];

    private const HISTORY = ['HistoryEventReadService', 'ZoneHistoryReadService', 'PublishHistoryReadService', 'ZoneSyncReadService'];

    private static function note(string $sql): void
    {
        $caller = '?';
        $entry = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $f) {
            $cls = $f['class'] ?? null;
            if ($cls === null || $cls === self::class || $cls === 'PDO') {
                continue;
            }
            if ($caller === '?') {
                $caller = $cls;
            }
            if (in_array($cls, self::HISTORY, true)) {
                $entry = $cls . '::' . $f['function'];
            }
        }
        $s = strtoupper(ltrim($sql));
        $kind = match (true) {
            str_contains($s, 'GET_LOCK') || str_contains($s, 'FOR UPDATE') || str_contains($s, 'LOCK IN SHARE MODE') => 'lock',
            (bool)preg_match('/^(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/', $s) => 'write',
            default => 'read',
        };
        self::$log[] = ['caller' => $caller, 'entry' => $entry, 'kind' => $kind, 'sql' => substr(preg_replace('/\s+/', ' ', $sql), 0, 120)];
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        self::note($query);
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        self::note($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        self::note($statement);
        return parent::exec($statement);
    }

    public function beginTransaction(): bool
    {
        self::note('BEGIN');
        return parent::beginTransaction();
    }

    public function commit(): bool
    {
        self::note('COMMIT');
        return parent::commit();
    }

    public function rollBack(): bool
    {
        self::note('ROLLBACK');
        return parent::rollBack();
    }
}

register_shutdown_function(static function (): void {
    $file = getenv('H3D_COUNT_FILE');
    if (is_string($file) && $file !== '' && preg_match('#^/tmp/dnsmgr-uig/h3d-count/[a-z0-9_-]+\.json$#D', $file) === 1) {
        @file_put_contents($file, json_encode(H3dCountingPDO::$log, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
});
