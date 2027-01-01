<?php
header('Content-Type: application/json; charset=utf-8');
error_reporting(E_ALL & ~E_WARNING & ~E_DEPRECATED);
date_default_timezone_set('Europe/Brussels');   // voor het tijdstip in de alarmmail
header_remove('X-Powered-By');

$host = getenv('NEON_HOST');
$db   = getenv('NEON_DB');
$user = getenv('NEON_USER');
$pass = getenv('NEON_PASS');
$port = getenv('NEON_PORT') ?: '5432';

// Technische details van een fout staan in de log van Render; de buitenwereld ziet ze alleen met API_DEBUG
function detail(Throwable $e): ?string { return getenv('API_DEBUG') ? $e->getMessage() : null; }

// Waarde van een sensor, of null als ze ontbreekt of buiten het bereik van de sensor valt
function meetwaarde(array $in, string $veld, float $min, float $max): ?float {
    $w = $in[$veld] ?? null;
    return is_numeric($w) && (float)$w >= $min && (float)$w <= $max ? (float)$w : null;
}

try {
    $pdo = new PDO("pgsql:host=$host;port=$port;dbname=$db;sslmode=require", $user, $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]);
} catch (PDOException $e) {
    error_log('api.php database: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'fout' => 'database', 'detail' => detail($e)]);
    exit;
}

function pgBool($v): bool { return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1'; }
function meld(PDO $pdo, string $tekst, string $niveau, ?string $melderId = null): void {
    $pdo->exec("ALTER TABLE meldingen ADD COLUMN IF NOT EXISTS melder_id text");
    $pdo->prepare("INSERT INTO meldingen (tekst, niveau, melder_id) VALUES (?, ?, ?)")->execute([$tekst, $niveau, $melderId]);
    // Per melder blijven alleen de 20 nieuwste meldingen bewaard
    $pdo->prepare("DELETE FROM meldingen WHERE ctid IN (SELECT ctid FROM meldingen WHERE melder_id IS NOT DISTINCT FROM ?
                                                        ORDER BY created_at DESC OFFSET 20)")->execute([$melderId]);
}

// Bediening per melder (muziek, liedje, volume): elke melder krijgt zijn eigen rij
function bedieningVan(PDO $pdo, ?string $melderId, array $old): array {
    if ($melderId === null) { return $old; }
    $pdo->exec("CREATE TABLE IF NOT EXISTS melder_bediening (
        melder_id      text PRIMARY KEY,
        muziek         boolean NOT NULL DEFAULT false,
        volume         integer NOT NULL DEFAULT 25,
        gekozen_liedje integer NOT NULL DEFAULT 1
    )");
    $pdo->prepare("INSERT INTO melder_bediening (melder_id) VALUES (?) ON CONFLICT (melder_id) DO NOTHING")->execute([$melderId]);
    $st = $pdo->prepare("SELECT muziek, volume, gekozen_liedje FROM melder_bediening WHERE melder_id = ?");
    $st->execute([$melderId]);
    return array_merge($old, $st->fetch(PDO::FETCH_ASSOC));
}

// Mag dit bericht van deze melder komen? Een melder zonder geregistreerde sleutel mag altijd door (oude ESP-code).
// De admin laat op de pagina QR-codes 15 minuten lang een nieuwe sleutel toe; de eerste die binnenkomt telt.
function sleutelKlopt(PDO $pdo, ?string $melderId, string $sleutel): bool {
    if ($melderId === null) { return true; }
    $pdo->exec("CREATE TABLE IF NOT EXISTS melder_sleutel (
        melder_id      text PRIMARY KEY,
        sleutel_hash   text,
        toegelaten_tot timestamptz
    )");
    $hash = preg_match('/^[0-9a-f]{32}$/', $sleutel) ? hash('sha256', $sleutel) : null;
    if ($hash !== null) {
        $st = $pdo->prepare("UPDATE melder_sleutel SET sleutel_hash = ?, toegelaten_tot = NULL WHERE melder_id = ? AND toegelaten_tot > now()");
        $st->execute([$hash, $melderId]);
        if ($st->rowCount() > 0) { meld($pdo, 'Melder beveiligd met een sleutel', 'ok', $melderId); }
    }
    $st = $pdo->prepare("SELECT sleutel_hash FROM melder_sleutel WHERE melder_id = ?");
    $st->execute([$melderId]);
    $bekend = $st->fetchColumn();
    return !$bekend || ($hash !== null && hash_equals($bekend, $hash));
}

// Bewaart één meting. $leeftijd = hoeveel seconden geleden ze gemeten is (metingen van toen de wifi weg was).
// Geeft false als temperatuur of CO2 ontbreekt of onmogelijk is.
function bewaarMeting(PDO $pdo, ?string $melderId, array $m, bool $alarm, bool $gedempt, int $leeftijd = 0, int $marge = 0): bool {
    $temperatuur = meetwaarde($m, 'temperatuur', -20, 80);
    $co2         = meetwaarde($m, 'co2', 300, 65000);
    if ($temperatuur === null || $co2 === null) { return false; }
    $mq2Raw = meetwaarde($m, 'mq2_raw', 0, 4095);

    $waarden = [
        $melderId,
        $temperatuur,
        meetwaarde($m, 'luchtvochtigheid', 0, 100),
        (int)$co2,
        $mq2Raw === null ? null : (int)$mq2Raw,
        meetwaarde($m, 'mq2_spanning', 0, 5),
        (int)(meetwaarde($m, 'batterij', 0, 100) ?? 100),
        $alarm ? 'true' : 'false',
        $gedempt ? 'true' : 'false'
    ];
    $velden = 'melder_id, temperatuur, luchtvochtigheid, co2, mq2_raw, mq2_spanning, batterij, alarm, gedempt';
    if ($leeftijd === 0) {
        $pdo->prepare("INSERT INTO sensor_data ($velden) VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS boolean), CAST(? AS boolean))")->execute($waarden);
        return true;
    }

    // Een nagestuurde meting die toch al was aangekomen, wordt niet dubbel bewaard
    $st = $pdo->prepare("SELECT 1 FROM sensor_data WHERE melder_id = ?
                         AND abs(EXTRACT(EPOCH FROM (now() - created_at::timestamptz)) - ?) <= ? LIMIT 1");
    $st->execute([$melderId, $leeftijd, $marge]);
    if ($st->fetchColumn() === false) {
        $pdo->prepare("INSERT INTO sensor_data ($velden, created_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS boolean), CAST(? AS boolean), now() - ? * interval '1 second')")
            ->execute(array_merge($waarden, [$leeftijd]));
    }
    return true;
}

function ontvangersVoorMelder(PDO $pdo, ?string $melderId): array {
    $adressen = [];

    if ($melderId !== null) {
        try {
            $st = $pdo->prepare("SELECT DISTINCT email FROM gebruikers WHERE email IS NOT NULL AND ? = ANY(melder_ids)");
            $st->execute([$melderId]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $mail) {
                $clean = trim((string)$mail);
                if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_EMAIL)) {
                    $adressen[] = $clean;
                }
            }
        } catch (Throwable $e) {
            error_log('api.php ontvangersVoorMelder: ' . $e->getMessage());
        }
    }

    // Fallback naar ALARM_EMAIL als er geen melderId is of geen account aan deze melder gekoppeld is
    if (empty($adressen)) {
        $fallback = trim((string)getenv('ALARM_EMAIL'));
        if ($fallback !== '' && filter_var($fallback, FILTER_VALIDATE_EMAIL)) {
            $adressen[] = $fallback;
        }
    }

    return array_values(array_unique($adressen));
}

// Alarmmail: eerst wat er aan de hand is en wat je moet doen, helemaal onderaan reclame.
// Mailprogramma's kennen weinig CSS, daarom staat de opmaak in tabellen en in de tags zelf.
function alarmMailHtml(string $melder, string $reden, string $tijd): string {
    $site   = rtrim(getenv('APP_URL') ?: 'https://brand-melder.onrender.com', '/');
    $melder = htmlspecialchars($melder);
    $reden  = htmlspecialchars($reden);
    $site   = htmlspecialchars($site);
    $rij    = 'padding:9px 0;border-top:1px solid #d9d9d4;font-size:16px;';

    return <<<HTML
<!DOCTYPE html>
<html lang="nl">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Alarm bij $melder</title></head>
<body style="margin:0;padding:0;background:#f4f4f1;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f1;"><tr><td align="center" style="padding:20px 10px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;font-family:Barlow,'Segoe UI',Arial,sans-serif;color:#1c1c1c;line-height:1.5;">

    <tr><td style="padding:16px 24px;border-bottom:2px solid #1c1c1c;">
        <table role="presentation" cellpadding="0" cellspacing="0"><tr>
            <td style="padding-right:12px;"><img src="$site/logo.png" width="44" height="44" alt="" style="display:block;border:0;"></td>
            <td style="font-size:21px;font-weight:bold;"><span style="color:#d6001c;">J&amp;J</span> Brandmelders</td>
        </tr></table>
    </td></tr>

    <tr><td style="padding:20px 24px;background:#d6001c;color:#ffffff;">
        <div style="font-size:25px;font-weight:bold;line-height:1.25;">Alarm bij $melder</div>
        <div style="font-size:17px;padding-top:4px;">$reden</div>
    </td></tr>

    <tr><td style="padding:22px 24px 4px;">
        <div style="font-size:19px;font-weight:bold;padding-bottom:8px;">Vuur of rook?</div>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
            <tr><td width="30" valign="top" style="{$rij}color:#d6001c;font-weight:bold;">1</td><td style="$rij">Waarschuw iedereen en ga meteen naar buiten.</td></tr>
            <tr><td width="30" valign="top" style="{$rij}color:#d6001c;font-weight:bold;">2</td><td style="$rij">Doe deuren achter je dicht en neem de trap, niet de lift.</td></tr>
            <tr><td width="30" valign="top" style="{$rij}color:#d6001c;font-weight:bold;">3</td><td style="$rij">Bel buiten <a href="tel:112" style="color:#d6001c;font-weight:bold;">112</a> en geef het adres door.</td></tr>
            <tr><td width="30" valign="top" style="{$rij}color:#d6001c;font-weight:bold;">4</td><td style="$rij">Ga niet terug naar binnen.</td></tr>
        </table>
    </td></tr>

    <tr><td style="padding:18px 24px 4px;">
        <div style="font-size:19px;font-weight:bold;padding-bottom:4px;">Niet thuis?</div>
        <div style="font-size:16px;">Bel iemand die thuis is of een buur. Kun je niemand bereiken en vermoed je brand, bel dan 112.</div>
    </td></tr>

    <tr><td style="padding:18px 24px 4px;">
        <div style="font-size:19px;font-weight:bold;padding-bottom:4px;">Geen vuur of rook te zien?</div>
        <div style="font-size:16px;">Zet ramen en deuren open en zoek de oorzaak, bijvoorbeeld aangebrand eten. Ruik je gas, gebruik dan geen schakelaars of vuur en ga naar buiten.</div>
    </td></tr>

    <tr><td style="padding:20px 24px 26px;">
        <div style="font-size:15px;color:#55554f;padding-bottom:14px;">Gemeten op $tijd</div>
        <a href="$site/dashBoard.php" style="display:inline-block;padding:11px 20px;background:#1c1c1c;color:#ffffff;font-size:16px;font-weight:bold;text-decoration:none;border-radius:3px;">Bekijk het dashboard</a>
    </td></tr>

    <tr><td style="padding:20px 24px;background:#f4f4f1;border-top:1px solid #d9d9d4;">
        <div style="font-size:13px;color:#55554f;">Reclame</div>
        <div style="font-size:18px;font-weight:bold;padding:2px 0 4px;">Nog een kamer zonder Brand-Melder?</div>
        <div style="font-size:15px;">Onze Brand-Melder meet rook, gas, temperatuur, luchtvochtigheid en CO₂, en speelt muziek in plaats van te piepen. Je volgt al je melders op één dashboard, op kot en thuis.</div>
        <div style="font-size:15px;padding-top:8px;"><a href="$site/" style="color:#d6001c;font-weight:bold;">Ontdek de Brand-Melder</a></div>
    </td></tr>

    <tr><td style="padding:14px 24px;border-top:2px solid #1c1c1c;font-size:13px;color:#55554f;">
        J&amp;J Brandmelders, schoolproject IoT Technologie. Je krijgt deze mail omdat $melder aan je account gekoppeld is.
    </td></tr>

</table>
</td></tr></table>
</body>
</html>
HTML;
}

// Dezelfde boodschap zonder opmaak, voor mailprogramma's die geen HTML tonen
function alarmMailTekst(string $melder, string $reden, string $tijd): string {
    return "ALARM BIJ $melder\n$reden\nGemeten op $tijd\n\n"
         . "Vuur of rook? Waarschuw iedereen, ga meteen naar buiten, doe deuren achter je dicht en bel 112. Ga niet terug naar binnen.\n\n"
         . "Niet thuis? Bel iemand die thuis is of een buur. Kun je niemand bereiken en vermoed je brand, bel dan 112.\n\n"
         . "J&J Brandmelders";
}

function stuurAlarmMail(string $melder, string $reden, array $ontvangers): void {
    $apiKey = getenv('BREVO_API_KEY');
    $senderEmail = getenv('BREVO_SENDER_EMAIL') ?: 'joppe.colla@gmail.com';

    $toList = [];
    foreach ($ontvangers as $mail) {
        $clean = trim((string)$mail);
        if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            $toList[] = ['email' => $clean];
        }
    }

    if (!$apiKey || empty($toList)) return;

    $tijd = date('d-m-Y') . ' om ' . date('H:i');
    $data = [
        'sender' => [
            'name' => 'J&J Brandmelders',
            'email' => $senderEmail
        ],
        'to' => $toList,
        'subject' => "ALARM bij $melder: $reden",
        'htmlContent' => alarmMailHtml($melder, $reden, $tijd),
        'textContent' => alarmMailTekst($melder, $reden, $tijd)
    ];

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'accept: application/json',
        'api-key: ' . $apiKey,
        'content-type: application/json'
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 400) {
        error_log("Brevo mail fout ($httpCode): " . $response);
    }
}

// GET = status en drempels opvragen (admin-pagina of ESP)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    try {
        $pdo->exec("ALTER TABLE melder_status ADD COLUMN IF NOT EXISTS mq2_alarm_threshold real NOT NULL DEFAULT 2.0");
        $r = $pdo->query("SELECT * FROM melder_status WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('api.php GET: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'fout' => 'server', 'detail' => detail($e)]);
        exit;
    }
    if (!$r) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'fout' => 'Melder niet gevonden']);
        exit;
    }
    echo json_encode([
        'ok' => true,
        // De melder staat altijd aan; de ESP-code verwacht dit veld nog
        'melder' => true,
        'muziek' => pgBool($r['muziek']),
        'gekozen_liedje' => (int)($r['gekozen_liedje'] ?? 0),
        'volume' => (int)($r['volume'] ?? 25),
        'co2_drempel' => (int)$r['co2_alarm_threshold'],
        'mq2_drempel' => (float)($r['mq2_alarm_threshold'] ?? 2.0),
        'verzend_interval' => (int)($r['verzend_interval'] ?? 120)
    ]);
    exit;
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'fout' => 'ongeldige json']);
    exit;
}

// Admin-pagina: Verzendinterval instellen
if (($in['actie'] ?? '') === 'verzend_interval_inst') {
    require 'sessie.php';
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'fout' => 'Alleen admins mogen dit wijzigen.']);
        exit;
    }
    $w = $in['verzend_interval'] ?? null;
    if (!is_numeric($w) || (int)$w != $w || (int)$w < 10 || (int)$w > 3600) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'fout' => 'Geef een waarde tussen 10 en 3600 seconden in.']);
        exit;
    }
    try {
        $pdo->exec("ALTER TABLE melder_status ADD COLUMN IF NOT EXISTS verzend_interval integer NOT NULL DEFAULT 120");
        $st = $pdo->prepare("UPDATE melder_status SET verzend_interval = ? WHERE id = 1");
        $st->execute([(int)$w]);
        if ($st->rowCount() === 0) { throw new RuntimeException('melder_status heeft geen rij met id = 1'); }
        meld($pdo, 'Verzendinterval ingesteld op ' . (int)$w . ' seconden', 'info');
        echo json_encode(['ok' => true, 'verzend_interval' => (int)$w]);
    } catch (Throwable $e) {
        error_log('api.php verzend_interval: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'fout' => 'server', 'detail' => detail($e)]);
    }
    exit;
}

// Admin-pagina: CO2-alarmdrempel instellen
if (($in['actie'] ?? '') === 'co2_drempel_inst') {
    require 'sessie.php';
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'fout' => 'Alleen admins mogen dit wijzigen.']);
        exit;
    }
    $w = $in['co2_drempel'] ?? null;
    if (!is_numeric($w) || (int)$w != $w || (int)$w < 1 || (int)$w > 5000) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'fout' => 'Geef een waarde tussen 1 en 5000 ppm in.']);
        exit;
    }
    try {
        $st = $pdo->prepare("UPDATE melder_status SET co2_alarm_threshold = ? WHERE id = 1");
        $st->execute([(int)$w]);
        if ($st->rowCount() === 0) { throw new RuntimeException('melder_status heeft geen rij met id = 1'); }
        meld($pdo, 'CO₂-alarmwaarde ingesteld op ' . (int)$w . ' ppm', 'info');
        echo json_encode(['ok' => true, 'co2_drempel' => (int)$w]);
    } catch (Throwable $e) {
        error_log('api.php co2_drempel: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'fout' => 'server', 'detail' => detail($e)]);
    }
    exit;
}

// Admin-pagina: MQ-2 alarmdrempel instellen (in V)
if (($in['actie'] ?? '') === 'mq2_drempel_inst') {
    require 'sessie.php';
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'fout' => 'Alleen admins mogen dit wijzigen.']);
        exit;
    }
    $w = $in['mq2_drempel'] ?? null;
    if (!is_numeric($w) || (float)$w < 0.05 || (float)$w > 5.0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'fout' => 'Geef een waarde tussen 0.05 en 5.0 V in.']);
        exit;
    }
    try {
        $pdo->exec("ALTER TABLE melder_status ADD COLUMN IF NOT EXISTS mq2_alarm_threshold real NOT NULL DEFAULT 2.0");
        $st = $pdo->prepare("UPDATE melder_status SET mq2_alarm_threshold = ? WHERE id = 1");
        $st->execute([(float)$w]);
        if ($st->rowCount() === 0) { throw new RuntimeException('melder_status heeft geen rij met id = 1'); }
        meld($pdo, 'MQ-2 alarmwaarde ingesteld op ' . round((float)$w, 2) . ' V', 'info');
        echo json_encode(['ok' => true, 'mq2_drempel' => (float)$w]);
    } catch (Throwable $e) {
        error_log('api.php mq2_drempel: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'fout' => 'server', 'detail' => detail($e)]);
    }
    exit;
}

// Een onbekende opdracht is geen bericht van een melder
if (isset($in['actie'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'fout' => 'onbekende actie']);
    exit;
}

$stap = 'start';
try {
    $stap = 'melder_status lezen';
    $pdo->exec("ALTER TABLE melder_status ADD COLUMN IF NOT EXISTS mq2_alarm_threshold real NOT NULL DEFAULT 2.0");
    $old = $pdo->query("SELECT * FROM melder_status WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if (!$old) { throw new RuntimeException('melder_status heeft geen rij met id = 1'); }

    $status      = (($in['status'] ?? 'online') === 'lokaal') ? 'lokaal' : 'online';
    $alarm       = (bool)($in['alarm'] ?? false);
    $gedempt     = $alarm && (bool)($in['gedempt'] ?? false);
    $reden       = $alarm ? substr(preg_replace('/[^a-z0-9]/', '', strtolower((string)($in['reden'] ?? ''))), 0, 20) : '';        
    
    $melderId    = trim((string)($in['melder_id'] ?? ($in['device_id'] ?? '')));
    if (!preg_match('/^[A-Za-z0-9_-]{1,30}$/', $melderId)) { $melderId = null; }

    $stap = 'sleutel controleren';
    if (!sleutelKlopt($pdo, $melderId, (string)($_SERVER['HTTP_X_MELDER_SLEUTEL'] ?? ''))) {
        error_log("api.php: bericht voor melder $melderId geweigerd, sleutel klopt niet");
        http_response_code(403);
        echo json_encode(['ok' => false, 'fout' => 'sleutel']);
        exit;
    }

    // Een onmogelijke meting wordt niet bewaard, maar het alarm hieronder gaat altijd door
    $stap = 'meting opslaan';
    $pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS melder_id text");
    $pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS luchtvochtigheid real");
    $pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS mq2_raw integer");
    $pdo->exec("ALTER TABLE sensor_data ADD COLUMN IF NOT EXISTS mq2_spanning real");
    $heeftMeting = bewaarMeting($pdo, $melderId, $in, $alarm, $gedempt);
    $temperatuur = meetwaarde($in, 'temperatuur', -20, 80);
    $co2         = meetwaarde($in, 'co2', 300, 65000);
    $mq2Spanning = meetwaarde($in, 'mq2_spanning', 0, 5);

    // Metingen van toen de melder geen wifi had: maximaal 50 per bericht en 7 dagen oud
    $stap = 'oude metingen opslaan';
    $marge = max(4, min(20, intdiv((int)($old['verzend_interval'] ?? 120), 2) - 1));
    foreach (array_slice(is_array($in['oud'] ?? null) ? $in['oud'] : [], 0, 50) as $m) {
        $leeftijd = is_array($m) ? meetwaarde($m, 'leeftijd', 1, 7 * 86400) : null;
        if ($leeftijd === null) { continue; }
        bewaarMeting($pdo, $melderId, $m, (bool)($m['alarm'] ?? false), (bool)($m['gedempt'] ?? false), (int)$leeftijd, $marge);
    }

    $stap = 'meldingen opslaan';
    // Vorige toestand van DEZE melder (zodat meldingen van verschillende melders niet door elkaar lopen)
    $vorig = ['alarm' => $old['alarm_actief'], 'gedempt' => $old['alarm_gedempt'], 'modus' => $old['apparaat_modus']];
    if ($melderId !== null) {
        try {
            $st = $pdo->prepare("SELECT alarm, gedempt, modus FROM melder_toestand WHERE melder_id = ?");
            $st->execute([$melderId]);
            $vorig = $st->fetch(PDO::FETCH_ASSOC) ?: ['alarm' => false, 'gedempt' => false, 'modus' => 'online'];
        } catch (Throwable $e) {
            error_log('api.php vorige toestand: ' . $e->getMessage());
        }
    }
    $oudAlarm = pgBool($vorig['alarm']);
    if ($alarm && !$oudAlarm) {
        if ($reden === 'co2')                 $tekst = 'CO₂ te hoog' . ($heeftMeting ? ': ' . (int)$co2 . ' ppm' : '');
        elseif ($reden === 'temperatuur')   $tekst = 'Temperatuur te hoog' . ($heeftMeting ? ': ' . round($temperatuur, 1) . ' °C' : '');
        elseif ($reden === 'mq2')           $tekst = 'Rook / gas gedetecteerd (MQ-2)' . ($mq2Spanning !== null ? ': ' . round($mq2Spanning, 2) . ' V' : '');
        elseif ($reden === 'handmatig')     $tekst = 'Handmatig alarm op de melder';
        else                                  $tekst = 'Alarm op de melder';
        
        meld($pdo, $tekst, 'alarm', $melderId);

        // E-mail versturen naar alle accounts die aan deze melder zijn gekoppeld
        $ontvangers = ontvangersVoorMelder($pdo, $melderId);
        $melderLabel = $melderId ? "Melder $melderId" : "Onbekende melder";
        stuurAlarmMail($melderLabel, $tekst, $ontvangers);

    } elseif (!$alarm && $oudAlarm) {
        meld($pdo, 'Alarm voorbij', 'ok', $melderId);
    }
    if ($alarm && $gedempt && !pgBool($vorig['gedempt'])) {
        meld($pdo, 'Alarm gedempt op de melder', 'info', $melderId);
    }
    if ($status === 'lokaal' && $vorig['modus'] !== 'lokaal') {
        meld($pdo, 'Melder in lokale modus gezet (op het apparaat)', 'info', $melderId);
    } elseif ($status === 'online' && $vorig['modus'] === 'lokaal') {
        meld($pdo, 'Melder weer online', 'ok', $melderId);
    }

    $stap = 'melder_status bijwerken';
    $pdo->prepare("UPDATE melder_status SET laatste_contact = now(), apparaat_modus = ?,
                    alarm_actief = CAST(? AS boolean), alarm_gedempt = CAST(? AS boolean), alarm_reden = ? WHERE id = 1")
        ->execute([$status, $alarm ? 'true' : 'false', $gedempt ? 'true' : 'false', $reden]);

    if ($melderId !== null) {
        $stap = 'melder_toestand bijwerken';
        $pdo->exec("CREATE TABLE IF NOT EXISTS melder_toestand (
            melder_id        text PRIMARY KEY,
            laatste_contact timestamptz NOT NULL DEFAULT now(),
            modus            text NOT NULL DEFAULT 'online',
            alarm            boolean NOT NULL DEFAULT false,
            gedempt          boolean NOT NULL DEFAULT false,
            reden            text NOT NULL DEFAULT ''
        )");
        $pdo->prepare("INSERT INTO melder_toestand (melder_id, laatste_contact, modus, alarm, gedempt, reden)
                       VALUES (?, now(), ?, CAST(? AS boolean), CAST(? AS boolean), ?)
                       ON CONFLICT (melder_id) DO UPDATE SET laatste_contact = now(), modus = EXCLUDED.modus,
                           alarm = EXCLUDED.alarm, gedempt = EXCLUDED.gedempt, reden = EXCLUDED.reden")
            ->execute([$melderId, $status, $alarm ? 'true' : 'false', $gedempt ? 'true' : 'false', $reden]);
    }

    // Antwoord terugsturen naar de ESP32 (inclusief volume, gekozen liedje en drempels)
    $stap = 'bediening lezen';
    $old = bedieningVan($pdo, $melderId, $old);

    // De melder ging zelf naar het volgende liedje. Koos iemand intussen een ander liedje, dan wint die keuze.
    $van  = meetwaarde($in, 'liedje_van', 1, 99);
    $naar = meetwaarde($in, 'liedje_naar', 1, 99);
    if ($melderId !== null && $van !== null && $naar !== null && (int)$old['gekozen_liedje'] === (int)$van) {
        $st = $pdo->prepare("UPDATE melder_bediening SET gekozen_liedje = ? WHERE melder_id = ? AND gekozen_liedje = ?");
        $st->execute([(int)$naar, $melderId, (int)$van]);
        $old = bedieningVan($pdo, $melderId, $old);
    }

    // Knop 1 stopte de muziek. Koos iemand intussen een ander liedje, dan blijft de muziek aan.
    $gestopt = meetwaarde($in, 'muziek_stop', 0, 99);
    if ($melderId !== null && $gestopt !== null) {
        $st = $pdo->prepare("UPDATE melder_bediening SET muziek = false WHERE melder_id = ? AND muziek = true AND COALESCE(gekozen_liedje, 0) = ?");
        $st->execute([$melderId, (int)$gestopt]);
        if ($st->rowCount() > 0) { meld($pdo, 'Muziek gestopt met knop 1', 'info', $melderId); }
        $old = bedieningVan($pdo, $melderId, $old);
    }

    // Knop 2 startte een willekeurig liedje op de melder
    $gestart = meetwaarde($in, 'muziek_start', 1, 14);
    if ($melderId !== null && $gestart !== null) {
        $speeldeAl = pgBool($old['muziek']);
        $st = $pdo->prepare("UPDATE melder_bediening SET muziek = true, gekozen_liedje = ? WHERE melder_id = ?");
        $st->execute([(int)$gestart, $melderId]);
        if (!$speeldeAl) { meld($pdo, 'Muziek gestart met knop 2', 'info', $melderId); }
        $old = bedieningVan($pdo, $melderId, $old);
    }
    echo json_encode([
        'ok' => true,
        'versie' => 2,   // vanaf 2 kan de server oude metingen en 'volgend liedje' verwerken
        // De melder staat altijd aan; de ESP-code verwacht dit veld nog
        'melder' => true,
        'muziek' => pgBool($old['muziek']),
        'gekozen_liedje' => (int)($old['gekozen_liedje'] ?? 0),
        'volume' => (int)($old['volume'] ?? 25),
        'co2_drempel' => (int)($old['co2_alarm_threshold'] ?? 1000),
        'mq2_drempel' => (float)($old['mq2_alarm_threshold'] ?? 2.0),
        'verzend_interval' => (int)($old['verzend_interval'] ?? 120)
    ]);

} catch (Throwable $e) {
    error_log('api.php server (' . $stap . '): ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'fout' => 'server',
        'stap' => $stap,
        'detail' => detail($e)
    ]);
}
?>
