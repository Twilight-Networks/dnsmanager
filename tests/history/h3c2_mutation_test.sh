#!/bin/bash
# Datei: tests/history/h3c2_mutation_test.sh
# Zweck: H3c2 – Mutationsproben MZ01–MZ45 (Definitionen in h3c2_mutations.php) für Evaluator, Projektion und gebündelten
#        Leser. Jede Probe ändert genau eine Stelle einer Kopie der Anwendung (exakter, eindeutiger Textersatz, sonst FAIL)
#        und muss von der angegebenen Suite erkannt werden (Exitcode ≠ 0). Grundlage ist ein grüner Lauf der Suiten auf der
#        unveränderten Kopie (Vorprüfung). Die eingefrorene Vektordatei wird nie verändert.
#
#   bash h3c2_mutation_test.sh <App-Verzeichnis>     (MZ_ONLY=MZ01,MZ02 beschränkt)
set -uo pipefail
APP="${1:-}"
[ -d "$APP/web/inc/app/publish" ] || { echo "Aufruf: bash h3c2_mutation_test.sh <App-Verzeichnis>"; exit 2; }
H="$(cd "$(dirname "$0")" && pwd)"
W="$(mktemp -d /tmp/dnsmgr-h3c2-mut.XXXXXX)"; chmod 700 "$W"
trap 'rm -rf "$W"' EXIT
RC=0

run_suite() {
    local dir="$1" suite="$2"
    case "$suite" in
        pure) php "$dir/tests/history/h3c2_pure_test.php" "$dir" 2>&1 ;;
        static) php "$dir/tests/history/h3c2_static_test.php" "$dir" 2>&1 ;;
        db:*) H3C2_ONLY="${suite#db:}" php "$dir/tests/history/h3c2_test.php" "$dir" RR 2>&1 ;;
        h3c1:*) H3C1_ONLY="${suite#h3c1:}" php "$dir/tests/history/h3c1_test.php" "$dir" RR 2>&1 ;;
        *) echo "unbekannte Suite $suite"; return 2 ;;
    esac
}

echo "== Mutationsproben H3c2"
# Vorprüfung: unveränderte Kopie besteht alle verwendeten Suiten
for s in $(php -r '$m = require $argv[1]; echo implode(" ", array_unique(array_column($m, 4)));' "$H/h3c2_mutations.php"); do
    if ! run_suite "$APP" "$s" >/dev/null; then echo "  FAIL Vorprüfung: Suite $s auf der unveränderten Kopie nicht grün"; RC=1; fi
done
[ "$RC" = 0 ] || { echo "ERGEBNIS h3c2_mutation: FEHLER (Vorprüfung)"; exit 1; }

IDS="$(php -r '$m = require $argv[1]; echo implode(" ", array_column($m, 0));' "$H/h3c2_mutations.php")"
for id in $IDS; do
    if [ -n "${MZ_ONLY:-}" ] && [[ ",$MZ_ONLY," != *",$id,"* ]]; then continue; fi
    m="$W/$id"; rm -rf "$m"; cp -a "$APP" "$m"
    meta="$(php -r '
        $m = require $argv[1]; $id = $argv[2]; $dir = $argv[3];
        foreach ($m as [$i, $file, $old, $new, $suite, $desc]) {
            if ($i !== $id) { continue; }
            $s = file_get_contents("$dir/$file"); $c = substr_count($s, $old);
            if ($c !== 1) { fwrite(STDERR, "Fundstelle $c-mal\n"); exit(1); }
            file_put_contents("$dir/$file", str_replace($old, $new, $s));
            echo "$suite\t$file\t$desc"; exit(0);
        }
        exit(1);' "$H/h3c2_mutations.php" "$id" "$m")" || { echo "  FAIL $id Mutation nicht anwendbar"; RC=1; rm -rf "$m"; continue; }
    IFS=$'\t' read -r suite file desc <<< "$meta"
    php -l "$m/$file" >/dev/null || { echo "  FAIL $id Mutation syntaktisch ungültig ($desc)"; RC=1; rm -rf "$m"; continue; }
    cmp -s "$APP/tests/sync_state_vectors.json" "$m/tests/sync_state_vectors.json" || { echo "  FAIL $id Vektordatei verändert"; RC=1; }
    out="$(run_suite "$m" "$suite")"; rc=$?
    if [ "$rc" -ne 0 ]; then
        why="$(echo "$out" | grep -oE 'FAIL [A-Za-z0-9.-]+' | head -3 | tr '\n' ' ' | sed 's/ $//')"
        [ -n "$why" ] || why="Abbruch: $(echo "$out" | grep -oE '(Uncaught|Fatal) [A-Za-z]+(Exception|Error)?:? [^ ]+( [^ ]+){0,6}' | head -1)"
        echo "  ok   $id erkannt: $desc [$suite] ($why)"
    else
        echo "  FAIL $id NICHT erkannt: $desc [$suite]"; RC=1
    fi
    rm -rf "$m"
done

echo "ERGEBNIS h3c2_mutation: $([ $RC = 0 ] && echo 'alle Mutationen erkannt' || echo 'FEHLER')"
exit $RC
