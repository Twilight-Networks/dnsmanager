# Datei: tests/ui/h3e_browser.ps1
# Zweck: Browserprüfung und visuelle Nachweise der zonenbezogenen History-Integration und des Synchronisationsstatus H3e
#        (docs/ui/H3E.md) gegen die Testkopie mit History- und Synchronisations-Testdaten ("UIG_H3E_DATA=1 run.sh serve <SHA>").
#        Edge headless über das DevTools-Protokoll wie h3d_browser.ps1 (Desktop 1440, Tablet 768, schmal 375 mit
#        Gerätemetrik; Farbmodus; optional ohne JavaScript über die Ports 1861x). Je Schritt: Seite laden, optional
#        Interaktion, dann Seitenbreite, überstehende Elemente, Treffertest aller Bedienelemente, CSP-Verstöße,
#        schrittbezogene Prüfungen und optional ein Screenshot.
#        Zonen-IDs der Testdaten (frisch zurückgesetzt, h3d_scenario.php und h3e_scenario.php): 1 u0.test, 2 other.u0.test,
#        3 Reverse-Zone, 4 gelöschte Zone, 5 h3e-teil, 6 h3e-neu, 7 h3e-legacy.
# Aufruf:  powershell -File tests/ui/h3e_browser.ps1 -SshTarget root@192.168.53.122 -KeyFile $HOME\.ssh\claude_dnsmanager_test
#            -Result $env:TEMP\h3e-browser.json [-Width 1440|768|375] [-ColorScheme dark] [-NoJs] [-OutDir docs/ui/screenshots/h3e]
#            [-Only name1,name2] [-Shots all|name1,name2]
param(
    [Parameter(Mandatory = $true)][string]$SshTarget,
    [Parameter(Mandatory = $true)][string]$KeyFile,
    [Parameter(Mandatory = $true)][string]$Result,
    [ValidateSet(1440, 768, 375)][int]$Width = 1440,
    [string]$OutDir = '',
    [string]$Edge = "C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe",
    [ValidateSet('light', 'dark')][string]$ColorScheme = 'light',
    [switch]$NoJs,
    [string[]]$Only = @(),
    [string[]]$Shots = @(),
    [int]$DebugPort = 9335
)
$ErrorActionPreference = 'Stop'
$Only = @($Only | ForEach-Object { $_ -split ',' } | Where-Object { $_ -ne '' })
$Shots = @($Shots | ForEach-Object { $_ -split ',' } | Where-Object { $_ -ne '' })
$ports = @{ admin = 18601; zoneadmin = 18602; anon = 18603 }
$portsNoJs = @{ admin = 18611; zoneadmin = 18612; anon = 18613 }
$height = $(if ($Width -eq 375) { 812 } elseif ($Width -eq 768) { 1024 } else { 1000 })

$hook = @'
window.__csp = []; document.addEventListener('securitypolicyviolation', function (e) { window.__csp.push(e.effectiveDirective + ' ' + e.blockedURI + ' ' + (e.sourceFile || '') + ':' + e.lineNumber); });
'@

# Schritte: Name; Rolle; Pfad; Aktion (diag, keys, history, records); nur mit JavaScript?
# Suchtexte nur ASCII (Windows PowerShell 5.1 liest Skripte ohne BOM als ANSI)
$steps = @(
    @('zones', 'admin', 'pages/zones.php', '', $false),
    @('zones-zoneadmin', 'zoneadmin', 'pages/zones.php', '', $false),
    @('sync-pending', 'admin', 'pages/zone_sync.php?zone=1', '', $false),
    @('sync-pending-diag', 'admin', 'pages/zone_sync.php?zone=1', 'diag', $false),
    @('sync-synced', 'admin', 'pages/zone_sync.php?zone=3', '', $false),
    @('sync-partial', 'admin', 'pages/zone_sync.php?zone=5', 'diag', $false),
    @('sync-unverified', 'admin', 'pages/zone_sync.php?zone=6', '', $false),
    @('sync-unknown-legacy', 'admin', 'pages/zone_sync.php?zone=7', '', $false),
    @('sync-deleted', 'admin', 'pages/zone_sync.php?zone=4', '', $false),
    @('sync-zoneadmin', 'zoneadmin', 'pages/zone_sync.php?zone=1', '', $false),
    @('sync-not-available', 'zoneadmin', 'pages/zone_sync.php?zone=2', '', $false),
    @('records-entry', 'admin', 'pages/records.php?zone_id=3', 'records', $false),
    @('history-entry', 'admin', 'pages/zones.php', 'history', $false),
    @('keyboard', 'admin', 'pages/zones.php', 'keys', $true)
)

$measure = @'
(() => {
  const W = innerWidth, de = document.documentElement;
  const vis = el => { const b = el.getBoundingClientRect(); return b.width > 0 && b.height > 0 && getComputedStyle(el).visibility !== 'hidden'; };
  const desc = el => el.tagName.toLowerCase() + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '')
    + ' "' + (el.innerText || el.value || el.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ').slice(0, 30) + '"';
  const clipped = el => { for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) { if (getComputedStyle(p).overflowX !== 'visible') return true; } return false; };
  const skip = el => el.closest('[aria-hidden=true]') || (el.matches('.visually-hidden, .visually-hidden-focusable') && !el.matches(':focus-within'));
  const off = [];
  for (const el of document.body.querySelectorAll('*')) {
    if (!vis(el) || skip(el)) continue;
    const b = el.getBoundingClientRect();
    if ((b.right > W + 1 || b.left < -1) && !clipped(el)) off.push(desc(el) + ' ' + Math.round(b.left) + '..' + Math.round(b.right));
  }
  const failed = []; let n = 0;
  for (const el of document.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, summary')) {
    if (!vis(el) || skip(el) || el.closest('details:not([open]) > :not(summary)') || el.closest('#appSidebar.offcanvas-lg:not(.show)') && W < 992) continue;
    n++;
    el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
    const b = el.getBoundingClientRect(), x = b.left + b.width / 2, y = b.top + b.height / 2;
    const h = document.elementFromPoint(x, y);
    if (!(h && (h === el || el.contains(h) || (h.tagName === 'LABEL' && h.control === el)))) failed.push(desc(el) + ' -> ' + (h ? desc(h) : 'nichts'));
  }
  for (const el of document.querySelectorAll('*')) { if (el.scrollLeft || el.scrollTop) { el.scrollLeft = 0; el.scrollTop = 0; } }
  scrollTo({ left: 0, top: 0, behavior: 'instant' });
  const chipTexts = sel => Array.from(document.querySelectorAll(sel)).map(c => c.innerText.trim());
  return JSON.stringify({ title: document.title, w: W, sw: de.scrollWidth, offenders: off.slice(0, 10), offenderCount: off.length, controls: n,
    failed: failed.slice(0, 10), failedCount: failed.length, csp: window.__csp || [], scripts: document.scripts.length,
    syncCells: chipTexts('td.dm-col-sync .dm-chip'), cards: Array.from(document.querySelectorAll('.dm-card-title')).map(h => h.innerText.trim()),
    diagOpen: document.querySelectorAll('details.dm-hist-diag[open]').length, diag: document.querySelectorAll('details.dm-hist-diag').length,
    tableOverflow: Math.max(0, ...Array.from(document.querySelectorAll('.table-responsive')).map(t => t.scrollWidth - t.clientWidth)) });
})()
'@

$profileDir = Join-Path $env:TEMP ("h3e-edge-" + [guid]::NewGuid().ToString('N'))
$fwd = @(); foreach ($p in @($ports.Values) + @($portsNoJs.Values)) { $fwd += @('-L', "$($p):127.0.0.1:$p") }
$tunnel = Start-Process -FilePath ssh -ArgumentList (@('-i', $KeyFile, '-N', '-o', 'ExitOnForwardFailure=yes') + $fwd + @($SshTarget)) -PassThru -WindowStyle Hidden
$edgeProc = $null; $ws = $null
$script:cdpId = 0
function Receive-Cdp {
    $buf = New-Object byte[] 65536; $ms = New-Object IO.MemoryStream
    do {
        $r = $ws.ReceiveAsync([ArraySegment[byte]]::new($buf), [Threading.CancellationToken]::None).Result
        $ms.Write($buf, 0, $r.Count)
    } while (-not $r.EndOfMessage)
    return [Text.Encoding]::UTF8.GetString($ms.ToArray())
}
function Invoke-Cdp([string]$method, $params = @{}) {
    $script:cdpId++
    $msg = @{ id = $script:cdpId; method = $method; params = $params } | ConvertTo-Json -Depth 10 -Compress
    $bytes = [Text.Encoding]::UTF8.GetBytes($msg)
    $ws.SendAsync([ArraySegment[byte]]::new($bytes), [Net.WebSockets.WebSocketMessageType]::Text, $true, [Threading.CancellationToken]::None).Wait()
    while ($true) {
        $raw = Receive-Cdp
        if ($raw -match ('^\{"id":' + $script:cdpId + '[,}]')) {
            if ($raw -match '^\{"id":\d+,"error"') { throw "CDP $method : $raw" }
            return $raw
        }
    }
}
function Eval-Cdp([string]$expr) {
    $raw = Invoke-Cdp 'Runtime.evaluate' @{ expression = $expr; returnByValue = $true; awaitPromise = $true }
    $o = $raw | ConvertFrom-Json
    if ($o.result.exceptionDetails) { throw "JS-Fehler: $($o.result.exceptionDetails.text) $($o.result.exceptionDetails.exception.description)" }
    return $o.result.result.value
}
function Wait-Load([string]$url) {
    $ok = $false
    for ($i = 0; $i -lt 75 -and -not $ok; $i++) {
        Start-Sleep -Milliseconds 200
        try { $ok = (Eval-Cdp "(location.href === '$url' || '$url' === '') && document.readyState === 'complete'") -eq $true } catch { }
    }
    Start-Sleep -Milliseconds 400
    return $ok
}
function Go([string]$url) { Invoke-Cdp 'Page.navigate' @{ url = $url } | Out-Null; return (Wait-Load $url) }
function Key([string]$key, [string]$code, [int]$vk) {
    foreach ($t in @('keyDown', 'keyUp')) {
        $p = @{ type = $t; key = $key; code = $code; windowsVirtualKeyCode = $vk }
        if ($t -eq 'keyDown' -and $key -eq 'Enter') { $p.text = "`r" }
        Invoke-Cdp 'Input.dispatchKeyEvent' $p | Out-Null
    }
}
try {
    Start-Sleep -Seconds 3
    if ($tunnel.HasExited) { throw 'SSH-Tunnel nicht aufgebaut (läuft run.sh serve?)' }
    $edgeArgs = @('--headless=new', '--disable-gpu', '--hide-scrollbars', '--no-first-run', '--disable-extensions', "--remote-debugging-port=$DebugPort",
        "--user-data-dir=`"$profileDir`"", "--window-size=$Width,$height", 'about:blank')
    $edgeProc = Start-Process -FilePath $Edge -ArgumentList $edgeArgs -PassThru -WindowStyle Hidden -RedirectStandardError (Join-Path $env:TEMP 'h3e-edge-stderr.txt')
    $target = $null
    for ($i = 0; $i -lt 40 -and -not $target; $i++) {
        Start-Sleep -Milliseconds 250
        try { foreach ($t in (Invoke-RestMethod "http://127.0.0.1:$DebugPort/json/list")) { if ($t.type -eq 'page') { $target = $t; break } } } catch { }
    }
    if (-not $target) { throw 'Edge-DevTools nicht erreichbar' }
    $ws = New-Object Net.WebSockets.ClientWebSocket
    $ws.ConnectAsync([Uri]$target.webSocketDebuggerUrl, [Threading.CancellationToken]::None).Wait()
    Invoke-Cdp 'Page.enable' | Out-Null
    Invoke-Cdp 'Emulation.setDeviceMetricsOverride' @{ width = $Width; height = $height; deviceScaleFactor = 1; mobile = ($Width -eq 375) } | Out-Null
    Invoke-Cdp 'Emulation.setEmulatedMedia' @{ features = @(@{ name = 'prefers-color-scheme'; value = $ColorScheme }) } | Out-Null
    Invoke-Cdp 'Page.addScriptToEvaluateOnNewDocument' @{ source = $hook } | Out-Null
    $portMap = $(if ($NoJs) { $portsNoJs } else { $ports })
    $suffix = '-' + $Width + $(if ($ColorScheme -eq 'dark') { '-dark' } else { '' }) + $(if ($NoJs) { '-nojs' } else { '' })
    if ($OutDir -ne '') { New-Item -ItemType Directory -Force $OutDir | Out-Null }
    $results = [ordered]@{}
    foreach ($st in $steps) {
        if ($Only.Count -gt 0 -and $Only -notcontains $st[0]) { continue }
        if ($NoJs -and $st[4]) { continue }
        $base = "http://127.0.0.1:$($portMap[$st[1]])/dnsmanager-ui/"
        $ready = Go ($base + $st[2])
        $action = [string]$st[3]
        $check = [ordered]@{}
        $issues = @()
        if ($action -eq 'diag') {
            # Admin-Diagnose ist ein natives details-Element (ohne Seitenskript): aufklappen über das Attribut
            $n = Eval-Cdp "(() => { const d = document.querySelectorAll('details.dm-hist-diag'); d.forEach(x => { x.open = true; }); return d.length; })()"
            $check.diag = $n
            if ($n -lt 1) { $issues += 'keine Admin-Diagnose' }
        } elseif ($action -eq 'records') {
            # Record-Ansicht: Einstiege History (Zonenfilter) und Synchronisation im Seitenkopf
            $h = Eval-Cdp "JSON.stringify(Array.from(document.querySelectorAll('.dm-page-actions a')).map(a => a.getAttribute('href')))"
            $check.actions = $h
            if ($h -notmatch 'pages/history.php\?zone=3' -or $h -notmatch 'pages/zone_sync.php\?zone=3') { $issues += "Einstiege fehlen: $h" }
        } elseif ($action -eq 'history') {
            # Zonenliste -> History-Einstieg der Reverse-Zone: zentrale Liste mit vorausgewähltem Zonenfilter
            $href = Eval-Cdp "(() => { const a = document.querySelector('a[href=""pages/history.php?zone=3""]'); return a ? a.href : ''; })()"
            if (-not $href) { $issues += 'History-Einstieg fehlt' } else {
                $ready = Go $href
                $sel = Eval-Cdp "(() => { const s = document.querySelector('select[name=zone]'); return s ? s.value + '|' + s.options[s.selectedIndex].text : ''; })()"
                $check.selected = $sel
                if ($sel -notmatch '^3\|2\.0\.192\.in-addr\.arpa') { $issues += "Zonenfilter: '$sel'" }
            }
        } elseif ($action -eq 'keys') {
            # Tastatur: Tab bis zum ersten Synchronisationslink, sichtbarer Fokus, Enter öffnet die Details
            $found = $false
            for ($i = 0; $i -lt 120 -and -not $found; $i++) {
                Key 'Tab' 'Tab' 9
                $found = (Eval-Cdp "document.activeElement && document.activeElement.matches('a.dm-sync-link')") -eq $true
            }
            $focus = Eval-Cdp "(() => { const s = getComputedStyle(document.activeElement); return s.outlineStyle + ' ' + s.outlineWidth + ' ' + document.activeElement.matches(':focus-visible'); })()"
            $hrefFocus = Eval-Cdp "document.activeElement.getAttribute('href') || ''"
            Key 'Enter' 'Enter' 13
            Start-Sleep -Milliseconds 1200
            Wait-Load '' | Out-Null
            $loc = Eval-Cdp 'location.pathname + location.search'
            $check.tabsToLink = $found; $check.focus = $focus; $check.after = $loc
            if (-not $found) { $issues += 'Synchronisationslink per Tab nicht erreichbar' }
            if ($focus -notmatch '^solid .*true$') { $issues += "Fokus nicht sichtbar ($focus)" }
            if ($loc -notmatch [regex]::Escape($hrefFocus)) { $issues += "Enter navigiert nicht ($loc)" }
        }
        $m = (Eval-Cdp $measure) | ConvertFrom-Json
        if ($m.w -ne $Width) { $issues += "innerWidth $($m.w)" }
        if ($m.sw -gt $m.w) { $issues += "scrollWidth $($m.sw)" }
        if ($m.offenderCount -gt 0) { $issues += "$($m.offenderCount) überstehend" }
        if ($m.failedCount -gt 0) { $issues += "$($m.failedCount) nicht klickbar" }
        if (@($m.csp).Count -gt 0) { $issues += "$(@($m.csp).Count) CSP-Verstöße" }
        if ($NoJs -and $m.scripts -gt 0) { $issues += "$($m.scripts) Skripte trotz No-JS" }
        if ($st[0] -like 'zones*' -and @($m.syncCells).Count -lt 1) { $issues += 'keine Synchronisationsspalte' }
        # Desktop: Zonenliste ohne seitliches Scrollen der Tabelle (alle Aktionen sichtbar)
        if ($st[0] -like 'zones*' -and $Width -eq 1440 -and $m.tableOverflow -gt 0) { $issues += "Zonentabelle $($m.tableOverflow) px breiter als die Karte" }
        if ($st[0] -like 'sync-*' -and $st[0] -notlike 'sync-not-available' -and @($m.cards) -notcontains 'Zustand der Zone') { $issues += 'Zustandskarte fehlt' }
        $m | Add-Member -NotePropertyName step -NotePropertyValue $st[0]
        $m | Add-Member -NotePropertyName ready -NotePropertyValue $ready
        $m | Add-Member -NotePropertyName check -NotePropertyValue $check
        $m | Add-Member -NotePropertyName issues -NotePropertyValue $issues
        $shot = ''
        if ($OutDir -ne '' -and ($Shots -contains 'all' -or $Shots -contains $st[0])) {
            $lm = (Invoke-Cdp 'Page.getLayoutMetrics') | ConvertFrom-Json
            $h = [Math]::Min(6000, [Math]::Ceiling($lm.result.cssContentSize.height))
            $raw = Invoke-Cdp 'Page.captureScreenshot' @{ format = 'png'; captureBeyondViewport = $true; clip = @{ x = 0; y = 0; width = $Width; height = $h; scale = 1 } }
            if ($raw -match '"data":"([^"]+)"') {
                $shot = Join-Path (Resolve-Path $OutDir) ('h3e-' + $st[0] + $suffix + '.png')
                [IO.File]::WriteAllBytes($shot, [Convert]::FromBase64String($Matches[1]))
                $shot = Split-Path $shot -Leaf
            }
        }
        $results[$st[0]] = $m
        "{0,-22} {1,-9} {2,3} Elemente  {3}{4}" -f $st[0], $st[1], $m.controls,
            $(if ($issues.Count) { 'FEHLER: ' + ($issues -join '; ') } else { 'ok' }), $(if ($shot) { "  [$shot]" } else { '' })
    }
    $results | ConvertTo-Json -Depth 7 | Set-Content -Encoding UTF8 $Result
    $bad = @($results.Values | Where-Object { $_.issues.Count -gt 0 }).Count
    "== H3e Browser $Width px ($ColorScheme$(if ($NoJs) { ', ohne JS' } else { '' })): $($results.Count - $bad)/$($results.Count) ohne Befund"
}
finally {
    if ($ws) { try { $ws.Dispose() } catch { } }
    if ($edgeProc) {
        Get-CimInstance Win32_Process -Filter "Name='msedge.exe'" | Where-Object { $_.CommandLine -like "*$profileDir*" } |
            ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
    }
    Stop-Process -Id $tunnel.Id -Force -ErrorAction SilentlyContinue
    Start-Sleep -Milliseconds 500
    Remove-Item -Recurse -Force $profileDir -ErrorAction SilentlyContinue
}
