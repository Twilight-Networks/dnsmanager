# Datei: tests/ui/h3d_browser.ps1
# Zweck: Browserprüfung und visuelle Nachweise der History-Oberfläche H3d (docs/ui/H3D.md, Gruppe F und Abschnitt
#        Visuelle Nachweise) gegen die Testkopie mit History-Testdaten ("UIG_H3D_DATA=1 run.sh serve <SHA>").
#        Steuert Microsoft Edge headless über das DevTools-Protokoll (wie layout375.ps1) mit wählbarer Breite
#        (Desktop 1440, Tablet 768, schmal 375 mit Gerätemetrik), Farbmodus und optional ohne JavaScript (Ports 1861x).
#        Je Schritt: Seite laden, optional Interaktion (Zeilen aufklappen, Folgelink öffnen, Tastatur), dann
#        - Seitenbreite (kein seitliches Scrollen), überstehende Elemente außerhalb eigener Scroll-Container,
#        - Treffertest aller sichtbaren Bedienelemente,
#        - CSP-Verstöße (securitypolicyviolation, vor jeder Seite registriert),
#        - schrittbezogene Prüfungen (z. B. mehrere Zeilen gleichzeitig offen, Nachladen erst beim Öffnen, Fehlerzustand),
#        - optional Screenshot der ganzen Seite.
#        Keine Anmeldedaten im Browser (Sessions setzt der Router serverseitig); eigenes temporäres Edge-Profil.
# Aufruf:  powershell -File tests/ui/h3d_browser.ps1 -SshTarget root@192.168.53.122 -KeyFile $HOME\.ssh\claude_dnsmanager_test
#            -Result $env:TEMP\h3d-browser.json [-Width 1440|768|375] [-ColorScheme dark] [-NoJs] [-OutDir docs/ui/screenshots/h3d]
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
    [int]$DebugPort = 9334
)
$ErrorActionPreference = 'Stop'
$Only = @($Only | ForEach-Object { $_ -split ',' } | Where-Object { $_ -ne '' })
$Shots = @($Shots | ForEach-Object { $_ -split ',' } | Where-Object { $_ -ne '' })
$ports = @{ admin = 18601; zoneadmin = 18602; anon = 18603 }
$portsNoJs = @{ admin = 18611; zoneadmin = 18612; anon = 18613 }
$height = $(if ($Width -eq 375) { 812 } elseif ($Width -eq 768) { 1024 } else { 1000 })

# Hilfsfunktionen im Browser (vor jeder Seite registriert, nicht Teil der Seite): CSP-Verstöße, Abrufe der Fragmente
$hook = @'
window.__csp = []; document.addEventListener('securitypolicyviolation', function (e) { window.__csp.push(e.effectiveDirective + ' ' + e.blockedURI + ' ' + (e.sourceFile || '') + ':' + e.lineNumber); });
window.__frag = 0; const __f = window.fetch; window.fetch = function (u, o) { if (String(u).indexOf('fragment=1') >= 0) { window.__frag++; } return __f.apply(this, arguments); };
'@

# Interaktionen (JavaScript-Ausdrücke; Rückgabe JSON-Text). ROWS(texte) öffnet die erste Zeile je Text der Zusammenfassung.
$open = @'
(texts) => { const rows = Array.from(document.querySelectorAll('details.dm-hist-row')); const opened = [];
  for (const t of texts) { const d = rows.find(r => !r.open && r.querySelector('summary').innerText.indexOf(t) >= 0); if (d) { d.open = true; opened.push(t); } }
  return opened; }
'@
$followRow = @'
(text) => { const d = Array.from(document.querySelectorAll('details.dm-hist-row')).find(r => r.querySelector('summary').innerText.indexOf(text) >= 0);
  const a = d ? d.querySelector('[data-dm-hist-body] a[href*="history_event.php"]') : null; return a ? a.href : ''; }
'@

# Schritte: Name; Rolle; Pfad; Aktion (open:Text|Text…, follow:Text, followsel:CSS, error, keys, range); nur JS?
# Suchtexte nur ASCII (Windows PowerShell 5.1 liest Skripte ohne BOM als ANSI); gefilterte Listen: erste Zeile (follow: bzw. openfirst:n)
$steps = @(
    @('list', 'admin', 'pages/history.php', '', $false),
    @('list-filtered', 'admin', 'pages/history.php?range=30d&category=dns&zone=1&operation=record.create&channel=web', '', $false),
    @('list-expanded', 'admin', 'pages/history.php?range=30d', 'open:teilweise|Record angelegt|kein registrierter', $true),
    @('list-expanded-audit', 'admin', 'pages/history.php?range=30d&category=audit', 'openfirst:3', $true),
    @('list-expanded-dns', 'admin', 'pages/history.php?range=30d&zone=1&category=dns&operation=record.update', 'openfirst:1', $true),
    @('event-dns-diff', 'admin', 'pages/history.php?range=30d&operation=record.update', 'follow:', $false),
    @('event-audit', 'admin', 'pages/history.php?range=30d&operation=zone.update', 'follow:', $false),
    @('event-audit-server', 'admin', 'pages/history.php?range=30d&operation=server.update', 'follow:', $false),
    @('event-publish', 'admin', 'pages/history.php?range=30d&category=publish&result=partial&zone=1', 'follow:teilweise', $false),
    @('event-run-no-attempt', 'admin', 'pages/history.php?range=30d&category=publish&zone=1&operation=publish.zone', 'follow:kein registrierter', $false),
    @('event-special', 'admin', 'pages/history_revision.php?zone=1&rev=3', '', $false),
    @('event-long-dkim', 'admin', 'pages/history_revision.php?zone=1&rev=2', '', $false),
    @('revision-snapshot', 'admin', 'pages/history_compare.php?zone=1', 'followsel:.dm-hist-revlist tbody tr:first-child td:first-child a', $false),
    @('compare', 'admin', 'pages/history_compare.php?zone=1&from=1&to=3', '', $false),
    @('compare-identical', 'admin', 'pages/history_compare.php?zone=1&from=2&to=2', '', $false),
    @('zoneadmin-list', 'zoneadmin', 'pages/history.php?range=30d', '', $false),
    @('zoneadmin-expanded', 'zoneadmin', 'pages/history.php?range=30d', 'open:teilweise|Record angelegt', $true),
    @('empty', 'admin', 'pages/history.php?range=custom&from=2020-01-01%2000:00:00&to=2020-01-02%2000:00:00', '', $false),
    @('error-filter', 'admin', 'pages/history.php?zone%5B%5D=1', '', $false),
    @('error-fragment', 'admin', 'pages/history.php?range=30d', 'error', $true),
    @('interaction', 'admin', 'pages/history.php?range=30d', 'interaction', $true),
    @('keyboard', 'admin', 'pages/history.php?range=30d', 'keys', $true),
    @('range-custom', 'admin', 'pages/history.php?range=custom&from=2026-12-01%2000:00:00&to=2026-12-31%2000:00:00', 'range', $true),
    # Review R1: Kontext über das dynamisch geladene Fragment (Akteursfilter, Folgeseite, Ereignis- und Revisionslink, Rückkehr)
    @('context-flow', 'admin', 'pages/history.php?range=30d&operation=record.create', 'contextflow', $true)
)

$measure = @'
(() => {
  const W = innerWidth, de = document.documentElement;
  const vis = el => { const b = el.getBoundingClientRect(); return b.width > 0 && b.height > 0 && getComputedStyle(el).visibility !== 'hidden'; };
  const desc = el => el.tagName.toLowerCase() + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '')
    + ' "' + (el.innerText || el.value || el.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ').slice(0, 30) + '"';
  const clipped = el => { for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) { if (getComputedStyle(p).overflowX !== 'visible') return true; } return false; };
  const skip = el => el.closest('[aria-hidden=true]') || (el.matches('.visually-hidden, .visually-hidden-focusable, .dm-hist-c-label') && !el.matches(':focus-within'));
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
  return JSON.stringify({ title: document.title, w: W, sw: de.scrollWidth, offenders: off.slice(0, 10), offenderCount: off.length, controls: n,
    failed: failed.slice(0, 10), failedCount: failed.length, csp: window.__csp || [], scripts: document.scripts.length,
    openRows: document.querySelectorAll('details.dm-hist-row[open]').length, fragments: document.querySelectorAll('[data-dm-hist-fragment]').length,
    fetches: window.__frag || 0, status: document.querySelector('.dm-notice-err') ? 'notice-err' : '' });
})()
'@

$profileDir = Join-Path $env:TEMP ("h3d-edge-" + [guid]::NewGuid().ToString('N'))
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
function Wait-Fragments([int]$count) {
    for ($i = 0; $i -lt 50; $i++) {
        $n = Eval-Cdp "document.querySelectorAll('[data-dm-hist-fragment], .dm-hist-load-error').length"
        if ($n -ge $count) { break }
        Start-Sleep -Milliseconds 200
    }
    Start-Sleep -Milliseconds 300
}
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
    $edgeProc = Start-Process -FilePath $Edge -ArgumentList $edgeArgs -PassThru -WindowStyle Hidden -RedirectStandardError (Join-Path $env:TEMP 'h3d-edge-stderr.txt')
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
        if ($action -like 'openfirst:*') {
            $n = [int]$action.Substring(10)
            Eval-Cdp "(() => { Array.from(document.querySelectorAll('details.dm-hist-row')).slice(0, $n).forEach(d => { d.open = true; }); return true; })()" | Out-Null
            Wait-Fragments $n
            $o = Eval-Cdp "document.querySelectorAll('details.dm-hist-row[open]').length"
            if ($o -lt $n) { $issues += "nur $o Zeilen offen" }
        } elseif ($action -like 'open:*') {
            $texts = ($action.Substring(5) -split '\|' | ForEach-Object { "'" + ($_ -replace "'", "\'") + "'" }) -join ','
            $opened = Eval-Cdp "($open)([$texts])"
            Wait-Fragments @($opened).Count
            $check.opened = @($opened)
            $o = Eval-Cdp "document.querySelectorAll('details.dm-hist-row[open]').length"
            if ($o -lt [Math]::Min(2, ($action.Substring(5) -split '\|').Count)) { $issues += "nur $o Zeilen offen" }
        } elseif ($action -like 'follow*') {
            $kind, $arg = $action -split ':', 2
            $href = switch ($kind) {
                'follow' { Eval-Cdp "($followRow)('$($arg -replace "'", "\'")')" }
                'followlast' { Eval-Cdp "(() => { const a = Array.from(document.querySelectorAll('details.dm-hist-row')).filter(r => r.querySelector('summary').innerText.indexOf('$arg') >= 0); const r = a[a.length - 1]; const l = r ? r.querySelector('[data-dm-hist-body] a') : null; return l ? l.href : ''; })()" }
                'followlast2' { Eval-Cdp "(() => { const a = Array.from(document.querySelectorAll('details.dm-hist-row')).filter(r => r.querySelector('summary').innerText.indexOf('$arg') >= 0); const r = a[a.length - 2]; const l = r ? r.querySelector('[data-dm-hist-body] a') : null; return l ? l.href : ''; })()" }
                'followsel' { Eval-Cdp "(() => { const a = document.querySelector('$arg'); return a ? a.href : ''; })()" }
            }
            if (-not $href) { $issues += 'Folgelink nicht gefunden' } else { $ready = Go $href }
        } elseif ($action -eq 'error') {
            # Fehlerzustand beim Nachladen: Die Fragmentanfrage der ersten Zeile beantwortet das Protokoll mit 404 (wie eine
            # veraltete, fremde oder entzogene Referenz, serverseitig geprüft in HA09/HB07); erwartet wird der lokalisierte
            # Hinweis als role=alert
            Invoke-Cdp 'Fetch.enable' @{ patterns = @(@{ urlPattern = '*fragment=1*'; requestStage = 'Request' }) } | Out-Null
            $script:cdpId++
            $msg = @{ id = $script:cdpId; method = 'Runtime.evaluate'; params = @{ expression = "document.querySelector('details.dm-hist-row').open = true" } } | ConvertTo-Json -Depth 5 -Compress
            $ws.SendAsync([ArraySegment[byte]]::new([Text.Encoding]::UTF8.GetBytes($msg)), [Net.WebSockets.WebSocketMessageType]::Text, $true, [Threading.CancellationToken]::None).Wait()
            $paused = $null
            for ($i = 0; $i -lt 100 -and -not $paused; $i++) { $raw = Receive-Cdp; if ($raw -match '"method":"Fetch.requestPaused"') { $paused = $raw | ConvertFrom-Json } }
            if ($paused) {
                $body = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes('<div class="dm-hist-fragment" data-dm-hist-fragment data-dm-hist-state="error"><p>404</p></div>'))
                Invoke-Cdp 'Fetch.fulfillRequest' @{ requestId = $paused.params.requestId; responseCode = 404; body = $body } | Out-Null
            } else { $issues += 'Fragmentanfrage nicht abgefangen' }
            Invoke-Cdp 'Fetch.disable' | Out-Null
            Wait-Fragments 1
            $txt = Eval-Cdp "(() => { const e = document.querySelector('details.dm-hist-row[open] .dm-hist-load-error'); return e ? e.innerText + '|' + e.getAttribute('role') : ''; })()"
            $check.errorText = $txt
            if ($txt -notmatch 'nicht vorhanden oder nicht verf.+gbar\.\|alert') { $issues += "Fehlerzustand: '$txt'" }
        } elseif ($action -eq 'interaction') {
            # HF04/HF05: anfangs nichts geladen; zwei Zeilen öffnen (kein Accordion); schließen verwirft; erneutes Öffnen lädt neu
            $before = Eval-Cdp "JSON.stringify({ open: document.querySelectorAll('details.dm-hist-row[open]').length, frag: document.querySelectorAll('[data-dm-hist-fragment]').length, fetches: window.__frag })"
            Eval-Cdp "(() => { const r = document.querySelectorAll('details.dm-hist-row'); r[0].open = true; r[1].open = true; return true; })()" | Out-Null
            Wait-Fragments 2
            $two = Eval-Cdp "JSON.stringify({ open: document.querySelectorAll('details.dm-hist-row[open]').length, frag: document.querySelectorAll('[data-dm-hist-fragment]').length, fetches: window.__frag, busy: document.querySelectorAll('[aria-busy=true]').length })"
            Eval-Cdp "(() => { document.querySelectorAll('details.dm-hist-row')[0].open = false; return true; })()" | Out-Null
            Start-Sleep -Milliseconds 400
            $closed = Eval-Cdp "JSON.stringify({ open: document.querySelectorAll('details.dm-hist-row[open]').length, frag: document.querySelectorAll('[data-dm-hist-fragment]').length, placeholder: !!document.querySelector('details.dm-hist-row .dm-hist-placeholder a') })"
            Eval-Cdp "(() => { document.querySelectorAll('details.dm-hist-row')[0].open = true; return true; })()" | Out-Null
            Wait-Fragments 2
            $again = Eval-Cdp "JSON.stringify({ open: document.querySelectorAll('details.dm-hist-row[open]').length, frag: document.querySelectorAll('[data-dm-hist-fragment]').length, fetches: window.__frag })"
            $check.before = $before | ConvertFrom-Json; $check.two = $two | ConvertFrom-Json; $check.closed = $closed | ConvertFrom-Json; $check.again = $again | ConvertFrom-Json
            if ($check.before.open -ne 0 -or $check.before.frag -ne 0 -or $check.before.fetches -ne 0) { $issues += 'vor dem Öffnen geladen' }
            if ($check.two.open -ne 2 -or $check.two.frag -ne 2 -or $check.two.fetches -ne 2) { $issues += 'zwei Zeilen nicht unabhängig geladen' }
            if ($check.closed.open -ne 1 -or $check.closed.frag -ne 1) { $issues += 'Schließen verwirft Inhalt nicht' }
            if ($check.again.frag -ne 2 -or $check.again.fetches -ne 3) { $issues += 'erneutes Öffnen lädt nicht neu' }
        } elseif ($action -eq 'keys') {
            # HF06: Tastatur – Tab bis zur ersten Ereigniszeile, sichtbarer Fokus, Enter klappt auf, erneut Enter klappt zu
            $found = $false
            for ($i = 0; $i -lt 80 -and -not $found; $i++) {
                Key 'Tab' 'Tab' 9
                $found = (Eval-Cdp "document.activeElement && document.activeElement.matches('summary.dm-hist-sum')") -eq $true
            }
            $focus = Eval-Cdp "(() => { const s = getComputedStyle(document.activeElement); return s.outlineStyle + ' ' + s.outlineWidth + ' ' + document.activeElement.matches(':focus-visible'); })()"
            Key 'Enter' 'Enter' 13
            Wait-Fragments 1
            $afterEnter = Eval-Cdp "document.activeElement.parentElement.open + '|' + document.querySelectorAll('[data-dm-hist-fragment]').length + '|' + document.activeElement.matches('summary')"
            Key 'Enter' 'Enter' 13
            Start-Sleep -Milliseconds 300
            $afterEnter2 = Eval-Cdp "document.activeElement.parentElement.open + ''"
            $check.tabsToRow = $found; $check.focus = $focus; $check.enter = $afterEnter; $check.enter2 = $afterEnter2
            if (-not $found) { $issues += 'Zeile per Tab nicht erreichbar' }
            if ($focus -notmatch '^solid .*true$') { $issues += "Fokus nicht sichtbar ($focus)" }
            if ($afterEnter -notmatch '^true\|1\|true$') { $issues += "Enter öffnet nicht ($afterEnter)" }
            if ($afterEnter2 -ne 'false') { $issues += 'Enter schließt nicht' }
        } elseif ($action -eq 'contextflow') {
            # Akteursfilter über das Formular (Referenz der Sitzung), Folgeseite, erste Zeile aufklappen (Fragment per JavaScript),
            # aus dem Fragment Vollansicht bzw. Revision öffnen, dort „Zurück zur History“: gleiche Seite mit gleichem Kontext
            Eval-Cdp "(() => { const s = document.querySelector('#hfActor'); const o = Array.from(s.options).find(x => x.text.indexOf('u0admin ') === 0); s.value = o.value; document.querySelector('form.dm-hist-filters').submit(); return true; })()" | Out-Null
            Start-Sleep -Milliseconds 1500
            Wait-Load '' | Out-Null
            $next = Eval-Cdp "(() => { const a = document.querySelector('a[rel=next]'); return a ? a.href : ''; })()"
            if (-not $next) { $issues += 'kein Weiter-Link' } else { $ready = Go $next }
            $listUrl = Eval-Cdp 'location.href'
            $rowsJs = "JSON.stringify(Array.from(document.querySelectorAll('details.dm-hist-row summary')).map(s => s.innerText.replace(/\s+/g, ' ')))"
            $rowsBefore = Eval-Cdp $rowsJs
            $ctxJs = "(u) => { const l = new URL('$listUrl').searchParams, t = new URL(u).searchParams; for (const [k, v] of l) { if (t.get('h_' + k) !== v) return false; } return true; }"
            $backJs = "(() => { const a = Array.from(document.querySelectorAll('a[href]')).find(x => x.getAttribute('href').indexOf('pages/history.php?') === 0); return a ? a.href : ''; })()"
            $sameJs = "(() => { const a = new URL('$listUrl').searchParams, b = new URL(location.href).searchParams; if ([...a].length !== [...b].length) return false; for (const [k, v] of a) { if (b.get(k) !== v) return false; } return true; })()"
            $flow = [ordered]@{}
            foreach ($target in @('full', 'revision')) {
                $hasRow = Eval-Cdp "(() => { const d = document.querySelector('details.dm-hist-row'); if (!d) return false; d.open = true; return true; })()"
                if ($hasRow -ne $true) { $issues += "Kontextfluss $target : keine Ereigniszeile (Rückkehr zur Liste fehlgeschlagen)"; $flow[$target] = @($false); break }
                Wait-Fragments 1
                $fragOk = Eval-Cdp "(() => { const f = document.querySelector('details.dm-hist-row[open] [data-dm-hist-fragment]'); if (!f) return false; const ls = Array.from(f.querySelectorAll('a[href]')).map(a => a.href); return ls.length > 0 && ls.every($ctxJs); })()"
                $sel = $(if ($target -eq 'full') { "a.btn-outline-primary" } else { 'a[href*=history_revision]' })
                $href = Eval-Cdp "(() => { const a = document.querySelector('details.dm-hist-row[open] [data-dm-hist-fragment] $sel'); return a ? a.href : ''; })()"
                $okTarget = $false; $okBack = $false; $okRows = $false
                if ($href) {
                    Go $href | Out-Null
                    $okTarget = (Eval-Cdp "($ctxJs)(location.href)") -eq $true
                    $back = Eval-Cdp $backJs
                    if ($back) { Go $back | Out-Null; $okBack = (Eval-Cdp $sameJs) -eq $true; $okRows = (Eval-Cdp $rowsJs) -eq $rowsBefore }
                }
                $flow[$target] = @($fragOk, [bool]$href, $okTarget, $okBack, $okRows)
                if (@($flow[$target]) -contains $false) { $issues += "Kontextfluss $target : $(@($flow[$target]) -join ',')" }
            }
            $check.flow = $flow
            $check.listUrlHasCursor = $listUrl -match 'cursor=' -and $listUrl -match 'actor=' -and $listUrl -match 'asof='
            if (-not $check.listUrlHasCursor) { $issues += 'Folgeseite ohne Cursor/Akteur/asof' }
        } elseif ($action -eq 'range') {
            # Zeitraum: benutzerdefinierte Felder nur bei „Benutzerdefiniert“ sichtbar und aktiv
            $c1 = Eval-Cdp "(() => { const f = document.querySelector('[data-dm-hist-custom]'); return f.hidden + '|' + f.disabled; })()"
            Eval-Cdp "(() => { const s = document.querySelector('[data-dm-hist-range]'); s.value = '24h'; s.dispatchEvent(new Event('change')); return true; })()" | Out-Null
            $c2 = Eval-Cdp "(() => { const f = document.querySelector('[data-dm-hist-custom]'); return f.hidden + '|' + f.disabled; })()"
            $check.custom = $c1; $check.relative = $c2
            if ($c1 -ne 'false|false' -or $c2 -ne 'true|true') { $issues += "Zeitraumfelder $c1 / $c2" }
            Eval-Cdp "(() => { const s = document.querySelector('[data-dm-hist-range]'); s.value = 'custom'; s.dispatchEvent(new Event('change')); return true; })()" | Out-Null
        }
        $m = (Eval-Cdp $measure) | ConvertFrom-Json
        if ($m.w -ne $Width) { $issues += "innerWidth $($m.w)" }
        if ($m.sw -gt $m.w) { $issues += "scrollWidth $($m.sw)" }
        if ($m.offenderCount -gt 0) { $issues += "$($m.offenderCount) überstehend" }
        if ($m.failedCount -gt 0) { $issues += "$($m.failedCount) nicht klickbar" }
        if (@($m.csp).Count -gt 0) { $issues += "$(@($m.csp).Count) CSP-Verstöße" }
        if ($NoJs -and $m.scripts -gt 0) { $issues += "$($m.scripts) Skripte trotz No-JS" }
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
                $shot = Join-Path (Resolve-Path $OutDir) ('h3d-' + $st[0] + $suffix + '.png')
                [IO.File]::WriteAllBytes($shot, [Convert]::FromBase64String($Matches[1]))
                $shot = Split-Path $shot -Leaf
            }
        }
        $results[$st[0]] = $m
        "{0,-22} {1,-9} {2,3} Elemente, offen {3}, Fragmente {4}  {5}{6}" -f $st[0], $st[1], $m.controls, $m.openRows, $m.fragments,
            $(if ($issues.Count) { 'FEHLER: ' + ($issues -join '; ') } else { 'ok' }), $(if ($shot) { "  [$shot]" } else { '' })
    }
    $results | ConvertTo-Json -Depth 7 | Set-Content -Encoding UTF8 $Result
    $bad = @($results.Values | Where-Object { $_.issues.Count -gt 0 }).Count
    "== H3d Browser $Width px ($ColorScheme$(if ($NoJs) { ', ohne JS' } else { '' })): $($results.Count - $bad)/$($results.Count) ohne Befund"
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
