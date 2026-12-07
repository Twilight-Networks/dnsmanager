<?php
declare(strict_types=1);
require __DIR__ . '/ZoneSyncFacts.php';
$in = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$out = [];
foreach ($in as $v) {
    if ($v['deleted']) { $out[$v['id']] = null; continue; }
    $r = $v['raw'];
    $d = ZoneSyncFacts::derive(['zoneId' => $r['zoneId'], 'epoch' => $r['epoch'], 'runMarkers' => $r['runMarkers'], 'runs' => $r['runs'],
        'verification' => $r['verification'], 'nameVerification' => $r['nameVerification'], 'serialRefs' => $r['serialRefs'],
        'nameTargets' => $r['nameTargets'], 'attempts' => $r['attempts'], 'attemptTargets' => $r['attemptTargets']]);
    $out[$v['id']] = $d;
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
