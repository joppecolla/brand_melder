<?php
require 'sessie.php';
// Alleen ingelogde gebruikers mogen het dashboard zien
if (empty($_SESSION['gebruiker_id'])) { header('Location: login.php'); exit; }
// Verberg eventuele runtime warnings in productie
error_reporting(E_ALL & ~E_WARNING & ~E_DEPRECATED);
date_default_timezone_set('Europe/Brussels');

// ---------- 1. Verbinding maken met Neon (PostgreSQL via Environment Variables) ----------
$host = getenv('NEON_HOST');
$db   = getenv('NEON_DB');
$user = getenv('NEON_USER');
$pass = getenv('NEON_PASS');
$port = getenv('NEON_PORT') ?: '5432';

try {
    $dsn = "pgsql:host=$host;port=$port;dbname=$db;sslmode=require";
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (\PDOException $e) {
    error_log('dashBoard.php: ' . $e->getMessage());
    die('Databaseverbinding mislukt.');
}

// ---------- 2. Alleen data van de melders van deze gebruiker ----------
$pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS melder_id text");
$pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS luchtvochtigheid real");
$pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS mq2_spanning real");
$mijnMelders = "melder_id IN (SELECT unnest(melder_ids) FROM gebruikers WHERE id = :gebruiker)";
$gebruiker   = ['gebruiker' => (int)$_SESSION['gebruiker_id']];

// Eigen namen voor de melders (per gebruiker, bv. "Woonkamer")
$pdo->exec("CREATE TABLE IF NOT EXISTS melder_namen (
    gebruiker_id int  NOT NULL REFERENCES gebruikers(id) ON DELETE CASCADE,
    melder_id    text NOT NULL,
    naam         text NOT NULL,
    PRIMARY KEY (gebruiker_id, melder_id)
)");
$st = $pdo->prepare("SELECT m.melder_id, n.naam
                     FROM gebruikers g
                     CROSS JOIN LATERAL unnest(g.melder_ids) WITH ORDINALITY AS m(melder_id, volgorde)
                     LEFT JOIN melder_namen n ON n.gebruiker_id = g.id AND n.melder_id = m.melder_id
                     WHERE g.id = ? ORDER BY m.volgorde");
$st->execute([(int)$_SESSION['gebruiker_id']]);
$mijnMelderLijst = [];   // melder-ID => naam
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
    $mijnMelderLijst[$m['melder_id']] = $m['naam'] ?? 'Melder ' . $m['melder_id'];
}

// Welke melder bedien je? De keuze blijft bewaard zolang je ingelogd bent
if (isset($_GET['melder']) && isset($mijnMelderLijst[(string)$_GET['melder']])) {
    $_SESSION['bedien_melder'] = (string)$_GET['melder'];
}
$bedienMelder = $_SESSION['bedien_melder'] ?? null;
if ($bedienMelder === null || !isset($mijnMelderLijst[$bedienMelder])) {
    $bedienMelder = array_key_first($mijnMelderLijst);
}
$bedienMelder = $bedienMelder === null ? null : (string)$bedienMelder;

// Bediening per melder (muziek, liedje, volume)
$pdo->exec("CREATE TABLE IF NOT EXISTS melder_bediening (
    melder_id      text PRIMARY KEY,
    muziek         boolean NOT NULL DEFAULT false,
    volume         integer NOT NULL DEFAULT 25,
    gekozen_liedje integer NOT NULL DEFAULT 1
)");
// Volume zoals op de website ingesteld (0-100); de melder gebruikt de kolom volume (0-30)
$pdo->exec("ALTER TABLE melder_bediening ADD COLUMN IF NOT EXISTS volume_procent integer");
if ($bedienMelder !== null) {
    $pdo->prepare("INSERT INTO melder_bediening (melder_id) VALUES (?) ON CONFLICT (melder_id) DO NOTHING")->execute([$bedienMelder]);
}
function bedien(PDO $pdo, ?string $melder, string $set, string $voorwaarde = '', array $waarden = []): int {
    if ($melder === null) { return 0; }
    $st = $pdo->prepare("UPDATE melder_bediening SET $set WHERE melder_id = ? $voorwaarde");
    $st->execute(array_merge($waarden, [$melder]));
    return $st->rowCount();
}

$stmt = $pdo->prepare("SELECT melder_id, temperatuur, co2, batterij, luchtvochtigheid, mq2_spanning, (created_at::timestamptz AT TIME ZONE 'Europe/Brussels') AS lokaal FROM sensor_data WHERE $mijnMelders AND co2 >= 300 AND temperatuur <> 0 ORDER BY created_at DESC LIMIT 1");
$stmt->execute($gebruiker);
$laatsteData = $stmt->fetch(PDO::FETCH_ASSOC);

if ($laatsteData) {
    $huidigeTemp   = (float)$laatsteData['temperatuur'];
    $huidigeCo2    = (int)$laatsteData['co2'];
    $batterij      = (int)$laatsteData['batterij'];
    $laatsteUpdate = date('H:i', strtotime($laatsteData['lokaal']));
    $huidigeVocht  = $laatsteData['luchtvochtigheid'] === null ? '–' : round((float)$laatsteData['luchtvochtigheid'], 1);
    $huidigGas     = $laatsteData['mq2_spanning'] === null ? '–' : number_format((float)$laatsteData['mq2_spanning'], 2);
} else {
    $huidigeTemp   = 0.0;
    $huidigeCo2    = 0;
    $batterij      = 0;
    $laatsteUpdate = date('H:i');
    $huidigeVocht  = '–';
    $huidigGas     = '–';
}
// Grafiekdata: laatste 24 uur, gemiddeld per tijdsblok
$filter = "$mijnMelders AND created_at::timestamptz >= now() - interval '24 hours' AND co2 >= 300 AND temperatuur <> 0";
$st = $pdo->prepare("SELECT COALESCE(EXTRACT(EPOCH FROM (max(created_at::timestamptz) - min(created_at::timestamptz))) / 60, 0)
                     FROM sensor_data WHERE $filter");
$st->execute($gebruiker);
$spanMin = (float)$st->fetchColumn();
$blok = $spanMin <= 90 ? 120 : ($spanMin <= 360 ? 600 : 1800);   // seconden per punt
$st = $pdo->prepare("SELECT melder_id, floor(EXTRACT(EPOCH FROM created_at::timestamptz) / $blok) * $blok AS blok,
                            AVG(temperatuur) AS t, AVG(co2) AS c, AVG(luchtvochtigheid) AS v, AVG(mq2_spanning) AS g,
                            (array_agg(luchtvochtigheid ORDER BY created_at::timestamptz DESC))[1] AS v_laatst,
                            (array_agg(mq2_spanning ORDER BY created_at::timestamptz DESC))[1] AS g_laatst,
                            (array_agg(temperatuur ORDER BY created_at::timestamptz DESC))[1] AS t_laatst,
                            (array_agg(co2 ORDER BY created_at::timestamptz DESC))[1] AS c_laatst,
                            EXTRACT(EPOCH FROM max(created_at::timestamptz)) AS laatst_op
                     FROM sensor_data WHERE $filter
                     GROUP BY 1, 2 ORDER BY 2");
$st->execute($gebruiker);
$historie = $st->fetchAll(PDO::FETCH_ASSOC);

// Lege waarden (oude metingen zonder deze sensor) blijven leeg in de grafiek
$rond = fn($w, int $cijfers) => $w === null ? null : round((float)$w, $cijfers);

// Per melder een eigen lijn; alle melders delen dezelfde tijdas
$blokken   = [];
$perMelder = [];
$laatste   = [];   // per melder: zijn laatste meting (uit het laatste tijdsblok)
foreach ($historie as $rij) {
    $t = round((float)$rij['t'], 1);
    $c = (int)round((float)$rij['c']);
    if ($t < -10 || $t > 60 || $c > 5000) { continue; }
    $b = (int)$rij['blok'];
    $blokken[$b] = date('H:i', $b);
    $perMelder[$rij['melder_id']][$b] = [$t, $c, $rond($rij['v'], 1), $rond($rij['g'], 2)];
    $laatste[$rij['melder_id']] = [$b, round((float)$rij['t_laatst'], 1), (int)$rij['c_laatst'], date('H:i', (int)$rij['laatst_op']), $rond($rij['v_laatst'], 1), $rond($rij['g_laatst'], 2)];
}
// Laatste punt van elke lijn: de laatst gemeten waarde in plaats van het gemiddelde
$laatsteTijd = [];
foreach ($laatste as $melder => [$b, $t, $c, $tijd, $v, $g]) {
    if ($t < -10 || $t > 60 || $c > 5000) { continue; }
    $perMelder[$melder][$b] = [$t, $c, $v, $g];
    $laatsteTijd[$melder] = $tijd;
}
ksort($blokken);
$tijdReeks = array_values($blokken);
// Elke melder een vaste kleur (zelfde volgorde als in "Mijn melders"), met zijn eigen naam
$kleuren    = ['#e63946', '#27466f', '#2a9d8f', '#f4a261', '#8e44ad', '#6c757d'];
$kleurVan   = [];
$tempLijnen = [];
$co2Lijnen  = [];
$vochtLijnen = [];
$gasLijnen  = [];
$nr = 0;
foreach ($mijnMelderLijst as $melder => $naam) {
    $kleur = $kleurVan[$melder] = $kleuren[$nr++ % count($kleuren)];
    if (!isset($perMelder[$melder])) { continue; }
    $punten = $perMelder[$melder];
    $tijd   = $laatsteTijd[$melder] ?? null;
    $tempLijnen[] = ['naam' => $naam, 'kleur' => $kleur, 'laatsteTijd' => $tijd, 'waarden' => array_map(fn($b) => $punten[$b][0] ?? null, array_keys($blokken))];
    $co2Lijnen[]  = ['naam' => $naam, 'kleur' => $kleur, 'laatsteTijd' => $tijd, 'waarden' => array_map(fn($b) => $punten[$b][1] ?? null, array_keys($blokken))];
    foreach ([2 => 'vochtLijnen', 3 => 'gasLijnen'] as $nrWaarde => $doel) {
        $waarden = array_map(fn($b) => $punten[$b][$nrWaarde] ?? null, array_keys($blokken));
        if (array_filter($waarden, fn($w) => $w !== null)) {
            ${$doel}[] = ['naam' => $naam, 'kleur' => $kleur, 'laatsteTijd' => $tijd, 'waarden' => $waarden];
        }
    }
}
// Test de alarm-weergave met dashBoard.php?demo=rook
$demoAlarm = (($_GET['demo'] ?? '') === 'rook');

function pgBool($v): bool { return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1'; }
function meld(PDO $pdo, string $tekst, string $niveau, ?string $melderId = null): void {
    $pdo->exec("ALTER TABLE meldingen ADD COLUMN IF NOT EXISTS melder_id text");
    $pdo->prepare("INSERT INTO meldingen (tekst, niveau, melder_id) VALUES (?, ?, ?)")->execute([$tekst, $niveau, $melderId]);
    // Per melder blijven alleen de 20 nieuwste meldingen bewaard
    $pdo->prepare("DELETE FROM meldingen WHERE ctid IN (SELECT ctid FROM meldingen WHERE melder_id IS NOT DISTINCT FROM ?
                                                        ORDER BY created_at DESC OFFSET 20)")->execute([$melderId]);
}

// ---------- 3. Bediening: wensen worden in de database bewaard ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfKlopt()) {
        http_response_code(403);
        die('Je sessie was verlopen. Ga terug, vernieuw de pagina en probeer opnieuw.');
    }
    switch ($_POST['actie'] ?? '') {
        case 'muziek_aan':
            if (bedien($pdo, $bedienMelder, 'muziek = true', 'AND muziek = false')) {
                meld($pdo, 'Muziekalarm gestart', 'info', $bedienMelder);            }
            break;
        case 'muziek_uit':
            if (bedien($pdo, $bedienMelder, 'muziek = false', 'AND muziek = true')) {
                meld($pdo, 'Muziekalarm gestopt', 'info', $bedienMelder);            }
            break;
        case 'volume':
            $procent = max(0, min(100, (int)($_POST['volume'] ?? 80)));
            bedien($pdo, $bedienMelder, 'volume = ?, volume_procent = ?', '', [(int)round($procent * 30 / 100), $procent]);
            break;

        case 'speel_liedje':
            $liedje = max(1, min(14, (int)($_POST['liedje'] ?? 1)));
            bedien($pdo, $bedienMelder, 'gekozen_liedje = ?, muziek = true', '', [$liedje]);
            break;

        case 'volgend':
            bedien($pdo, $bedienMelder, 'gekozen_liedje = CASE WHEN gekozen_liedje + 1 > 14 THEN 1 ELSE gekozen_liedje + 1 END');
            break;

        case 'vorig':
            bedien($pdo, $bedienMelder, 'gekozen_liedje = CASE WHEN gekozen_liedje - 1 < 1 THEN 14 ELSE gekozen_liedje - 1 END');
            break;

        case 'melder_naam':
            $naam   = mb_substr(trim($_POST['naam'] ?? ''), 0, 40);
            $melder = (string)($_POST['melder_id'] ?? '');
            $gid    = (int)$_SESSION['gebruiker_id'];
            if ($naam === '') {
                $pdo->prepare("DELETE FROM melder_namen WHERE gebruiker_id = ? AND melder_id = ?")->execute([$gid, $melder]);
            } else {
                $pdo->prepare("INSERT INTO melder_namen (gebruiker_id, melder_id, naam)
                               SELECT id, ?, ? FROM gebruikers WHERE id = ? AND ? = ANY(melder_ids)
                               ON CONFLICT (gebruiker_id, melder_id) DO UPDATE SET naam = EXCLUDED.naam")
                    ->execute([$melder, $naam, $gid, $melder]);
            }
            header('Location: dashBoard.php#melders');
            exit;
    }
    header('Location: dashBoard.php#bediening');
    exit;
}

// ---------- 4. Toestand van de melder zoals de melder zelf die doorgeeft ----------
try {
    $ms = $pdo->query("SELECT muziek, apparaat_modus, alarm_actief, alarm_gedempt, alarm_reden, volume, gekozen_liedje,
                             EXTRACT(EPOCH FROM (now() - laatste_contact)) AS seconden
                      FROM melder_status WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $pdo->exec("ALTER TABLE meldingen ADD COLUMN IF NOT EXISTS melder_id text");
    $st = $pdo->prepare("SELECT melder_id, tekst, niveau, (created_at AT TIME ZONE 'Europe/Brussels') AS lokaal
                         FROM meldingen WHERE $mijnMelders ORDER BY created_at DESC LIMIT 8");
    $st->execute($gebruiker);
    $rijen = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('dashBoard.php: ' . $e->getMessage());
    die('Database niet klaar: voer eerst setup.sql uit in Neon.');
}

// De knoppen tonen de instellingen van de gekozen melder
if ($bedienMelder !== null) {
    $st = $pdo->prepare("SELECT muziek, volume, volume_procent, gekozen_liedje FROM melder_bediening WHERE melder_id = ?");
    $st->execute([$bedienMelder]);
    $ms = array_merge($ms, $st->fetch(PDO::FETCH_ASSOC) ?: []);
}

// Actuele waardes ophalen uit de database om in de invoervelden te tonen
$actueelVolume = (int)($ms['volume_procent'] ?? round((int)($ms['volume'] ?? 25) * 100 / 30));   // in procent
$actueelLiedje = (int)($ms['gekozen_liedje'] ?? 1);

$staat        = ['muziek' => pgBool($ms['muziek'])];
$lokaal       = ($ms['apparaat_modus'] === 'lokaal');
$seconden     = $ms['seconden'] !== null ? (float)$ms['seconden'] : null;
$contactVers  = ($seconden !== null && $seconden <= 90);   
$alarmActief  = pgBool($ms['alarm_actief']);
$gedempt      = pgBool($ms['alarm_gedempt']);

// Per device van deze gebruiker: is hij online en geeft hij alarm?
$pdo->exec("CREATE TABLE IF NOT EXISTS melder_toestand (
    melder_id        text PRIMARY KEY,
    laatste_contact timestamptz NOT NULL DEFAULT now(),
    modus            text NOT NULL DEFAULT 'online',
    alarm            boolean NOT NULL DEFAULT false,
    gedempt          boolean NOT NULL DEFAULT false,
    reden            text NOT NULL DEFAULT ''
)");
$st = $pdo->prepare("SELECT melder_id, modus, alarm, gedempt, reden, EXTRACT(EPOCH FROM (now() - laatste_contact)) AS seconden,
                            EXTRACT(EPOCH FROM laatste_contact) AS contact_op
                     FROM melder_toestand WHERE $mijnMelders");
$st->execute($gebruiker);
$onlineMelders = [];   
$alarmMelders  = [];   
$toestand      = [];   // per melder: tekst voor de tabel
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
    $weg   = (float)$m['seconden'] > 90;
    // Valt een melder weg tijdens een alarm, dan blijft dat alarm staan tot hij weer contact maakt (hoogstens een dag)
    $alarm = pgBool($m['alarm']) && $m['modus'] !== 'lokaal' && (float)$m['seconden'] < 86400;
    $toestand[$m['melder_id']] = $m['modus'] === 'lokaal' ? 'Lokaal' : ($alarm ? 'Alarm' : ($weg ? 'Offline' : 'Online'));
    $naam = $mijnMelderLijst[$m['melder_id']] ?? 'Melder ' . $m['melder_id'];
    if (!$weg && $m['modus'] !== 'lokaal') { $onlineMelders[] = $naam; }
    if ($alarm) {
        $waarom = ['co2' => 'CO₂ te hoog', 'temperatuur' => 'temperatuur te hoog', 'mq2' => 'rook of gas', 'handmatig' => 'handmatig alarm'][$m['reden']] ?? 'alarm';
        $alarmMelders[] = $naam . ' (' . $waarom . (pgBool($m['gedempt']) ? ', gedempt' : '')
                        . ($weg ? ', geen contact meer sinds ' . date('H:i', (int)$m['contact_op']) : '') . ')';
    }
}
$contactVers = count($onlineMelders) > 0;   
$lokaal      = false;                       
$alarmActief = count($alarmMelders) > 0;
if ($contactVers) { $verbinding = 'Online';  $onlineKleur = 'online';  $verbindingDetail = implode(', ', $onlineMelders); }
else              { $verbinding = 'Offline'; $onlineKleur = 'offline'; $verbindingDetail = $mijnMelderLijst ? 'Geen enkele melder is online' : 'Nog geen melders gekoppeld'; }

$alarmDetail = 'Alarm bij: ' . implode(', ', $alarmMelders);
if ($demoAlarm) { $alarmDetail = 'Demo-alarm (Rook gedetecteerd)'; }

if ($demoAlarm)           { $niveau = 'alarm'; $systeemStatus = 'Alarm';             $titel = 'Alarm!';               $sub = $alarmDetail . '.'; }
elseif ($alarmActief)     { $niveau = 'alarm'; $systeemStatus = 'Alarm';             $titel = 'Alarm!';               $sub = $alarmDetail . '.'; }
elseif (!$contactVers)    { $niveau = 'uit';   $systeemStatus = 'Offline';           $titel = 'Offline';              $sub = 'Geen enkele melder is online. De status is onbekend.'; }
else                      { $niveau = 'ok';    $systeemStatus = 'Actief & Veilig';   $titel = 'Geen alarm';           $sub = 'Online: ' . implode(', ', $onlineMelders) . '.'; }

$bedieningInfo = ($lokaal || !$contactVers) ? 'De melder is nu niet bereikbaar. Je keuze wordt toegepast zodra hij weer online is.' : '';

$meldingen = [];
foreach ($rijen as $r) {
    $t = strtotime($r['lokaal']);
    $dag = date('Y-m-d', $t) === date('Y-m-d') ? 'Vandaag'
         : (date('Y-m-d', $t) === date('Y-m-d', strtotime('-1 day')) ? 'Gisteren' : date('d-m', $t));
    $naam = $mijnMelderLijst[$r['melder_id']] ?? 'Melder ' . $r['melder_id'];
    $meldingen[] = [$dag . ' ' . date('H:i', $t), $naam, $r['tekst'], $r['niveau']];
}
if ($demoAlarm) { array_unshift($meldingen, ['Vandaag ' . date('H:i'), 'Demo', 'Rook gedetecteerd', 'alarm']); }

function ico(string $n, string $extra = ''): string {
    $p = [
        'therm' => '<path d="M14 4v10.54a4 4 0 1 1-4 0V4a2 2 0 0 1 4 0Z"/>',
        'flame' => '<path d="M12 2c0 4-2.5 6-3.5 8.5C7.2 13.2 7 14.8 7 16.5a5 5 0 0 0 10 0c0-1.7-.2-3.3-1.5-6C14.5 8 12 6 12 2z"/><path d="M12 22a3.5 3.5 0 0 1-3.5-3.5c0-1.5 1-2.8 2-3.8.5-.5 1.5-1.7 1.5-3.2 0 1.5 1 2.7 1.5 3.2 1 1 2 2.3 2 3.8A3.5 3.5 0 0 1 12 22z"/>',
        'wind' => '<path d="M17.7 7.7a2.5 2.5 0 1 1 1.8 4.3H2M9.6 4.6A2 2 0 1 1 11 8H2M12.6 19.4A2 2 0 1 0 14 16H2"/>',
        'drop' => '<path d="M12 22a7 7 0 0 0 7-7c0-2-1-3.9-3-5.5S12.5 5 12 2.5C11.5 5 10 7.9 8 9.5S5 13 5 15a7 7 0 0 0 7 7z"/>',
    ];
    return '<svg class="ico ' . $extra . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p[$n] . '</svg>';
}

// Getal met een komma, of een streepje als er geen meting is
function waarde($w, int $cijfers, string $eenheid): string {
    return $w === null ? '–' : number_format((float)$w, $cijfers, ',', '') . ' ' . $eenheid;
}

function mooieSchaal(float $minV, float $maxV, int $doel = 3): array {
    $bereik = $maxV - $minV;
    if ($bereik < 1e-9) {
        $bereik = max(abs($maxV) * 0.1, 1.0);
        $minV -= $bereik / 2; $maxV += $bereik / 2;
    }
    $minV -= $bereik * 0.1; $maxV += $bereik * 0.1;
    $ruw  = ($maxV - $minV) / $doel;
    $mag  = pow(10, floor(log10($ruw)));
    $norm = $ruw / $mag;
    $stap = ($norm <= 1 ? 1 : ($norm <= 2 ? 2 : ($norm <= 5 ? 5 : 10))) * $mag;
    return [floor($minV / $stap) * $stap, ceil($maxV / $stap) * $stap, $stap];
}

function lijngrafiek(array $lijnen, string $eenheid, string $id, array $labels): string {
    $n = count($labels);
    if (!$lijnen || $n === 0) {
        return '<div class="chart-leeg">Nog geen metingen</div>';
    }

    $B = 420; $H = 190; $L = 40; $R = 12; $T = 14; $Bo = 26;

    if ($n === 1) {
        $labels = [$labels[0], $labels[0]];
        foreach ($lijnen as &$lijn) { $lijn['waarden'] = [$lijn['waarden'][0], $lijn['waarden'][0]]; }
        unset($lijn);
        $n = 2;
    }

    $alles = [];
    foreach ($lijnen as $lijn) { foreach ($lijn['waarden'] as $v) { if ($v !== null) { $alles[] = $v; } } }
    [$min, $max, $stap] = mooieSchaal((float)min($alles), (float)max($alles));
    if ($eenheid !== ' °C' && $min < 0) { $min = 0; }
    if ($max <= $min) { $max = $min + $stap; }

    $x = fn($i) => $L + ($B - $L - $R) * $i / ($n - 1);
    $y = fn($v) => $T + ($H - $T - $Bo) * (1 - ($v - $min) / ($max - $min));

    $o = '<svg viewBox="0 0 ' . $B . ' ' . $H . '" class="chart" role="img" aria-label="Grafiek">';

    $aantal = max(1, (int)round(($max - $min) / $stap));
    $dec = $stap < 0.01 ? 3 : ($stap < 0.1 ? 2 : ($stap < 1 ? 1 : 0));
    for ($k = 0; $k <= $aantal; $k++) {
        $val = $max - $k * $stap;
        $gy = $T + ($H - $T - $Bo) * $k / $aantal;
        $o .= '<line x1="' . $L . '" x2="' . ($B - $R) . '" y1="' . $gy . '" y2="' . $gy . '" class="grid"/><text x="' . ($L - 8) . '" y="' . ($gy + 4) . '" text-anchor="end" class="axis">' . number_format($val, $dec, ',', '') . '</text>';
    }

    $aantalLabels = min($n, 5);
    for ($k = 0; $k < $aantalLabels; $k++) {
        $i = $aantalLabels === 1 ? 0 : (int)round($k * ($n - 1) / ($aantalLabels - 1));
        $label = ($i === $n - 1) ? 'nu' : ($labels[$i] ?? '');
        $o .= '<text x="' . round($x($i), 1) . '" y="' . ($H - 6) . '" text-anchor="middle" class="axis">' . $label . '</text>';
    }

    $legende = '';
    $punten  = [];   
    foreach ($lijnen as $nr => $lijn) {
        $kleur = $lijn['kleur'];
        $xy = [];
        $gemeten = array_keys(array_filter($lijn['waarden'], fn($v) => $v !== null));
        $laatsteI = $gemeten ? max($gemeten) : -1;
        foreach ($lijn['waarden'] as $i => $v) {
            if ($v === null) { continue; }
            $xy[] = [$x($i), $y($v)];
            $tijd = ($i === $laatsteI && !empty($lijn['laatsteTijd'])) ? $lijn['laatsteTijd'] : ($labels[$i] ?? '');
            $punten[] = ['x' => round($x($i), 1), 'y' => round($y($v), 1), 'w' => $v, 't' => $tijd, 'naam' => $lijn['naam'], 'kleur' => $kleur];
        }
        if (!$xy) { continue; }

        $d = 'M' . round($xy[0][0], 1) . ',' . round($xy[0][1], 1);
        for ($i = 1; $i < count($xy); $i++) {
            $cx = ($xy[$i - 1][0] + $xy[$i][0]) / 2;
            $d .= ' C' . round($cx, 1) . ',' . round($xy[$i - 1][1], 1) . ' ' . round($cx, 1) . ',' . round($xy[$i][1], 1) . ' ' . round($xy[$i][0], 1) . ',' . round($xy[$i][1], 1);
        }

        if (count($lijnen) === 1 && count($xy) > 1) {
            $vlak = $d . ' L' . round(end($xy)[0], 1) . ',' . ($H - $Bo) . ' L' . round($xy[0][0], 1) . ',' . ($H - $Bo) . ' Z';
            $o .= '<defs><linearGradient id="g' . $id . $nr . '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="' . $kleur . '" stop-opacity=".28"/><stop offset="1" stop-color="' . $kleur . '" stop-opacity="0"/></linearGradient></defs>'
                . '<path d="' . $vlak . '" fill="url(#g' . $id . $nr . ')"/>';
        }

        [$lx, $ly] = [round(end($xy)[0], 1), round(end($xy)[1], 1)];
        $o .= '<path d="' . $d . '" fill="none" stroke="' . $kleur . '" stroke-width="3" stroke-linecap="round"/>'
            . '<circle cx="' . $lx . '" cy="' . $ly . '" r="10" fill="' . $kleur . '" opacity=".15"/><circle cx="' . $lx . '" cy="' . $ly . '" r="5" fill="#fff" stroke="' . $kleur . '" stroke-width="3"/>';

        $legende .= '<span><i style="background:' . $kleur . '"></i>' . htmlspecialchars($lijn['naam']) . '</span>';
    }

    $o .= '<circle class="hover-punt" r="6" fill="#fff" stroke-width="3" style="display:none"/>';
    $o = str_replace('<svg ', '<svg data-eenheid="' . trim($eenheid) . '" data-punten="' . htmlspecialchars(json_encode($punten), ENT_QUOTES) . '" ', $o);

    return $o . '</svg><div class="chart-legende">' . $legende . '</div>';
}
?>

<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | J&amp;J Brandmelders</title>
    <link rel="icon" href="favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="style.css">
</head>
<body>

    <!-- BOVENBALK -->
    <header class="sticky-header" id="topbar">
        <a href="index.php" class="logo"><img src="logo.svg" width="42" height="42" alt=""><span>J&amp;J <b>Brandmelders</b></span></a>
        <nav>
            <a href="index.php">Home</a>
            <a href="dashBoard.php" class="active">Dashboard</a>
            <?php if (!empty($_SESSION['is_admin'])) { ?><a href="admin.php">Admin</a><a href="qr.php">QR-codes</a><?php } ?>
            <?php if (isset($_SESSION['gebruiker_id'])) { ?><a href="logout.php">Uitloggen</a><?php } else { ?><a href="login.php">Inloggen</a><?php } ?>
        </nav>
    </header>

    <!-- DUIDELIJKE ALARM MELDING BOVENAAN -->
    <div id="alarm-wrap">
    <?php if ($niveau === 'alarm') { ?>
        <div class="alarm-bar" role="alert">
            <strong><?php echo htmlspecialchars($alarmDetail); ?>.</strong> Controleer de ruimte. Zie je vuur of rook, ga naar buiten en bel 112.
        </div>
    <?php } ?>
    </div>

    <main class="dash-page">
        <div class="dash-wrap">

            <div class="dash-kop">
                <h1>Dashboard</h1>
                <span id="live-pill">Laatste meting om <?php echo $laatsteUpdate; ?></span>
            </div>

            <!-- STATUS -->
            <section class="status-hero <?php echo $niveau; ?>" id="status-hero">
                <strong><?php echo $titel; ?></strong>
                <span><?php echo htmlspecialchars($sub); ?></span>
            </section>

            <!-- LAATSTE METING PER MELDER -->
            <table class="meet-tabel" id="meet-tabel">
                <thead><tr><th>Melder</th><th>Temp.</th><th>CO₂</th><th>Vocht</th><th>Gas</th><th class="breed">Gemeten</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($mijnMelderLijst as $id => $naam) {
                    [, $t, $c, $tijd, $v, $g] = $laatste[$id] ?? [null, null, null, null, null, null];
                    $st = $toestand[$id] ?? 'Offline'; ?>
                    <tr>
                        <td><i class="melder-kleur" style="background: <?php echo $kleurVan[$id]; ?>"></i><?php echo htmlspecialchars($naam); ?></td>
                        <td><?php echo waarde($t, 1, '°C'); ?></td>
                        <td><?php echo waarde($c, 0, 'ppm'); ?></td>
                        <td><?php echo waarde($v, 0, '%'); ?></td>
                        <td><?php echo waarde($g, 2, 'V'); ?></td>
                        <td class="breed"><?php echo $tijd ?? 'niet vandaag'; ?></td>
                        <td class="st-<?php echo strtolower($st); ?>"><?php echo $st; ?></td>
                    </tr>
                <?php } ?>
                <?php if (!$mijnMelderLijst) { ?><tr><td colspan="7">Nog geen melder gekoppeld. Scan de QR-code op je melder.</td></tr><?php } ?>
                </tbody>
            </table>

            <div class="dash-bottom">
                <!-- BEDIENING -->
                <section id="bediening">
                    <h2>Bediening</h2>
                    <?php if (count($mijnMelderLijst) > 1) { ?>
                    <form method="get" action="dashBoard.php#bediening" class="regel">
                        <label for="kiesMelder">Melder</label>
                        <select id="kiesMelder" name="melder" onchange="this.form.requestSubmit()">
                            <?php foreach ($mijnMelderLijst as $id => $naam) { ?>
                            <option value="<?php echo htmlspecialchars($id); ?>" <?php echo (string)$id === $bedienMelder ? 'selected' : ''; ?>><?php echo htmlspecialchars($naam); ?></option>
                            <?php } ?>
                        </select>
                    </form>
                    <?php } ?>

                    <form method="post" class="regel" id="muziek-schakelaar">
                        <span>Muziek<small><?php echo $staat['muziek'] ? 'Speelt nu af' : 'Staat uit'; ?></small></span>
                        <?php if ($staat['muziek']) { ?>
                            <button name="actie" value="vorig" class="knop">Vorige</button>
                            <button name="actie" value="volgend" class="knop">Volgende</button>
                            <button name="actie" value="muziek_uit" class="knop zwart">Stop</button>
                        <?php } else { ?>
                            <button name="actie" value="muziek_aan" class="knop zwart">Start</button>
                        <?php } ?>
                        <input type="hidden" name="csrf" value="<?php echo csrfToken(); ?>">
                    </form>

                    <form method="post" class="regel">
                        <input type="hidden" name="csrf" value="<?php echo csrfToken(); ?>">
                        <label for="liedje">Liedje</label>
                        <select id="liedje" name="liedje">
                            <?php for ($n = 1; $n <= 14; $n++) { ?><option value="<?php echo $n; ?>" <?php echo $n === $actueelLiedje ? 'selected' : ''; ?>>Liedje <?php echo $n; ?></option><?php } ?>
                        </select>
                        <button name="actie" value="speel_liedje" class="knop">Speel af</button>
                    </form>

                    <form method="post" class="regel">
                        <input type="hidden" name="csrf" value="<?php echo csrfToken(); ?>">
                        <label for="volume">Volume</label>
                        <input type="hidden" name="actie" value="volume">
                        <input type="range" id="volume" name="volume" min="0" max="100" value="<?php echo $actueelVolume; ?>"
                               oninput="volumeGetal.value = this.value" onchange="this.form.requestSubmit()">
                        <output id="volumeGetal" for="volume"><?php echo $actueelVolume; ?></output>
                    </form>
                    <p class="uitleg">Het kan 15 seconden duren voor de melder reageert. Een alarm klinkt altijd luid, ook als het volume laag staat.</p>

                    <div id="bediening-info"><?php if ($bedieningInfo) { ?><p class="waarschuwing"><?php echo $bedieningInfo; ?></p><?php } ?></div>
                    <p class="waarschuwing" id="bediening-fout" role="alert" hidden>Dat is niet gelukt. Controleer je verbinding en probeer opnieuw.</p>
                </section>

                <!-- MELDINGEN -->
                <section id="meldingen-card">
                    <h2>Meldingen</h2>
                    <?php if (!$meldingen) { ?><p class="uitleg">Nog geen meldingen.</p><?php } else { ?>
                    <table class="log">
                        <?php foreach ($meldingen as [$wanneer, $naam, $tekst, $soort]) { ?>
                        <tr<?php echo $soort === 'alarm' ? ' class="log-alarm"' : ''; ?>>
                            <td><?php echo $wanneer; ?></td><td><?php echo htmlspecialchars($naam); ?></td><td><?php echo htmlspecialchars($tekst); ?></td>
                        </tr>
                        <?php } ?>
                    </table>
                    <?php } ?>
                </section>
            </div>

            <!-- GRAFIEKEN -->
            <section id="grafieken">
                <div class="section-row"><h2>Metingen</h2><span>Laatste 24 uur · gemiddelde per <?php echo (int)($blok / 60); ?> min</span></div>
                <div class="chart-grid">
                    <?php
                    $van = $laatsteData && count($mijnMelderLijst) > 1 ? ' · ' . ($mijnMelderLijst[$laatsteData['melder_id']] ?? '') : '';
                    $nu  = fn(string $kolom, int $cijfers) => isset($laatsteData[$kolom]) ? number_format((float)$laatsteData[$kolom], $cijfers, ',', '') : '–';
                    foreach ([['temp-chart', 'therm', '', 'Temperatuur', '°C', $nu('temperatuur', 1), $tempLijnen],
                              ['co2-chart', 'wind', 'blue', 'CO₂-gehalte', 'ppm', $nu('co2', 0), $co2Lijnen],
                              ['vocht-chart', 'drop', 'ok', 'Luchtvochtigheid', '%', $nu('luchtvochtigheid', 1), $vochtLijnen],
                              ['gas-chart', 'flame', 'info', 'Gas / rook (MQ-2)', 'V', $nu('mq2_spanning', 2), $gasLijnen]]
                             as [$grafiekId, $icoon, $tint, $kop, $eenheid, $getal, $lijnen]) { ?>
                    <div class="card chart-card" id="<?php echo $grafiekId; ?>">
                        <div class="chart-head">
                            <span class="tile <?php echo $tint; ?>"><?php echo ico($icoon); ?></span>
                            <div><small><?php echo htmlspecialchars($kop . $van); ?></small><strong><?php echo $getal; ?> <em><?php echo $eenheid; ?></em></strong></div>
                        </div>
                        <?php echo lijngrafiek($lijnen, ' ' . $eenheid, $grafiekId, $tijdReeks); ?>
                    </div>
                    <?php } ?>
                </div>
            </section>

            <!-- MIJN MELDERS -->
            <section id="melders">
                <h2>Mijn melders</h2>
                <?php foreach ($mijnMelderLijst as $melder => $naam) { ?>
                <form method="post" class="regel melder-rij">
                    <label for="naam<?php echo htmlspecialchars($melder); ?>">Melder <?php echo htmlspecialchars($melder); ?></label>
                    <input type="hidden" name="melder_id" value="<?php echo htmlspecialchars($melder); ?>">
                    <input type="hidden" name="csrf" value="<?php echo csrfToken(); ?>">
                    <input type="text" id="naam<?php echo htmlspecialchars($melder); ?>" name="naam" value="<?php echo htmlspecialchars($naam); ?>" maxlength="40" placeholder="bv. Woonkamer">
                    <button name="actie" value="melder_naam" class="knop">Naam opslaan</button>
                    <button name="actie" value="ontkoppel" formaction="koppel.php" class="knop rood"
                            onclick="return confirm('Deze melder ontkoppelen van je account?')">Ontkoppel</button>
                </form>
                <?php } ?>
                <p class="uitleg">Een melder toevoegen? Scan de QR-code die erop staat.</p>
            </section>

        </div>

    </main>

    <script>
    // Grafiek: standaardwaarde terugzetten
    function toonStandaard(svg) {
        const kop = svg.closest('.chart-card').querySelector('.chart-head');
        const groot = kop.querySelector('strong'), klein = kop.querySelector('small');
        if (groot.dataset.standaard) {
            groot.innerHTML = groot.dataset.standaard;
            klein.textContent = klein.dataset.standaard;
            delete groot.dataset.standaard;
        }
        svg.querySelector('.hover-punt').style.display = 'none';
    }

    // Muis en vinger: waarde van het dichtstbijzijnde punt tonen
    function toonPunt(e) {
        const svg = e.target.closest && e.target.closest('svg.chart[data-punten]');
        if (!svg) return;
        const punten = JSON.parse(svg.dataset.punten);
        if (!punten.length) return;

        const muis = new DOMPoint(e.clientX, e.clientY).matrixTransform(svg.getScreenCTM().inverse());
        let beste = punten[0];
        punten.forEach(p => {
            if (Math.hypot(p.x - muis.x, p.y - muis.y) < Math.hypot(beste.x - muis.x, beste.y - muis.y)) beste = p;
        });

        const kop = svg.closest('.chart-card').querySelector('.chart-head');
        const groot = kop.querySelector('strong'), klein = kop.querySelector('small');
        if (!groot.dataset.standaard) {
            groot.dataset.standaard = groot.innerHTML;
            klein.dataset.standaard = klein.textContent;
        }
        groot.innerHTML = String(beste.w).replace('.', ',') + ' <em>' + svg.dataset.eenheid + '</em>';
        klein.textContent = klein.dataset.standaard.split(' · ')[0] + ' · ' + beste.naam + ' om ' + beste.t;

        const bol = svg.querySelector('.hover-punt');
        bol.setAttribute('cx', beste.x);
        bol.setAttribute('cy', beste.y);
        bol.setAttribute('stroke', beste.kleur);
        bol.style.display = '';
    }
    document.addEventListener('pointermove', toonPunt);
    document.addEventListener('pointerdown', toonPunt);

    // Muis verlaat de grafiek: terugzetten
    document.addEventListener('pointerout', (e) => {
        if (e.pointerType !== 'mouse') return;
        const svg = e.target.closest && e.target.closest('svg.chart[data-punten]');
        if (svg && !svg.contains(e.relatedTarget)) toonStandaard(svg);
    });

    // Gsm: ergens anders tikken zet de grafiek terug
    document.addEventListener('pointerdown', (e) => {
        document.querySelectorAll('svg.chart[data-punten]').forEach(svg => {
            if (!svg.contains(e.target)) toonStandaard(svg);
        });
    });

    // Nieuwe gegevens in de pagina zetten zonder te herladen
    function werkBij(doc) {
        const nieuweHero = doc.getElementById('status-hero');
        const huidigeHero = document.getElementById('status-hero');
        if (nieuweHero && huidigeHero) huidigeHero.className = nieuweHero.className;

        // Grafieken niet vervangen zolang er een punt aangeduid is
        ['alarm-wrap', 'status-hero', 'temp-chart', 'co2-chart', 'vocht-chart', 'gas-chart', 'live-pill',
         'meldingen-card', 'meet-tabel', 'muziek-schakelaar', 'bediening-info'].forEach(id => {
            const nieuwEl = doc.getElementById(id);
            const huidigEl = document.getElementById(id);
            if (nieuwEl && huidigEl && nieuwEl.innerHTML !== huidigEl.innerHTML && !huidigEl.querySelector('[data-standaard]')) {
                huidigEl.innerHTML = nieuwEl.innerHTML;
            }
        });
    }

    async function haalPagina(url, opties = {}) {
        const antwoord = await fetch(url, { cache: 'no-store', ...opties });
        if (!antwoord.ok) throw new Error('Server gaf ' + antwoord.status);
        if (antwoord.url.includes('login.php')) { location.href = 'login.php'; throw new Error('Niet meer ingelogd'); }
        return new DOMParser().parseFromString(await antwoord.text(), 'text/html');
    }

    // Bediening op de achtergrond versturen, een voor een en in volgorde
    let wachtrij = Promise.resolve();
    let laatsteActie = 0;
    document.getElementById('bediening').addEventListener('submit', (e) => {
        e.preventDefault();
        const data = new FormData(e.target, e.submitter);
        const actie = data.get('actie');              // leeg als je een andere melder kiest
        const nr = ++laatsteActie;
        wachtrij = wachtrij.then(async () => {
            const fout = document.getElementById('bediening-fout');
            try {
                const doc = actie
                    ? await haalPagina(location.pathname, { method: 'POST', body: data })
                    : await haalPagina(location.pathname + '?' + new URLSearchParams(data));
                fout.hidden = true;
                if (nr !== laatsteActie) return;      // er is intussen al op iets anders geklikt

                const focus = document.activeElement.closest('#muziek-schakelaar') ? document.activeElement.value : null;
                werkBij(doc);
                if (focus) {
                    const knoppen = document.getElementById('muziek-schakelaar');
                    (knoppen.querySelector(`[value="${focus}"]`) || knoppen.querySelector('.zwart')).focus();
                }
                if (actie !== 'volume') document.getElementById('liedje').value = doc.getElementById('liedje').value;
                if (!actie) {
                    document.getElementById('volume').value = doc.getElementById('volume').value;
                    document.getElementById('volumeGetal').value = doc.getElementById('volume').value;
                }
            } catch (error) {
                fout.hidden = false;
                console.error('Bediening niet verstuurd:', error);
            }
        });
    });

    // Elke 5 s vernieuwen
    setInterval(async () => {
        const nr = laatsteActie;
        try {
            await wachtrij;
            const doc = await haalPagina(location.pathname + '?t=' + Date.now());
            if (nr === laatsteActie) werkBij(doc);    // anders zijn deze gegevens al verouderd
        } catch (error) {
            console.error('Fout bij achtergrond-update:', error);
        }
    }, 5000);
    </script>

    <footer class="footer">
        <p>J&amp;J Brandmelders, schoolproject IoT Technologie, <?php echo date("Y"); ?></p>
    </footer>
</body>
</html>
