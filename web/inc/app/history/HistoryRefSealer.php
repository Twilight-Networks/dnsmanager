<?php
/**
 * Datei: inc/app/history/HistoryRefSealer.php
 * Zweck: Undurchsichtige, sitzungsgebundene Referenzen und Cursor der History-Lesepfade (H3b, R1, E186).
 *
 * Globale IDs (Änderungsmengen, später Publish-Läufe und Versuche) werden zoneadmins nicht offengelegt – weder in
 * HTML, URL, JSON, Verknüpfungen noch Cursor. Referenzen und Cursor werden deshalb mit libsodium
 * (crypto_secretbox: XSalsa20-Poly1305, authentifizierte Verschlüsselung mit zufälliger Nonce) versiegelt. Keine eigene
 * Kryptografie; die Erweiterung sodium ist Bestandteil von PHP.
 *
 * Bindung:
 * - Der Schlüssel (32 Byte) gehört zur Sitzung: Der Web-Adapter erzeugt ihn mit generateKey() je Sitzung und hält ihn
 *   ausschließlich in der Sitzung. Eine Referenz einer anderen Sitzung lässt sich nicht öffnen.
 * - Der Klartext enthält Zweck, Benutzer-ID und Rolle des Akteurs; beim Öffnen müssen alle drei übereinstimmen.
 *
 * Längenkonstanz (Review PR #114, B2): Der Klartext enthält IDs variabler Stellenzahl. Er wird vor der Verschlüsselung
 * mit sodium_pad() (ISO/IEC 7816-4) auf genau PLAIN_BLOCK Byte aufgefüllt; jeder Token hat damit unabhängig von Zweck,
 * IDs, Zeitpunkt oder Akteur dieselbe Länge. Ein Klartext ab PLAIN_BLOCK Byte ist ein Programmfehler (LogicException),
 * nie ein längerer Token.
 *
 * Eine Referenz ist nie eine Berechtigung: Jede Abfrage prüft die Berechtigung weiterhin in derselben SQL-Anweisung.
 * Fehler beim Öffnen (Manipulation, fremde Sitzung, fremder Akteur, falscher Zweck) ergeben einheitlich
 * InvalidArgumentException ohne Angabe des Grundes.
 */

require_once __DIR__ . '/../Actor.php';

final class HistoryRefSealer
{
    private const MAX_TOKEN_LENGTH = 1024;

    /** Feste Klartextlänge nach dem Auffüllen (Byte); jeder Token: Nonce + MAC + PLAIN_BLOCK */
    public const PLAIN_BLOCK = 256;

    private string $key;

    /**
     * @throws RuntimeException ohne sodium
     * @throws InvalidArgumentException bei ungültiger Schlüssellänge
     */
    public function __construct(#[\SensitiveParameter] string $key)
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('PHP-Erweiterung sodium fehlt.');
        }
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new InvalidArgumentException('Ungültiger Referenzschlüssel.');
        }
        $this->key = $key;
    }

    /** Neuer zufälliger Schlüssel (je Sitzung) */
    public static function generateKey(): string
    {
        if (!function_exists('sodium_crypto_secretbox_keygen')) {
            throw new RuntimeException('PHP-Erweiterung sodium fehlt.');
        }
        return sodium_crypto_secretbox_keygen();
    }

    /** @return array<string, never> Schlüssel nie in Ausgaben (var_dump, print_r) */
    public function __debugInfo(): array
    {
        return [];
    }

    /**
     * @param array<string, int|string|null> $data
     *
     * @throws LogicException wenn der Klartext die feste Blocklänge erreicht
     */
    public function seal(string $purpose, Actor $actor, array $data): string
    {
        $plain = json_encode(['p' => $purpose, 'u' => $actor->userId, 'r' => $actor->role, 'd' => $data], JSON_THROW_ON_ERROR);
        if (strlen($plain) >= self::PLAIN_BLOCK) {
            throw new LogicException('Referenzinhalt zu lang für die feste Tokenlänge.');
        }
        $padded = sodium_pad($plain, self::PLAIN_BLOCK);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox($padded, $nonce, $this->key);

        return rtrim(strtr(base64_encode($nonce . $box), '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException bei jeder ungültigen Referenz
     */
    public function open(string $purpose, Actor $actor, string $token): array
    {
        $invalid = new InvalidArgumentException('Ungültige Referenz.');
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH || preg_match('/^[A-Za-z0-9_-]+$/D', $token) !== 1) {
            throw $invalid;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES + self::PLAIN_BLOCK) {
            throw $invalid;
        }
        try {
            $padded = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);
            if ($padded === false || strlen($padded) !== self::PLAIN_BLOCK) {
                throw $invalid;
            }
            $plain = sodium_unpad($padded, self::PLAIN_BLOCK);
        } catch (SodiumException) {
            throw $invalid;
        }
        $v = json_decode($plain, true);
        if (!is_array($v) || ($v['p'] ?? null) !== $purpose || ($v['u'] ?? null) !== $actor->userId
            || ($v['r'] ?? null) !== $actor->role || !is_array($v['d'] ?? null)) {
            throw $invalid;
        }

        return $v['d'];
    }
}
