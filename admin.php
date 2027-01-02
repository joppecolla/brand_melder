<?php
require 'sessie.php';
// Alleen accounts met admin-rechten mogen deze pagina zien
if (empty($_SESSION['gebruiker_id'])) { header('Location: login.php'); exit; }
if (empty($_SESSION['is_admin']))     { header('Location: dashBoard.php'); exit; }
$beginAlarm = 1000; // ppm, beginwaarde tot het bedrijf een eigen waarde ingeeft

require 'db.php';
date_default_timezone_set('Europe/Brussels');

// ---------- Metingen van ALLE devices: laatste 24 uur of 7 dagen, gemiddeld per tijdsblok ----------
$week = ($_GET['periode'] ?? '') === 'week';
$pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS melder_id text");
$filter  = "melder_id IS NOT NULL AND created_at::timestamptz >= now() - interval '" . ($week ? '7 days' : '24 hours') . "' AND co2 >= 300 AND temperatuur <> 0";
$spanMin = (float)$pdo->query("SELECT COALESCE(EXTRACT(EPOCH FROM (max(created_at::timestamptz) - min(created_at::timestamptz))) / 60, 0)
                               FROM sensor_data WHERE $filter")->fetchColumn();
$blok    = $week ? 7200 : ($spanMin <= 90 ? 120 : ($spanMin <= 360 ? 600 : 1800));   // seconden per punt
$pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS mq2_spanning real");
$pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS luchtvochtigheid real");
$historie = $pdo->query("SELECT melder_id, floor(EXTRACT(EPOCH FROM created_at::timestamptz) / $blok) * $blok AS blok,
                                AVG(temperatuur) AS t, AVG(co2) AS c, AVG(batterij) AS bat, AVG(mq2_spanning) AS g, AVG(luchtvochtigheid) AS v,
                                (array_agg(luchtvochtigheid ORDER BY created_at::timestamptz DESC))[1] AS v_laatst,
                                (array_agg(temperatuur ORDER BY created_at::timestamptz DESC))[1] AS t_laatst,
                                (array_agg(co2 ORDER BY created_at::timestamptz DESC))[1] AS c_laatst,
                                (array_agg(mq2_spanning ORDER BY created_at::timestamptz DESC))[1] AS g_laatst
                         FROM sensor_data WHERE $filter
                         GROUP BY 1, 2 ORDER BY 2")->fetchAll(PDO::FETCH_ASSOC);

// Per device een eigen lijn; alle devices delen dezelfde tijdas
$blokken   = [];
$perMelder = [];
$laatste   = [];
foreach ($historie as $rij) {
    $t = round((float)$rij['t'], 1);
    $c = (int)round((float)$rij['c']);
    $g = $rij['g'] === null ? null : round((float)$rij['g'], 2);   // MQ-2 in volt (leeg bij oude metingen)
    $v = $rij['v'] === null ? null : round((float)$rij['v'], 1);   // luchtvochtigheid in %
    if ($t < -10 || $t > 60 || $c > 5000) { continue; }
    $b = (int)$rij['blok'];
    $blokken[$b] = date($week ? 'd/m H:i' : 'H:i', $b);
    $perMelder[$rij['melder_id']][$b] = [$t, $c, (int)round((float)$rij['bat']), $g, $v];
    $gLaatst = $rij['g_laatst'] === null ? null : round((float)$rij['g_laatst'], 2);
    $laatste[$rij['melder_id']] = [$b, round((float)$rij['t_laatst'], 1), (int)$rij['c_laatst'], $gLaatst, $rij['v_laatst'] === null ? null : round((float)$rij['v_laatst'], 1)];
}
// Laatste punt van elk device = zijn laatst gemeten waarde (zoals op het dashboard)
foreach ($laatste as $melder => [$b, $t, $c, $g, $v]) {
    if ($t < -10 || $t > 60 || $c > 5000) { continue; }
    $perMelder[$melder][$b][0] = $t;
    $perMelder[$melder][$b][1] = $c;
    $perMelder[$melder][$b][3] = $g;
    $perMelder[$melder][$b][4] = $v;
}
// In de weekgrafiek krijgt elk tijdsblok zijn plaats, ook als er toen niets gemeten is
if ($week && $blokken) {
    for ($b = min(array_keys($blokken)); $b < max(array_keys($blokken)); $b += $blok) { $blokken[$b] ??= date('d/m H:i', $b); }
}
ksort($blokken);
uksort($perMelder, fn($a, $b) => strnatcmp((string)$a, (string)$b));   // 1, 2, 10 in de juiste volgorde
$tijden = array_values($blokken);

$kleuren = ['#e63946', '#27466f', '#2a9d8f', '#f4a261', '#8e44ad', '#6c757d'];
// Namen die deze admin zelf aan zijn melders gaf; van andere melders zie je alleen het ID
$pdo->exec("CREATE TABLE IF NOT EXISTS melder_namen (
    gebruiker_id int  NOT NULL REFERENCES gebruikers(id) ON DELETE CASCADE,
    melder_id    text NOT NULL,
    naam         text NOT NULL,
    PRIMARY KEY (gebruiker_id, melder_id)
)");
$st = $pdo->prepare("SELECT melder_id, naam FROM melder_namen WHERE gebruiker_id = ?");
$st->execute([(int)$_SESSION['gebruiker_id']]);
$eigenNamen = $st->fetchAll(PDO::FETCH_KEY_PAIR);
$naamVan = fn($id) => isset($eigenNamen[$id]) ? $eigenNamen[$id] . ' (' . $id . ')' : 'Melder ' . $id;

$devices = [];
$nr = 0;
foreach ($perMelder as $melder => $punten) {
    $devices[] = [
        'id'       => (string)$melder,
        'naam'     => $naamVan($melder),
        'kleur'    => $kleuren[$nr++ % count($kleuren)],
        'temp'     => array_map(fn($b) => $punten[$b][0] ?? null, array_keys($blokken)),
        'co2'      => array_map(fn($b) => $punten[$b][1] ?? null, array_keys($blokken)),
        'gas'      => array_map(fn($b) => $punten[$b][3] ?? null, array_keys($blokken)),
        'vocht'    => array_map(fn($b) => $punten[$b][4] ?? null, array_keys($blokken)),
        'batterij' => array_map(fn($b) => $punten[$b][2] ?? null, array_keys($blokken)),
    ];
}

// ---------- Datatabel: alle CO₂-metingen van de laatste 14 dagen ----------
$metingen = $pdo->query("SELECT melder_id, co2,
                                to_char(created_at::timestamptz AT TIME ZONE 'Europe/Brussels', 'DD-MM-YYYY HH24:MI:SS') AS tijd, mq2_spanning, luchtvochtigheid,
                                CASE WHEN alarm THEN 1 ELSE 0 END AS alarm   -- gaf de melder toen alarm?
                         FROM sensor_data
                         WHERE melder_id IS NOT NULL AND co2 >= 300
                           AND created_at::timestamptz >= now() - interval '14 days'
                         ORDER BY created_at::timestamptz DESC
                         LIMIT 20000")->fetchAll(PDO::FETCH_NUM);

// Elk device in de tabel krijgt dezelfde kleur als in de grafiek
$tabelDevices = [];
foreach ($devices as $d) { $tabelDevices[$d['id']] = $d['kleur']; }
foreach ($metingen as [$melder]) {
    if (!isset($tabelDevices[$melder])) { $tabelDevices[$melder] = $kleuren[count($tabelDevices) % count($kleuren)]; }
}
uksort($tabelDevices, fn($a, $b) => strnatcmp((string)$a, (string)$b));

function ico(string $n, string $extra = ''): string {
    $p = [
        'wind' => '<path d="M17.7 7.7a2.5 2.5 0 1 1 1.8 4.3H2M9.6 4.6A2 2 0 1 1 11 8H2M12.6 19.4A2 2 0 1 0 14 16H2"/>',
        'therm' => '<path d="M14 4v10.54a4 4 0 1 1-4 0V4a2 2 0 0 1 4 0Z"/>',
        'bell' => '<path d="M10.27 21a2 2 0 0 0 3.46 0M3.26 15.33A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.67C19.41 13.96 18 12.5 18 8a6 6 0 0 0-12 0c0 4.5-1.41 5.96-2.74 7.33"/>',
        'cpu' => '<rect x="5" y="5" width="14" height="14" rx="2"/><rect x="9" y="9" width="6" height="6" rx="1"/><path d="M9 2v3M15 2v3M9 19v3M15 19v3M2 9h3M2 15h3M19 9h3M19 15h3"/>',
        'save' => '<path d="M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7M7 3v4a1 1 0 0 0 1 1h7"/>',
        'pencil' => '<path d="M21.17 6.81a2.83 2.83 0 0 0-4-4L3.84 16.17a2 2 0 0 0-.5.83l-1.32 4.35a.5.5 0 0 0 .62.62l4.35-1.32a2 2 0 0 0 .83-.5z"/><path d="m15 5 4 4"/>',
        'x' => '<path d="M18 6 6 18M6 6l12 12"/>',
        'table' => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M3 15h18M9 3v18"/>',
        'chart' => '<path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="m19 9-5 5-4-4-3 3"/>',
        'clock' => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        ];
    return '<svg class="ico ' . $extra . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p[$n] . '</svg>';
}
?>

<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin | J&amp;J Brandmelders</title>
    <link rel="icon" href="favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="style.css">
</head>
<body>

    <!-- BOVENBALK: links naar de aparte pagina's -->
    <header class="sticky-header" id="topbar">
        <a href="index.php" class="logo"><img src="logo.svg" width="42" height="42" alt=""><span>J&amp;J <b>Brandmelders</b></span></a>
        <nav>
            <a href="index.php">Home</a>
            <a href="dashBoard.php">Dashboard</a>
            <a href="admin.php" class="active">Admin</a>
            <a href="qr.php">QR-codes</a>
            <?php if (isset($_SESSION['gebruiker_id'])) { ?><a href="logout.php">Uitloggen</a><?php } else { ?><a href="login.php">Inloggen</a><?php } ?>
        </nav>
    </header>
    <?php require 'alarmbalk.php'; ?>

    <main class="dash-page">

        <!-- BANNER met foto -->
        <section class="dash-banner">
            <div class="dash-banner-inner">
                <span class="live-pill"><i></i> <?php echo count($devices) === 1 ? '1 melder' : count($devices) . ' melders'; ?> · bijgewerkt om <?php echo date('H:i'); ?></span>
                <h1>Admin</h1>
                <p>Instellingen en meetwaarden van alle Brand-Melders</p>
            </div>
        </section>

        <div class="dash-wrap">

            <div class="admin-instellingen">
            <!-- ALARMWAARDE -->
                <section class="card">
                    <h3 class="card-title">CO₂-alarmwaarde</h3>

                    <div class="control">
                        <div><small>Alarm gaat af vanaf</small><strong class="threshold-value" id="alarmWeergave"><?php echo $beginAlarm; ?> <em>ppm</em></strong></div>
                    </div>

                    <form id="alarmForm" class="threshold-form">
                        <label class="input-row">
                            <span>Nieuwe alarmwaarde</span>
                            <span class="input-unit"><input type="number" id="alarmInput" min="1" step="1" value="<?php echo $beginAlarm; ?>" required><em>ppm</em></span>
                        </label>
                        <button type="submit" class="ctrl-btn primary wide"><?php echo ico('save'); ?>Opslaan</button>
                        <p class="save-msg" id="saveMsg" hidden></p>
                    </form>
                </section>
            <!-- VERZENDINTERVAL -->
                <section class="card">
                    <h3 class="card-title">Verzendinterval ESP</h3>

                    <div class="control">
                        <div><small>De ESP stuurt zijn metingen door</small><strong class="threshold-value" id="intervalWeergave">elke 2 min</strong></div>
                    </div>

                    <form id="intervalForm" class="threshold-form">
                        <label class="input-row">
                            <span>Nieuw interval (10 tot 3600)</span>
                            <span class="input-unit"><input type="number" id="intervalInput" min="10" max="3600" step="1" value="120" required><em>sec</em></span>
                        </label>
                        <button type="submit" class="ctrl-btn primary wide"><?php echo ico('save'); ?>Opslaan</button>
                        <p class="save-msg" id="intervalMsg" hidden></p>
                    </form>
                </section>
                <!-- MQ-2-ALARMWAARDE -->
                <section class="card">
                    <h3 class="card-title">MQ-2-alarmwaarde (gas / rook)</h3>

                    <div class="control">
                        <div><small>Alarm gaat af boven</small><strong class="threshold-value" id="mq2Weergave">2 <em>V</em></strong></div>
                    </div>

                    <form id="mq2Form" class="threshold-form">
                        <label class="input-row">
                            <span>Nieuwe alarmwaarde (0,1 tot 5)</span>
                            <span class="input-unit"><input type="number" id="mq2Input" min="0.1" max="5" step="0.01" value="2" required><em>V</em></span>
                        </label>
                        <button type="submit" class="ctrl-btn primary wide"><?php echo ico('save'); ?>Opslaan</button>
                        <p class="save-msg" id="mq2Msg" hidden></p>
                    </form>
                </section>
            <!-- QR-CODES: koppelcode voor een melder maken -->
                <section class="card">
                    <h3 class="card-title">QR-code voor een melder</h3>
                    <form method="post" action="qr.php" class="threshold-form">
                        <input type="hidden" name="csrf" value="<?php echo csrfToken(); ?>">
                        <label class="input-row">
                            <span>Melder-ID (zoals in de ESP-code)</span>
                            <span class="input-unit"><input type="text" name="melder_id" maxlength="30" placeholder="bv. 1" required></span>
                        </label>
                        <button type="submit" name="actie" value="maak" class="ctrl-btn primary wide">QR-code maken</button>
                    </form>
                    <p><a href="qr.php" class="ctrl-btn wide">Alle QR-codes bekijken en afdrukken</a></p>
                </section>
            </div>
            <!-- GRAFIEK -->
            <div class="section-row" id="grafiek"><h3>Verloop per melder</h3><span><?php echo ($week ? 'Laatste 7 dagen' : 'Laatste 24 uur') . ', gemiddelde per ' . ($week ? '2 uur' : (int)($blok / 60) . ' min'); ?></span></div>
            <section class="card">
                <div class="chart-toolbar">
                    <div class="chart-head">
                        <div><small id="grafiekLabel">CO₂-gehalte</small><strong id="grafiekTitel">Alle melders</strong></div>
                    </div>
                    <form method="get" action="admin.php#grafiek" class="segmented" aria-label="Periode">
                        <button name="periode" value="dag" <?php echo $week ? '' : 'class="active"'; ?>>24 uur</button>
                        <button name="periode" value="week" <?php echo $week ? 'class="active"' : ''; ?>>7 dagen</button>
                    </form>
                    <div class="segmented" id="meetKeuze" role="tablist" aria-label="Meetwaarde">
                        <button type="button" class="active" data-meting="co2">CO₂</button>
                        <button type="button" data-meting="temp">Temperatuur</button>
                        <button type="button" data-meting="gas">Gas (MQ-2)</button>
                        <button type="button" data-meting="vocht">Vochtigheid</button>
                    </div>
                </div>
                <div class="legend" id="legende"></div>
                <svg id="adminGrafiek" class="chart" viewBox="0 0 840 300" role="img" aria-label="Grafiek met de meetwaarden van alle melders"></svg>
            </section>

            <!-- TABEL -->
            <div class="section-row" id="tabel"><h3>Meetwaarden</h3><span id="tabelTeller"></span></div>
            <section class="card">
                <div class="table-toolbar">
                    <div class="chart-head">
                        <div><small>Overzicht</small><strong class="small-strong">Alle metingen</strong></div>
                    </div>
                    <label class="select-wrap">
                        <span>Melder</span>
                        <select id="deviceFilter">
                            <option value="alle">Alle melders</option>
                            <?php foreach ($tabelDevices as $id => $kleur) { ?>
                            <option value="<?php echo htmlspecialchars($id); ?>"><?php echo htmlspecialchars($naamVan($id)); ?></option>
                            <?php } ?>
                        </select>
                    </label>
                </div>
                <div class="table-scroll">
                    <table class="data-table">
                        <thead>
                            <tr><th>Tijdstip</th><th>Melder</th><th>CO₂</th><th>Gas (MQ-2)</th><th>Vochtigheid</th><th>Status</th></tr>
                        </thead>
                        <tbody id="tabelBody"></tbody>
                    </table>
                </div>
            </section>
        </div>
    </main>

    <footer class="footer">
        <p>J&amp;J Brandmelders, schoolproject IoT Technologie, <?php echo date("Y"); ?></p>
    </footer>

    <script>
// ---------- Gegevens (voorlopig voorbeeldwaarden uit PHP) ----------
const devices = <?php echo json_encode($devices, JSON_UNESCAPED_UNICODE); ?>;
const namen   = <?php echo json_encode((object)array_combine(array_keys($tabelDevices), array_map($naamVan, array_keys($tabelDevices))), JSON_UNESCAPED_UNICODE); ?>;   // melder-ID => naam
const tijden  = <?php echo json_encode($tijden); ?>;

// Alarmwaarde wordt opgehaald uit de database via de API
let alarm = <?php echo $beginAlarm; ?>;
let mq2Alarm = 2;   // volt, wordt ook opgehaald via de API
const esc = t => String(t).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
let meting = 'co2';
const verborgen = new Set();

const invoer = document.getElementById('alarmInput');
const melding = document.getElementById('saveMsg');
const weergave = document.getElementById('alarmWeergave');

function toonAlarm() {
    weergave.innerHTML = `${alarm} <em>ppm</em>`;
    invoer.value = alarm;
    tekenGrafiek();
}
function toonMelding(tekst, fout) {
    melding.textContent = tekst; melding.classList.toggle('fout', !!fout); melding.hidden = false;
}
async function laadAlarm() {
    try {
        const response = await fetch('api.php', {
            method: 'GET',
            cache: 'no-store'
        });

        const data = await response.json();

        if (!response.ok || !data.ok) {
            throw new Error('Ophalen mislukt');
        }

        const waarde = Number(data.co2_drempel);

        if (!Number.isInteger(waarde) || waarde < 1 || waarde > 5000) {
            throw new Error('Ongeldige alarmwaarde ontvangen');
        }

        alarm = waarde;
        mq2Alarm = Number(data.mq2_drempel) || 2;
        toonAlarm();

    } catch (error) {
        toonMelding('Kon alarmwaarde niet ophalen uit de database.', true);
    }
}
document.getElementById('alarmForm').addEventListener('submit', async e => {
    e.preventDefault();

    const w = Number(invoer.value);

    if (!Number.isInteger(w) || w < 1 || w > 5000) {
        toonMelding('Geef een waarde tussen 1 en 5000 ppm in.', true);
        return;
    }

    const knop = e.currentTarget.querySelector('button[type="submit"]');
    knop.disabled = true;

    try {
        const response = await fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                actie: 'co2_drempel_inst',
                co2_drempel: w
            })
        });

        const data = await response.json();

        if (!response.ok || !data.ok) {
            throw new Error(data.fout || 'Opslaan mislukt');
        }

        alarm = Number(data.co2_drempel);
        toonAlarm();
        toonMelding(`Alarmwaarde opgeslagen: ${alarm} ppm.`);

    } catch (error) {
        toonMelding('Opslaan mislukt: ' + error.message, true);
    } finally {
        knop.disabled = false;
    }
});

// ---------- Verzendinterval: hoe vaak de ESP metingen doorstuurt ----------
const intervalInvoer = document.getElementById('intervalInput');
const intervalMelding = document.getElementById('intervalMsg');

function toonInterval(sec) {
    const tekst = sec % 60 === 0 ? `${sec / 60} min` : sec > 60 ? `${Math.floor(sec / 60)} min ${sec % 60} s` : `${sec} s`;
    document.getElementById('intervalWeergave').textContent = 'elke ' + tekst;
    intervalInvoer.value = sec;
}
function toonIntervalMelding(tekst, fout) {
    intervalMelding.textContent = tekst; intervalMelding.classList.toggle('fout', !!fout); intervalMelding.hidden = false;
}
async function laadInterval() {
    try {
        const response = await fetch('api.php', { method: 'GET', cache: 'no-store' });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error('Ophalen mislukt');
        toonInterval(Number(data.verzend_interval));
    } catch (error) {
        toonIntervalMelding('Kon het verzendinterval niet ophalen uit de database.', true);
    }
}
document.getElementById('intervalForm').addEventListener('submit', async e => {
    e.preventDefault();
    const w = Number(intervalInvoer.value);
    if (!Number.isInteger(w) || w < 10 || w > 3600) {
        toonIntervalMelding('Geef een waarde tussen 10 en 3600 seconden in.', true);
        return;
    }
    const knop = e.currentTarget.querySelector('button[type="submit"]');
    knop.disabled = true;
    try {
        const response = await fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ actie: 'verzend_interval_inst', verzend_interval: w })
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.fout || 'Opslaan mislukt');
        toonInterval(Number(data.verzend_interval));
        toonIntervalMelding(`Opgeslagen. De ESP's nemen dit over bij hun volgende ping (binnen 15 s).`);
    } catch (error) {
        toonIntervalMelding('Opslaan mislukt: ' + error.message, true);
    } finally {
        knop.disabled = false;
    }
});

// ---------- MQ-2-alarmwaarde (gas / rook, in volt) ----------
const mq2Invoer = document.getElementById('mq2Input');
const mq2Melding = document.getElementById('mq2Msg');

function toonMq2(volt) {
    mq2Alarm = volt;
    document.getElementById('mq2Weergave').innerHTML = `${volt} <em>V</em>`;
    mq2Invoer.value = volt;
    tekenGrafiek();
}
function toonMq2Melding(tekst, fout) {
    mq2Melding.textContent = tekst; mq2Melding.classList.toggle('fout', !!fout); mq2Melding.hidden = false;
}
async function laadMq2() {
    try {
        const response = await fetch('api.php', { method: 'GET', cache: 'no-store' });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error('Ophalen mislukt');
        toonMq2(Number(data.mq2_drempel));
    } catch (error) {
        toonMq2Melding('Kon de MQ-2-alarmwaarde niet ophalen uit de database.', true);
    }
}
document.getElementById('mq2Form').addEventListener('submit', async e => {
    e.preventDefault();
    const w = Number(mq2Invoer.value);
    if (!(w >= 0.1 && w <= 5)) {
        toonMq2Melding('Geef een waarde tussen 0,1 en 5 V in.', true);
        return;
    }
    const knop = e.currentTarget.querySelector('button[type="submit"]');
    knop.disabled = true;
    try {
        const response = await fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ actie: 'mq2_drempel_inst', mq2_drempel: w })
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.fout || 'Opslaan mislukt');
        toonMq2(Number(data.mq2_drempel));
        toonMq2Melding('Opgeslagen. De melder neemt dit over bij zijn volgende ping (binnen 15 s).');
    } catch (error) {
        toonMq2Melding('Opslaan mislukt: ' + error.message, true);
    } finally {
        knop.disabled = false;
    }
});

// ---------- Grafiek (SVG, zelfde stijl als dashboard) ----------
const NS = 'http://www.w3.org/2000/svg';
function el(naam, attr, tekst) {
    const e = document.createElementNS(NS, naam);
    for (const k in attr) e.setAttribute(k, attr[k]);
    if (tekst !== undefined) e.textContent = tekst;
    return e;
}

function tekenGrafiek() {
    const svg = document.getElementById('adminGrafiek');
    svg.replaceChildren();
    const B = 840, H = 300, L = 48, R = 16, T = 16, Bo = 30;
    // Per meetwaarde: eenheid, stap op de as, cijfers na de komma en alarmgrens
    const soort = {
        co2:  {label: 'CO₂-gehalte (ppm)', eenheid: 'ppm', stap: 50,  cijfers: 0, grens: alarm},
        temp: {label: 'Temperatuur (°C)',  eenheid: '°C',  stap: 0.5, cijfers: 1, grens: null},
        gas:  {label: 'Gas / rook, MQ-2 (volt)', eenheid: 'V', stap: 0.1, cijfers: 1, grens: mq2Alarm},
        vocht: {label: 'Luchtvochtigheid (%)', eenheid: '%', stap: 1, cijfers: 0, grens: null}
    }[meting];
    const zichtbaar = devices.filter(d => !verborgen.has(d.id));
    const n = tijden.length;
    if (!n) {
        svg.append(el('text', {x: B / 2, y: H / 2, 'text-anchor': 'middle', class: 'axis'}, 'Nog geen metingen in deze periode'));
        return;
    }
    let alle = zichtbaar.flatMap(d => d[meting]).filter(v => v !== null);
    if (soort.grens !== null) alle.push(soort.grens);
    if (!alle.length) alle = [0, 1];
    const spreiding = Math.max(...alle) - Math.min(...alle) || 1;
    const stap = soort.stap;
    let min = Math.floor((Math.min(...alle) - spreiding * .1) / stap) * stap;
    if (meting === 'gas' || meting === 'vocht') min = Math.max(0, min);
    let max = min + Math.ceil((Math.max(...alle) + spreiding * .1 - min) / (4 * stap)) * 4 * stap;
    const x = i => L + (B - L - R) * (n === 1 ? .5 : i / (n - 1));
    const y = v => T + (H - T - Bo) * (1 - (v - min) / (max - min));

    for (let k = 0; k < 5; k++) {
        const yy = T + (H - T - Bo) * k / 4;
        svg.append(el('line', {x1: L, x2: B - R, y1: yy, y2: yy, class: 'grid'}));
        const val = max - (max - min) * k / 4;
        svg.append(el('text', {x: L - 8, y: yy + 4, 'text-anchor': 'end', class: 'axis'}, val.toFixed(soort.cijfers)));
    }
    tijden.forEach((t, i) => {
        // Ongeveer 7 uren onderaan, zodat ze niet over elkaar staan
        const elke = Math.max(1, Math.ceil(n / 7));
        if (i !== n - 1 && (i % elke !== 0 || n - 1 - i < elke / 2)) return;
        svg.append(el('text', {x: x(i), y: H - 8, 'text-anchor': 'middle', class: 'axis'}, i === n - 1 ? 'nu' : t));
    });

    if (soort.grens !== null) {
        const ay = y(soort.grens);
        svg.append(el('line', {x1: L, x2: B - R, y1: ay, y2: ay, class: 'alarm-line'}));
        svg.append(el('text', {x: L + 6, y: ay - 7, 'text-anchor': 'start', class: 'alarm-label'}, `Alarm ${soort.grens} ${soort.eenheid}`));
    }

    zichtbaar.forEach(d => {
        // Alleen tijdsblokken waarin dit device gemeten heeft
        const p = d[meting].map((v, i) => v === null ? null : [x(i), y(v), v, i]).filter(Boolean);
        if (!p.length) return;
        let pad = `M${p[0][0].toFixed(1)},${p[0][1].toFixed(1)}`;
        for (let i = 1; i < p.length; i++) {
            const cx = ((p[i - 1][0] + p[i][0]) / 2).toFixed(1);
            pad += ` C${cx},${p[i - 1][1].toFixed(1)} ${cx},${p[i][1].toFixed(1)} ${p[i][0].toFixed(1)},${p[i][1].toFixed(1)}`;
        }
        svg.append(el('path', {d: pad, fill: 'none', stroke: d.kleur, 'stroke-width': 3, 'stroke-linecap': 'round'}));
        p.forEach(([px, py, v, i]) => {
            const boven = soort.grens !== null && v >= soort.grens;
            const c = el('circle', {cx: px, cy: py, r: boven ? 5 : 3.5, fill: boven ? 'var(--red)' : '#fff', stroke: boven ? '#fff' : d.kleur, 'stroke-width': 2, class: 'punt'});
            c.append(el('title', {}, `${d.naam} • ${tijden[i]} • ${v} ${soort.eenheid}`));
            svg.append(c);
        });
    });

    document.getElementById('grafiekLabel').textContent = soort.label;
    document.getElementById('grafiekTitel').textContent = zichtbaar.length === devices.length ? 'Alle melders' : `${zichtbaar.length} van ${devices.length} melders`;
}

// Legende: klik om een device te verbergen/tonen
const legende = document.getElementById('legende');
devices.forEach(d => {
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'legend-item';
    b.innerHTML = `<i style="background:${d.kleur}"></i><span></span>`;
    d.legendeLabel = b.querySelector('span');
    b.addEventListener('click', () => {
        verborgen.has(d.id) ? verborgen.delete(d.id) : verborgen.add(d.id);
        b.classList.toggle('off', verborgen.has(d.id));
        tekenGrafiek();
    });
    legende.append(b);
});

document.querySelectorAll('#meetKeuze button').forEach(b => b.addEventListener('click', () => {
    document.querySelectorAll('#meetKeuze button').forEach(x => x.classList.toggle('active', x === b));
    meting = b.dataset.meting;
    tekenGrafiek();
}));

// ---------- Tabel ----------
const filter = document.getElementById('deviceFilter');
filter.addEventListener('change', vulTabel);

const metingen     = <?php echo json_encode($metingen); ?>;
const tabelDevices = <?php echo json_encode((object)$tabelDevices); ?>;

// Status = het alarm dat de melder toen zelf doorgaf. Een nieuwe alarmgrens verandert oude metingen dus niet.
function vulTabel() {
    const rijen = metingen.filter(([melder]) => filter.value === 'alle' || filter.value === String(melder));
    let html = '', aantalAlarm = 0;
    rijen.forEach(([melder, co2, tijd, gas, vocht, inAlarm]) => {
        const isAlarm = Number(inAlarm) === 1;
        if (isAlarm) aantalAlarm++;
        html += `<tr${isAlarm ? ' class="is-alarm"' : ''}>
            <td>${esc(tijd)}</td>
            <td><span class="dev-dot" style="background:${tabelDevices[melder] || '#6c757d'}"></span>${esc(namen[melder])}</td>
            <td><strong>${Number(co2)}</strong> ppm</td>
            <td>${gas === null ? '–' : `<strong>${Number(gas).toFixed(2)}</strong> V`}</td>
            <td>${vocht === null ? '–' : `<strong>${Number(vocht).toFixed(1)}</strong> %`}</td>
            <td><span class="badge ${isAlarm ? 'alarm' : 'ok'}">${isAlarm ? 'Alarm' : 'OK'}</span></td>
        </tr>`;
    });
    document.getElementById('tabelBody').innerHTML = html || '<tr><td colspan="6">Geen metingen in de laatste 14 dagen.</td></tr>';
    document.getElementById('tabelTeller').textContent = `${rijen.length} metingen (14 dagen) • ${aantalAlarm} tijdens een alarm`;
}

// ---------- Namen in de legende en de keuzelijst zetten ----------
function vernieuwNamen() {
    devices.forEach(d => {
        d.legendeLabel.textContent = d.naam;
        filter.querySelector(`option[value="${d.id}"]`).textContent = d.naam;
    });
}
 
vernieuwNamen();
vulTabel();
toonAlarm();
laadAlarm();
laadInterval();
laadMq2();

// Bovenbalk wordt compacter bij scrollen
const topbar = document.getElementById('topbar');
addEventListener('scroll', () => topbar.classList.toggle('scrolled', scrollY > 30), {passive:true});
    </script>
</body>
</html>